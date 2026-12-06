//! Writes AVIF and WebP copies of pictures from a job list.
//!
//! `rustprism convert` reads the job list as JSON on stdin, `{"jobs":[{"source":"/abs/original",
//! "target":"/abs/copy.avif","format":"avif"}]}`, and writes a copy of each original, kept only when
//! it is smaller than the original by a wanted share. The result is JSON on stdout:
//! `{"version":"…","results":[{"source":…,"target":…,"status":"ok" | "not_smaller" | "refused" |
//! "failed","reason":…}]}`, one entry per job in input order, with the byte counts and the size of
//! the copy. A job that is not `ok` writes no file.
//!
//! Exit status: 0 when the list was processed (whatever the single results), 2 on a usage error or
//! an unreadable job list.

mod budget;
mod convert;
mod job;
mod source;
mod target;

use std::fs::File;
use std::io::{Read, Seek, Write};
use std::os::unix::fs::OpenOptionsExt;
use std::os::unix::process::CommandExt;
use std::panic::{AssertUnwindSafe, catch_unwind};
use std::path::Path;
use std::process::ExitCode;

use rayon::prelude::*;

use budget::Budget;
use job::{ConvertJob, ConvertList, Converted, Report, Status, Stop, failed, refused};

const USAGE: &str = "usage: rustprism convert [--threads N] [--max-source-pixels N] < jobs.json\n       rustprism --version";

/// An original with more pixels than this is refused: 64 million pixels decode to 192 MB of RGB. The caller can lower the cap, not raise it.
const MAX_SOURCE_PIXELS: u64 = 64_000_000;

/// Bytes the jobs running at the same time may take together, to read, decode and encode.
const MEMORY_BUDGET: u64 = 1 << 30;

/// The C library's setting that pins how it treats large blocks of memory: each is mapped on its own
/// and given back to the system when it is freed.
const ALLOCATOR_SETTING: (&str, &str) = ("MALLOC_TRIM_THRESHOLD_", "131072");

struct Options {
    threads: usize,
    max_source_pixels: u64,
}

enum Command {
    Version,
    Convert(Options),
}

/// The mode is the first argument: `convert`. `--version` alone asks for the version.
fn parse_args(args: &[String]) -> Option<Command> {
    match args.split_first() {
        Some((mode, rest)) if mode == "convert" => parse_options(rest),
        Some((flag, [])) if flag == "--version" => Some(Command::Version),
        _ => None,
    }
}

fn parse_options(args: &[String]) -> Option<Command> {
    let mut options = Options {
        threads: 0,
        max_source_pixels: MAX_SOURCE_PIXELS,
    };
    let mut args = args.iter();
    while let Some(arg) = args.next() {
        match arg.as_str() {
            "--version" => return Some(Command::Version),
            "--threads" => options.threads = args.next()?.parse().ok().filter(|n| *n > 0)?,
            "--max-source-pixels" => {
                // A cap of no pixels would refuse every picture: a mistake, not a wish.
                let cap: u64 = args.next()?.parse().ok().filter(|n| *n > 0)?;
                options.max_source_pixels = cap.min(MAX_SOURCE_PIXELS);
            }
            _ => return None,
        }
    }
    Some(Command::Convert(options))
}

/// The worker threads for `asked` (0: as many as the cores this process may use). More threads than
/// cores only take turns on them, so a larger number is cut to the cores.
fn worker_threads(asked: usize, cores: usize) -> usize {
    let cores = cores.max(1);
    if asked == 0 { cores } else { asked.min(cores) }
}

/// What the originals may take: each at most the pixel cap, and the jobs running at the same time
/// the memory budget together. A job waits until its weight fits; one heavier than the whole budget
/// runs alone.
struct Limits {
    max_source_pixels: u64,
    budget: Budget,
}

/// The weight of a file before it is read: its length. A file larger than the whole budget is
/// refused.
fn weigh_file(limits: &Limits, file_bytes: u64) -> Result<u64, Stop> {
    if file_bytes > limits.budget.total() {
        return Err(refused("source_too_large"));
    }
    Ok(file_bytes)
}

