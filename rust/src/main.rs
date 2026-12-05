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
//! Exit status: 0 when the list was processed (whatever the single results), 2 on a usage error or
//! an unreadable job list.

mod draw;
mod job;

use std::io::{Read, Write};
use std::panic::{AssertUnwindSafe, catch_unwind};
use std::path::Path;
use std::process::ExitCode;

use fast_image_resize::ResizeAlg;
use rayon::prelude::*;

use job::{Job, JobList, Outcome, Report, Size, Status, Stop, failed, refused};

const USAGE: &str =
    "usage: rustprism [--threads N] [--filter NAME] < jobs.json\n       rustprism --version";

struct Options {
    threads: usize,
    alg: ResizeAlg,
}

enum Command {
    Version,
    Run(Options),
}

fn parse_args(args: &[String]) -> Option<Command> {
    let mut options = Options {
        threads: 0,
        alg: draw::filter(draw::DEFAULT_FILTER)?,
    };
    let mut args = args.iter();
    while let Some(arg) = args.next() {
        match arg.as_str() {
            "--version" => return Some(Command::Version),
            "--threads" => options.threads = args.next()?.parse().ok().filter(|n| *n > 0)?,
            "--filter" => options.alg = draw::filter(args.next()?)?,
            _ => return None,
        }
    }
    Some(Command::Run(options))
}

fn draw_size(source: &draw::Source, size: &Size, alg: ResizeAlg) -> Result<(), Stop> {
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
    let frame = draw::render(source, geometry, paint, alg)?;
    let bytes = draw::encode(source.kind, &frame, job::jpeg_quality(size.quality)?)?;
    draw::write_atomic(Path::new(&size.target), &bytes).map_err(|e| failed(format!("write: {e}")))
}

/// A panic in a decoder or encoder must cost one result, not the run.
fn guarded<T>(work: impl FnOnce() -> Result<T, Stop>) -> Result<T, Stop> {
    catch_unwind(AssertUnwindSafe(work)).unwrap_or_else(|_| Err(failed("internal error")))
}

fn load(job: &Job) -> Result<draw::Source, Stop> {
    if !job.source.starts_with('/') {
        return Err(refused("path_not_absolute"));
    }
    let bytes = std::fs::read(&job.source).map_err(|e| failed(format!("read: {e}")))?;
    guarded(|| draw::decode(&bytes))
}

/// Decodes the original once, when at least one size passes its checks, and draws the sizes in parallel.
fn run_job(job: &Job, alg: ResizeAlg) -> Vec<Outcome> {
    let mut stops: Vec<Option<Stop>> = job.sizes.iter().map(|size| size.precheck().err()).collect();
    if stops.iter().any(Option::is_none) {
        match load(job) {
            Ok(source) => {
                let drawn: Vec<Option<Stop>> = job
                    .sizes
                    .par_iter()
                    .zip(&stops)
                    .map(|(size, stop)| {
                        stop.clone()
                            .or_else(|| guarded(|| draw_size(&source, size, alg)).err())
                    })
                    .collect();
                stops = drawn;
            }
            Err(stop) => stops
                .iter_mut()
                .filter(|s| s.is_none())
                .for_each(|s| *s = Some(stop.clone())),
        }
    }
    job.sizes
        .iter()
        .zip(stops)
        .map(|(size, stop)| {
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
        .collect()
}

fn run(options: &Options) -> Result<(), String> {
    let mut input = String::new();
    std::io::stdin()
        .read_to_string(&mut input)
        .map_err(|e| format!("job list unreadable: {e}"))?;
    let list: JobList =
        serde_json::from_str(&input).map_err(|e| format!("job list unreadable: {e}"))?;
    let pool = rayon::ThreadPoolBuilder::new()
        .num_threads(options.threads)
        .build()
        .map_err(|e| format!("thread pool: {e}"))?;
    let results = pool.install(|| {
        list.jobs
            .par_iter()
            .flat_map_iter(|job| run_job(job, options.alg))
            .collect()
    });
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

fn main() -> ExitCode {
    let args: Vec<String> = std::env::args().skip(1).collect();
    match parse_args(&args) {
        Some(Command::Version) => {
            println!("rustprism {}", env!("CARGO_PKG_VERSION"));
            ExitCode::SUCCESS
        }
        Some(Command::Run(options)) => match run(&options) {
            Ok(()) => ExitCode::SUCCESS,
            Err(message) => {
                eprintln!("rustprism: {message}");
                ExitCode::from(2)
            }
        },
        None => {
            eprintln!("{USAGE}");
            ExitCode::from(2)
        }
    }
}
