//! Draws resized pictures from a job list.
//!
//! The job list is JSON on stdin: `{"jobs":[{"source":"/abs/original","sizes":[{"target":"/abs/file",
//! "width":240,"height":300,"keep_aspect_ratio":true,"keep_frame":true,"keep_transparency":true,
//! "constrain_only":true,"background":[255,255,255],"quality":80}]}]}`. Each original is decoded once
//! and every size is drawn with the geometry and pixel rules of the framework's GD image adapter.
//! The result is JSON on stdout: `{"version":"…","results":[{"source":…,"target":…,"status":"ok" |
//! "refused" | "failed","reason":…}]}`, one entry per size in input order. A refused or failed size
//! writes no file; the caller draws it with its own image code.
//!
//! `rustprism convert` reads another job list, `{"jobs":[{"source":"/abs/original","target":
//! "/abs/copy.avif","format":"avif"}]}`, and writes an AVIF or WebP copy of each original, kept only
//! when it is smaller than the original by a wanted share; its results add `not_smaller` and the
//! byte counts and size of the copy.
//!
//! Exit status: 0 when the list was processed (whatever the single results), 2 on a usage error or
//! an unreadable job list.

mod convert;
mod draw;
mod job;

use std::io::{Read, Write};
use std::panic::{AssertUnwindSafe, catch_unwind};
use std::path::Path;
use std::process::ExitCode;

use rayon::prelude::*;

use job::{
    ConvertJob, ConvertList, Converted, Job, JobList, Outcome, Report, Size, Status, Stop, failed,
    refused,
};

const USAGE: &str = "usage: rustprism [convert] [--threads N] [--max-source-pixels N] [--memory-budget BYTES] < jobs.json\n       rustprism --version";

/// An original with more pixels than this is left to the caller's own image code: 64 million pixels
/// decode to 192 MB of RGB. The caller can lower the cap, not raise it.
const MAX_SOURCE_PIXELS: u64 = 64_000_000;

/// Bytes the originals decoded at the same time may take together, unless the caller names its own.
const MEMORY_BUDGET: u64 = 1 << 30;

struct Options {
    threads: usize,
    max_source_pixels: u64,
    memory_budget: u64,
}

enum Command {
    Version,
    Run(Options),
    Convert(Options),
}

/// The mode is the first argument: `convert`, or none for drawing.
fn parse_args(args: &[String]) -> Option<Command> {
    match args.split_first() {
        Some((mode, rest)) if mode == "convert" => match parse_options(rest)? {
            Command::Run(options) => Some(Command::Convert(options)),
            other => Some(other),
        },
        _ => parse_options(args),
    }
}

fn parse_options(args: &[String]) -> Option<Command> {
    let mut options = Options {
        threads: 0,
        max_source_pixels: MAX_SOURCE_PIXELS,
        memory_budget: MEMORY_BUDGET,
    };
    let mut args = args.iter();
    while let Some(arg) = args.next() {
        match arg.as_str() {
            "--version" => return Some(Command::Version),
            "--threads" => options.threads = args.next()?.parse().ok().filter(|n| *n > 0)?,
            "--max-source-pixels" => {
                let cap: u64 = args.next()?.parse().ok()?;
                options.max_source_pixels = cap.min(MAX_SOURCE_PIXELS);
            }
            "--memory-budget" => {
                options.memory_budget = args.next()?.parse().ok().filter(|n| *n > 0)?;
            }
            _ => return None,
        }
    }
    Some(Command::Run(options))
}

/// The worker threads for `asked` (0: as many as the cores this process may use). More threads than
/// cores only take turns on them, so a larger number is cut to the cores.
fn worker_threads(asked: usize, cores: usize) -> usize {
    let cores = cores.max(1);
    if asked == 0 { cores } else { asked.min(cores) }
}

/// What one original may take.
///
/// Originals are decoded `threads` at a time, and each of those may take `share`, the budget divided
/// by the threads, so together they stay inside the budget. An original that needs more than its
/// share waits and is decoded after the others, alone. One with more pixels than the cap, or a file
/// larger than the whole budget, is refused.
#[derive(Clone, Copy, Debug)]
struct Limits {
    max_source_pixels: u64,
    budget: u64,
    share: u64,
}

impl Limits {
    fn new(options: &Options, threads: usize) -> Self {
        let threads = u64::try_from(threads.max(1)).unwrap_or(u64::MAX);
        Self {
            max_source_pixels: options.max_source_pixels,
            budget: options.memory_budget,
            share: options.memory_budget / threads,
        }
    }
}