/// The weight of a whole job once the header of its original has been read: the larger of what
/// decoding takes (the file and the decoder's memory) and what encoding takes (the decoded pixels and
/// the encoder's memory; the file has been let go by then). An original with more pixels than the cap
/// is refused.
fn weigh(
    limits: &Limits,
    file_bytes: u64,
    header: &source::Header,
    plan: &convert::Plan,
) -> Result<u64, Stop> {
    if header.pixels() > limits.max_source_pixels {
        return Err(refused("source_too_large"));
    }
    let decoding = file_bytes.saturating_add(header.decode_bytes());
    let encoding = header
        .pixel_bytes()
        .saturating_add(plan.encode_bytes(header));
    Ok(decoding.max(encoding))
}

/// A panic anywhere in a job must cost one result, not the run.
fn guarded<T>(work: impl FnOnce() -> Result<T, Stop>) -> Result<T, Stop> {
    catch_unwind(AssertUnwindSafe(work)).unwrap_or_else(|_| Err(failed("internal error")))
}

fn unreadable(error: std::io::Error) -> Stop {
    failed(format!("read: {error}"))
}

/// Opens an original and returns it with its length. Only a regular file is read, and the open does
/// not wait: a pipe or a device at the path would never finish, or never end.
fn open(path: &str) -> Result<(File, u64), Stop> {
    let file = File::options()
        .read(true)
        .custom_flags(libc::O_NONBLOCK)
        .open(path)
        .map_err(unreadable)?;
    let metadata = file.metadata().map_err(unreadable)?;
    if !metadata.is_file() {
        return Err(failed("read: not a regular file"));
    }
    Ok((file, metadata.len()))
}

/// The first `length` bytes of a file from its start, and what their header says; a picture that is
/// not converted is refused here.
fn read(mut file: &File, length: u64) -> Result<(Vec<u8>, source::Header), Stop> {
    let mut bytes = Vec::new();
    file.rewind().map_err(unreadable)?;
    file.take(length)
        .read_to_end(&mut bytes)
        .map_err(unreadable)?;
    let header = convert::inspect(&bytes)?;
    Ok((bytes, header))
}

/// One convert job, from its checks to the written copy, in the calling thread. The job is weighed
/// twice against the memory budget: the file by its length before it is read, and the whole job by
/// the header before anything is decoded. What it was given is held until the copy is written.
fn convert_job(job: &ConvertJob, limits: &Limits) -> Result<convert::Done, Stop> {
    let plan = job.plan()?;
    let (source, target) = (Path::new(&job.source), Path::new(&job.target));
    if target::is_source(source, target) {
        return Err(failed("target_is_source"));
    }
    let (file, length) = open(&job.source)?;
    let mut admitted = limits.budget.admit(weigh_file(limits, length)?);
    let (mut bytes, header) = read(&file, length)?;
    let weight = weigh(limits, length, &header, &plan)?;
    plan.admit(&header)?;
    if !admitted.resize(weight) {
        // The whole job does not fit next to the others yet. The file is let go while the job waits
        // for its turn, so that nothing is held outside the budget, and is read again after that.
        drop(bytes);
        drop(admitted);
        admitted = limits.budget.admit(weight);
        let again = read(&file, length)?;
        if again.1 != header {
            return Err(failed("read: file changed while it was read"));
        }
        bytes = again.0;
    }
    let decoded = source::decode(&bytes, &header)?;
    drop(bytes);
    let done = convert::convert(&plan, &decoded, length, target);
    drop(admitted);
    done
}

/// Converts every job, as many at a time as there are threads and as fit in the memory budget. The
/// results are in input order.
fn convert_jobs(jobs: &[ConvertJob], limits: &Limits) -> Vec<Converted> {
    jobs.par_iter()
        .map(|job| {
            let mut result = Converted {
                source: job.source.clone(),
                target: job.target.clone(),
                status: Status::Ok,
                reason: None,
                bytes_in: None,
                bytes_out: None,
                width: None,
                height: None,
            };
            match guarded(|| convert_job(job, limits)) {
                Ok(done) => {
                    if !done.written {
                        result.status = Status::NotSmaller;
                    }
                    result.bytes_in = Some(done.bytes_in);
                    result.bytes_out = Some(done.bytes_out);
                    result.width = Some(done.width);
                    result.height = Some(done.height);
                }
                Err((status, reason)) => {
                    result.status = status;
                    result.reason = Some(reason);
                }
            }
            result
        })
        .collect()
}