/// When an original is decoded.
#[derive(PartialEq, Eq, Debug)]
enum Turn {
    /// Now, next to the others.
    Now,
    /// After the others, alone: it needs more than its share.
    Alone,
}

/// Weighs a file of `file_bytes` against the limits, with its header once that has been read.
fn weigh(limits: &Limits, file_bytes: u64, header: Option<&draw::Header>) -> Result<Turn, Stop> {
    let too_large = || refused("source_too_large");
    if file_bytes > limits.budget {
        return Err(too_large());
    }
    let mut needed = file_bytes;
    if let Some(header) = header {
        if header.pixels() > limits.max_source_pixels {
            return Err(too_large());
        }
        needed = needed.saturating_add(header.decode_bytes());
    }
    Ok(if needed > limits.share {
        Turn::Alone
    } else {
        Turn::Now
    })
}

fn draw_size(source: &draw::Source, size: &Size) -> Result<(), Stop> {
    let rules = draw::Rules {
        keep_aspect_ratio: size.keep_aspect_ratio,
        keep_frame: size.keep_frame,
        constrain_only: size.constrain_only,
    };
    let geometry = draw::geometry(source.width, source.height, size.width, size.height, rules)
        .ok_or_else(|| refused("geometry"))?;
    let paint = draw::Paint {
        keep_transparency: size.keep_transparency,
        background: size.background,
    };
    let frame = draw::render(source, geometry, paint)?;
    let bytes = draw::encode(source.kind, &frame, job::jpeg_quality(size.quality)?)?;
    draw::write_atomic(Path::new(&size.target), &bytes).map_err(|e| failed(format!("write: {e}")))
}

/// A panic in a decoder or encoder must cost one result, not the run.
fn guarded<T>(work: impl FnOnce() -> Result<T, Stop>) -> Result<T, Stop> {
    catch_unwind(AssertUnwindSafe(work)).unwrap_or_else(|_| Err(failed("internal error")))
}

/// An original, decoded, with the length of its file, or put off until it can be decoded alone.
enum Loaded {
    Source(draw::Source, u64),
    Later,
}

/// How a mode reads an original: what its header check refuses, and how its pixels are decoded.
struct Reader {
    inspect: fn(&[u8]) -> Result<draw::Header, Stop>,
    decode: fn(&[u8], &draw::Header) -> Result<draw::Source, Stop>,
}

const DRAWING: Reader = Reader {
    inspect: draw::inspect,
    decode: draw::decode,
};

const CONVERTING: Reader = Reader {
    inspect: convert::inspect,
    decode: draw::decode_exact,
};

/// Reads and decodes an original when the limits allow it now; `alone` says its turn alone has come.
/// The file's length is weighed before the file is read, its header before anything is decoded.
fn load(source: &str, reader: &Reader, limits: &Limits, alone: bool) -> Result<Loaded, Stop> {
    if !source.starts_with('/') {
        return Err(refused("path_not_absolute"));
    }
    let unreadable = |e: std::io::Error| failed(format!("read: {e}"));
    let file = std::fs::File::open(source).map_err(unreadable)?;
    let length = file.metadata().map_err(unreadable)?.len();
    if weigh(limits, length, None)? == Turn::Alone && !alone {
        return Ok(Loaded::Later);
    }
    let mut bytes = Vec::new();
    file.take(length)
        .read_to_end(&mut bytes)
        .map_err(unreadable)?;
    let header = (reader.inspect)(&bytes)?;
    if weigh(limits, length, Some(&header))? == Turn::Alone && !alone {
        return Ok(Loaded::Later);
    }
    guarded(|| (reader.decode)(&bytes, &header)).map(|source| Loaded::Source(source, length))
}

/// Why each size of each job is not drawn; `None` while it still may be, and when it was.
type Stops = Vec<Vec<Option<Stop>>>;

/// Draws every size still wanted of the decoded originals (job number and pixels), all in parallel.
fn draw_sizes(jobs: &[Job], sources: &[(usize, draw::Source)], stops: &mut Stops) {
    let wanted: Vec<(usize, &draw::Source, usize)> = sources
        .iter()
        .flat_map(|(job, source)| {
            let open = stops[*job].iter().enumerate();
            open.filter(|(_, stop)| stop.is_none())
                .map(move |(size, _)| (*job, source, size))
        })
        .collect();
    let drawn: Vec<Option<Stop>> = wanted
        .par_iter()
        .map(|(job, source, size)| guarded(|| draw_size(source, &jobs[*job].sizes[*size])).err())
        .collect();
    for ((job, _, size), stop) in wanted.into_iter().zip(drawn) {
        stops[job][size] = stop;
    }
}

/// Decodes each original once, when at least one of its sizes passes its checks, and draws the sizes.
/// `threads` originals are decoded at a time and their sizes drawn before the next ones are decoded;
/// the originals that need more than their share of the memory budget follow one by one.
fn run_jobs(jobs: &[Job], limits: &Limits, threads: usize) -> Vec<Outcome> {
    let mut stops: Stops = jobs
        .iter()
        .map(|job| job.sizes.iter().map(|size| size.precheck().err()).collect())
        .collect();
    let stop_all = |stops: &mut Stops, job: usize, stop: &Stop| {
        stops[job]
            .iter_mut()
            .filter(|s| s.is_none())
            .for_each(|s| *s = Some(stop.clone()));
    };
    let numbers: Vec<usize> = (0..jobs.len())
        .filter(|job| stops[*job].iter().any(Option::is_none))
        .collect();
    let mut later = Vec::new();
    for group in numbers.chunks(threads.max(1)) {
        let loaded: Vec<Result<Loaded, Stop>> = group
            .par_iter()
            .map(|job| load(&jobs[*job].source, &DRAWING, limits, false))
            .collect();
        let mut sources = Vec::new();
        for (job, loaded) in group.iter().zip(loaded) {
            match loaded {
                Ok(Loaded::Source(source, _)) => sources.push((*job, source)),
                Ok(Loaded::Later) => later.push(*job),
                Err(stop) => stop_all(&mut stops, *job, &stop),
            }
        }
        draw_sizes(jobs, &sources, &mut stops);
    }
    for job in later {
        match load(&jobs[job].source, &DRAWING, limits, true) {
            Ok(Loaded::Source(source, _)) => draw_sizes(jobs, &[(job, source)], &mut stops),
            Ok(Loaded::Later) => stop_all(&mut stops, job, &refused("source_too_large")),
            Err(stop) => stop_all(&mut stops, job, &stop),
        }
    }
    jobs.iter()
        .zip(stops)
        .flat_map(|(job, stops)| {
            job.sizes.iter().zip(stops).map(|(size, stop)| {
                let (status, reason) = stop.map_or((Status::Ok, None), |(status, reason)| {
                    (status, Some(reason))
                });
                Outcome {
                    source: job.source.clone(),
                    target: size.target.clone(),
                    status,
                    reason,
                }
            })
        })
        .collect()
}

/// One convert job when its original may be decoded now; `None` when it has to wait for its turn
/// alone. The original is read, scaled and encoded by the calling thread, so a worker thread holds
/// one decoded original at a time.
fn convert_job(
    job: &ConvertJob,
    plan: &Result<convert::Plan, Stop>,
    limits: &Limits,
    alone: bool,
) -> Option<Result<convert::Done, Stop>> {
    let plan = match plan {
        Ok(plan) => plan,
        Err(stop) => return Some(Err(stop.clone())),
    };
    match load(&job.source, &CONVERTING, limits, alone) {
        Ok(Loaded::Source(source, bytes_in)) => Some(guarded(|| {
            convert::convert(plan, &source, bytes_in, Path::new(&job.target))
        })),
        Ok(Loaded::Later) if alone => Some(Err(refused("source_too_large"))),
        Ok(Loaded::Later) => None,
        Err(stop) => Some(Err(stop)),
    }
}