/// The job list from stdin.
fn read_list<T: serde::de::DeserializeOwned>() -> Result<T, String> {
    let mut input = String::new();
    std::io::stdin()
        .read_to_string(&mut input)
        .map_err(|e| format!("job list unreadable: {e}"))?;
    serde_json::from_str(&input).map_err(|e| format!("job list unreadable: {e}"))
}

/// Runs `work` on the worker threads the options allow and writes its results to stdout.
fn report<T: serde::Serialize + Send>(
    options: &Options,
    work: impl FnOnce(&Limits) -> Vec<T> + Send,
) -> Result<(), String> {
    let cores = std::thread::available_parallelism().map_or(1, usize::from);
    let pool = rayon::ThreadPoolBuilder::new()
        .num_threads(worker_threads(options.threads, cores))
        .build()
        .map_err(|e| format!("thread pool: {e}"))?;
    let limits = Limits {
        max_source_pixels: options.max_source_pixels,
        budget: Budget::new(MEMORY_BUDGET),
    };
    let results = pool.install(|| work(&limits));
    let report = Report {
        version: env!("CARGO_PKG_VERSION"),
        results,
    };
    let mut out = serde_json::to_vec(&report).map_err(|e| format!("result: {e}"))?;
    out.push(b'\n');
    std::io::stdout()
        .write_all(&out)
        .map_err(|e| format!("result: {e}"))
}

fn run_convert(options: &Options) -> Result<(), String> {
    let list: ConvertList = read_list()?;
    report(options, |limits| convert_jobs(&list.jobs, limits))
}

/// Starts the program a second time with the allocator setting in its environment, unless the caller
/// has set one. Without it the C library keeps the freed memory of each worker thread for that
/// thread, so the idle threads hold what their last jobs took and a run grows past the memory budget
/// (measured: 1.10 GiB against 0.71 GiB for the same twelve jobs on four threads). The library reads
/// the setting only when a program starts, hence the second start; the process stays the same one,
/// with its id, its input and its output. When that cannot be done the run goes on without the
/// setting.
fn start_with_allocator_setting() {
    let (name, value) = ALLOCATOR_SETTING;
    if std::env::var_os(name).is_some() {
        return;
    }
    if let Ok(program) = std::env::current_exe() {
        // This returns only when the program could not be started.
        let _ = std::process::Command::new(program)
            .args(std::env::args_os().skip(1))
            .env(name, value)
            .exec();
    }
}

fn finish(outcome: Result<(), String>) -> ExitCode {
    match outcome {
        Ok(()) => ExitCode::SUCCESS,
        Err(message) => {
            eprintln!("rustprism: {message}");
            ExitCode::from(2)
        }
    }
}

fn main() -> ExitCode {
    let args: Vec<String> = std::env::args().skip(1).collect();
    match parse_args(&args) {
        Some(Command::Version) => {
            println!("rustprism {}", env!("CARGO_PKG_VERSION"));
            ExitCode::SUCCESS
        }
        Some(Command::Convert(options)) => {
            start_with_allocator_setting();
            finish(run_convert(&options))
        }
        None => {
            eprintln!("{USAGE}");
            ExitCode::from(2)
        }
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    fn limits(max_source_pixels: u64, budget: u64) -> Limits {
        Limits {
            max_source_pixels,
            budget: Budget::new(budget),
        }
    }

    fn plan(format: &str) -> convert::Plan {
        let job = format!(r#"{{"source":"/s","target":"/t","format":"{format}"}}"#);
        match serde_json::from_str::<ConvertJob>(&job).map(|job| job.plan()) {
            Ok(Ok(plan)) => plan,
            _ => unreachable!("a test job must parse"),
        }
    }

    fn header(kind: source::Kind, width: u32, height: u32, progressive: bool) -> source::Header {
        source::Header {
            kind,
            width,
            height,
            alpha: false,
            progressive,
            deep: false,
        }
    }

    #[test]
    fn the_defaults_are_the_documented_ones() {
        let Some(Command::Convert(options)) = parse_args(&["convert".to_owned()]) else {
            unreachable!("the mode alone is a run");
        };
        assert_eq!(options.max_source_pixels, 64_000_000);
        assert_eq!(MEMORY_BUDGET, 1 << 30);
    }

    #[test]
    fn a_mode_is_needed_and_the_version_is_asked_alone() {
        let args = |list: &[&str]| list.iter().map(|a| (*a).to_owned()).collect::<Vec<_>>();
        assert!(parse_args(&[]).is_none());
        assert!(parse_args(&args(&["--threads", "2"])).is_none());
        assert!(parse_args(&args(&["draw"])).is_none());
        assert!(matches!(
            parse_args(&args(&["--version"])),
            Some(Command::Version)
        ));
        assert!(matches!(
            parse_args(&args(&["convert", "--threads", "2"])),
            Some(Command::Convert(Options { threads: 2, .. }))
        ));
    }

    #[test]
    fn more_threads_than_cores_are_not_started() {
        assert_eq!(worker_threads(0, 8), 8);
        assert_eq!(worker_threads(3, 8), 3);
        assert_eq!(worker_threads(8, 8), 8);
        assert_eq!(worker_threads(64, 8), 8);
        assert_eq!(worker_threads(4, 0), 1);
    }

    #[test]
    fn the_pixel_cap_can_be_lowered_and_not_raised() {
        let cap = |value: &str| {
            let args = [
                "convert".to_owned(),
                "--max-source-pixels".to_owned(),
                value.to_owned(),
            ];
            match parse_args(&args) {
                Some(Command::Convert(options)) => Some(options.max_source_pixels),
                _ => None,
            }
        };
        assert_eq!(cap("1000"), Some(1000));
        assert_eq!(cap("1"), Some(1));
        assert_eq!(cap("0"), None);
        assert_eq!(cap("64000001"), Some(64_000_000));
        assert_eq!(cap("18446744073709551615"), Some(64_000_000));
        assert_eq!(cap("-1"), None);
    }

    #[test]
    fn more_pixels_than_the_cap_is_refused_whatever_the_budget() {
        let limits = limits(1_000_000, u64::MAX);
        let at_cap = header(source::Kind::Jpeg, 1000, 1000, false);
        let over = header(source::Kind::Jpeg, 1000, 1001, false);
        assert!(weigh(&limits, 10, &at_cap, &plan("webp")).is_ok());
        assert_eq!(
            weigh(&limits, 10, &over, &plan("webp")),
            Err(refused("source_too_large"))
        );
        let largest = header(source::Kind::Png, u32::MAX, u32::MAX, false);
        assert_eq!(
            weigh(&limits, 10, &largest, &plan("avif")),
            Err(refused("source_too_large"))
        );
    }

    #[test]
    fn a_file_is_weighed_by_its_length_and_refused_over_the_whole_budget() {
        let limits = limits(64_000_000, 4_000_000);
        assert_eq!(weigh_file(&limits, 0), Ok(0));
        assert_eq!(weigh_file(&limits, 4_000_000), Ok(4_000_000));
        assert_eq!(
            weigh_file(&limits, 4_000_001),
            Err(refused("source_too_large"))
        );
    }

    #[test]
    fn a_job_weighs_the_larger_of_its_decoding_and_its_encoding() {
        let limits = limits(64_000_000, 1 << 30);
        let pixels = 1000 * 1000;
        let weight =
            |file, header: &source::Header, format| weigh(&limits, file, header, &plan(format));
        // Encoding outweighs decoding: the pixels and what the encoder takes for each.
        let baseline = header(source::Kind::Jpeg, 1000, 1000, false);
        assert_eq!(weight(100_000, &baseline, "avif"), Ok((3 + 29) * pixels));
        assert_eq!(weight(100_000, &baseline, "webp"), Ok((3 + 10) * pixels));
        let alpha = source::Header {
            alpha: true,
            ..header(source::Kind::Png, 1000, 1000, false)
        };
        assert_eq!(weight(100_000, &alpha, "avif"), Ok((4 + 36) * pixels));
        assert_eq!(weight(100_000, &alpha, "webp"), Ok((4 + 32) * pixels));
        // Decoding outweighs encoding: a large file of a progressive JPEG, kept next to its
        // coefficients.
        let progressive = header(source::Kind::Jpeg, 1000, 1000, true);
        assert_eq!(
            weight(5_000_000, &progressive, "webp"),
            Ok(5_000_000 + 9 * pixels)
        );
        assert_eq!(weight(100_000, &progressive, "webp"), Ok(13 * pixels));
    }

    /// A folder for the files of one test, removed with it.
    struct Folder(std::path::PathBuf);

    impl Folder {
        fn new(name: &str) -> Self {
            let path =
                std::env::temp_dir().join(format!("rustprism-unit-{}-{name}", std::process::id()));
            assert!(std::fs::create_dir_all(&path).is_ok());
            Self(path)
        }

        fn path(&self, name: &str) -> String {
            self.0.join(name).to_string_lossy().into_owned()
        }
    }

    impl Drop for Folder {
        fn drop(&mut self) {
            let _ = std::fs::remove_dir_all(&self.0);
        }
    }

    fn jobs(folder: &Folder, source: &str, count: usize) -> Vec<ConvertJob> {
        let list: Vec<String> = (0..count)
            .map(|i| {
                format!(
                    r#"{{"source":"{source}","target":"{}","format":"webp","min_saving_percent":0}}"#,
                    folder.path(&format!("{i}.webp"))
                )
            })
            .collect();
        match serde_json::from_str::<ConvertList>(&format!(r#"{{"jobs":[{}]}}"#, list.join(","))) {
            Ok(list) => list.jobs,
            Err(e) => unreachable!("test jobs must parse: {e}"),
        }
    }

    #[test]
    fn jobs_that_do_not_fit_together_wait_and_are_all_converted_in_input_order() {
        let folder = Folder::new("budget");
        let source = folder.path("source.png");
        let picture = image::RgbImage::from_fn(64, 48, |x, y| image::Rgb([x as u8, y as u8, 90]));
        assert!(picture.save(&source).is_ok());
        let jobs = jobs(&folder, &source, 12);
        // 64 x 48 pixels weigh 39,936 bytes as a WebP job: one fits in this budget, two do not, so
        // every job but the one running lets its file go, waits and reads it again.
        let weight = (3 + 10) * 64 * 48;
        for budget in [weight + weight / 2, weight - 1, 1 << 30] {
            let limits = limits(64_000_000, budget);
            let pool = rayon::ThreadPoolBuilder::new().num_threads(4).build();
            let Ok(pool) = pool else {
                unreachable!("a thread pool");
            };
            let results = pool.install(|| convert_jobs(&jobs, &limits));
            assert_eq!(results.len(), jobs.len());
            for (result, job) in results.iter().zip(&jobs) {
                assert_eq!(result.status, Status::Ok, "{result:?}");
                assert_eq!(result.target, job.target);
                assert_eq!((result.width, result.height), (Some(64), Some(48)));
            }
        }
    }

    #[test]
    fn a_panic_in_a_job_costs_that_result_only() {
        let stopped: Result<(), Stop> = guarded(|| unreachable!("a parser that gives up"));
        assert_eq!(stopped, Err(failed("internal error")));
        assert_eq!(guarded(|| Ok(7)), Ok(7));
    }

    #[test]
    fn decoding_is_weighed_by_type() {
        let pixels = 1000 * 1000;
        let png = header(source::Kind::Png, 1000, 1000, false);
        let alpha = source::Header { alpha: true, ..png };
        assert_eq!(
            header(source::Kind::Jpeg, 1000, 1000, false).decode_bytes(),
            3 * pixels
        );
        assert_eq!(
            header(source::Kind::Jpeg, 1000, 1000, true).decode_bytes(),
            9 * pixels
        );
        assert_eq!(png.decode_bytes(), 4 * pixels);
        assert_eq!(alpha.decode_bytes(), 6 * pixels);
        let deep = source::Header { deep: true, ..png };
        let deep_alpha = source::Header {
            deep: true,
            ..alpha
        };
        assert_eq!(deep.decode_bytes(), 9 * pixels);
        assert_eq!(deep_alpha.decode_bytes(), 12 * pixels);
    }
}