/// Converts every job, as many at a time as there are threads; the originals that need more than
/// their share of the memory budget follow one by one.
fn convert_jobs(jobs: &[ConvertJob], limits: &Limits) -> Vec<Converted> {
    let plans: Vec<Result<convert::Plan, Stop>> = jobs.iter().map(ConvertJob::plan).collect();
    let mut done: Vec<Option<Result<convert::Done, Stop>>> = jobs
        .par_iter()
        .zip(&plans)
        .map(|(job, plan)| convert_job(job, plan, limits, false))
        .collect();
    for ((job, plan), done) in jobs.iter().zip(&plans).zip(&mut done) {
        if done.is_none() {
            *done = convert_job(job, plan, limits, true);
        }
    }
    jobs.iter()
        .zip(done)
        .map(|(job, done)| {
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
            match done.unwrap_or_else(|| Err(failed("internal error"))) {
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

/// The job list of a mode from stdin.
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
    work: impl FnOnce(&Limits, usize) -> Vec<T> + Send,
) -> Result<(), String> {
    let cores = std::thread::available_parallelism().map_or(1, usize::from);
    let pool = rayon::ThreadPoolBuilder::new()
        .num_threads(worker_threads(options.threads, cores))
        .build()
        .map_err(|e| format!("thread pool: {e}"))?;
    let threads = pool.current_num_threads();
    let limits = Limits::new(options, threads);
    let results = pool.install(|| work(&limits, threads));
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

fn run(options: &Options) -> Result<(), String> {
    let list: JobList = read_list()?;
    report(options, |limits, threads| {
        run_jobs(&list.jobs, limits, threads)
    })
}

fn run_convert(options: &Options) -> Result<(), String> {
    let list: ConvertList = read_list()?;
    report(options, |limits, _| convert_jobs(&list.jobs, limits))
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
        Some(Command::Run(options)) => finish(run(&options)),
        Some(Command::Convert(options)) => finish(run_convert(&options)),
        None => {
            eprintln!("{USAGE}");
            ExitCode::from(2)
        }
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    fn limits(max_source_pixels: u64, budget: u64, threads: usize) -> Limits {
        let options = Options {
            threads,
            max_source_pixels,
            memory_budget: budget,
        };
        Limits::new(&options, threads)
    }

    fn header(kind: draw::Kind, width: u32, height: u32, progressive: bool) -> draw::Header {
        draw::Header {
            kind,
            width,
            height,
            alpha: false,
            progressive,
        }
    }

    #[test]
    fn the_defaults_are_the_documented_ones() {
        let Some(Command::Run(options)) = parse_args(&[]) else {
            unreachable!("no arguments is a run");
        };
        assert_eq!(options.max_source_pixels, 64_000_000);
        assert_eq!(options.memory_budget, 1 << 30);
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
            let args = ["--max-source-pixels".to_owned(), value.to_owned()];
            match parse_args(&args) {
                Some(Command::Run(options)) => Some(options.max_source_pixels),
                _ => None,
            }
        };
        assert_eq!(cap("1000"), Some(1000));
        assert_eq!(cap("0"), Some(0));
        assert_eq!(cap("64000001"), Some(64_000_000));
        assert_eq!(cap("18446744073709551615"), Some(64_000_000));
        assert_eq!(cap("-1"), None);
    }

    #[test]
    fn more_pixels_than_the_cap_is_refused_whatever_the_budget() {
        let limits = limits(1_000_000, u64::MAX, 1);
        let at_cap = header(draw::Kind::Jpeg, 1000, 1000, false);
        let over = header(draw::Kind::Jpeg, 1000, 1001, false);
        assert_eq!(weigh(&limits, 10, Some(&at_cap)), Ok(Turn::Now));
        assert_eq!(
            weigh(&limits, 10, Some(&over)),
            Err(refused("source_too_large"))
        );
        let largest = header(draw::Kind::Png, u32::MAX, u32::MAX, false);
        assert_eq!(
            weigh(&limits, 10, Some(&largest)),
            Err(refused("source_too_large"))
        );
    }

    #[test]
    fn an_original_over_its_share_of_the_budget_waits_for_its_turn_alone() {
        // Four threads share 4,000,000 bytes: 1,000,000 each.
        let limits = limits(64_000_000, 4_000_000, 4);
        // 500 x 600 baseline JPEG: 900,000 bytes of pixels and a 100,000 byte file fit exactly.
        let fits = header(draw::Kind::Jpeg, 500, 600, false);
        assert_eq!(weigh(&limits, 100_000, Some(&fits)), Ok(Turn::Now));
        assert_eq!(weigh(&limits, 100_001, Some(&fits)), Ok(Turn::Alone));
        // The same picture stored progressively also needs its coefficients.
        let progressive = header(draw::Kind::Jpeg, 500, 600, true);
        assert_eq!(weigh(&limits, 100_000, Some(&progressive)), Ok(Turn::Alone));
        // A file is weighed by its length before it is read.
        assert_eq!(weigh(&limits, 1_000_000, None), Ok(Turn::Now));
        assert_eq!(weigh(&limits, 1_000_001, None), Ok(Turn::Alone));
        assert_eq!(weigh(&limits, 4_000_000, None), Ok(Turn::Alone));
        assert_eq!(
            weigh(&limits, 4_000_001, None),
            Err(refused("source_too_large"))
        );
    }

    #[test]
    fn decoding_is_weighed_by_type() {
        let pixels = 1000 * 1000;
        let png = header(draw::Kind::Png, 1000, 1000, false);
        let alpha = draw::Header { alpha: true, ..png };
        assert_eq!(
            header(draw::Kind::Jpeg, 1000, 1000, false).decode_bytes(),
            3 * pixels
        );
        assert_eq!(
            header(draw::Kind::Jpeg, 1000, 1000, true).decode_bytes(),
            9 * pixels
        );
        assert_eq!(png.decode_bytes(), 4 * pixels);
        assert_eq!(alpha.decode_bytes(), 6 * pixels);
    }
}
