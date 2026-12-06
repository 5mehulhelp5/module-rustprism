//! The convert mode end to end: job list in, AVIF and WebP copies and results out.

#![allow(clippy::expect_used)]

use std::fs;
use std::io::Write;
use std::os::unix::fs::PermissionsExt;
use std::path::{Path, PathBuf};
use std::process::{Command, Stdio};
use std::sync::atomic::{AtomicU32, Ordering};

use image::{DynamicImage, ImageFormat, Rgb, RgbImage, Rgba, RgbaImage};
use serde_json::{Value, json};

static NEXT: AtomicU32 = AtomicU32::new(0);

/// A fresh folder that removes itself.
struct Dir(PathBuf);

impl Dir {
    fn new() -> Self {
        let path = std::env::temp_dir().join(format!(
            "rustprism-convert-test-{}-{}",
            std::process::id(),
            NEXT.fetch_add(1, Ordering::Relaxed)
        ));
        fs::create_dir_all(&path).expect("temp dir");
        Self(path)
    }

    fn path(&self, name: &str) -> String {
        self.0.join(name).to_string_lossy().into_owned()
    }

    fn names(&self) -> Vec<String> {
        let mut names: Vec<String> = fs::read_dir(&self.0)
            .expect("list")
            .map(|e| e.expect("entry").file_name().to_string_lossy().into_owned())
            .collect();
        names.sort();
        names
    }
}

impl Drop for Dir {
    fn drop(&mut self) {
        let _ = fs::remove_dir_all(&self.0);
    }
}

/// Runs the program under a shell `setup` (a umask or a limit) and returns exit status and stdout.
fn run_with(args: &[&str], setup: &str, stdin: &str) -> (i32, String) {
    let mut child = Command::new("sh")
        .arg("-c")
        .arg(format!("{setup}; exec \"$0\" \"$@\""))
        .arg(env!("CARGO_BIN_EXE_rustprism"))
        .args(args)
        .stdin(Stdio::piped())
        .stdout(Stdio::piped())
        .stderr(Stdio::piped())
        .spawn()
        .expect("spawn");
    child
        .stdin
        .take()
        .expect("stdin")
        .write_all(stdin.as_bytes())
        .expect("write stdin");
    let output = child.wait_with_output().expect("wait");
    (
        output.status.code().unwrap_or(-1),
        String::from_utf8_lossy(&output.stdout).into_owned(),
    )
}

/// Converts a job list with the given options and returns the results array.
fn results_with(options: &[&str], jobs: &[Value]) -> Vec<Value> {
    let mut args = vec!["convert"];
    args.extend_from_slice(options);
    let (code, stdout) = run_with(&args, "umask 0002", &json!({ "jobs": jobs }).to_string());
    assert_eq!(code, 0, "stdout: {stdout}");
    let report: Value = serde_json::from_str(&stdout).expect("report is JSON");
    assert_eq!(report["version"], env!("CARGO_PKG_VERSION"));
    report["results"].as_array().expect("results").clone()
}

fn results(jobs: &[Value]) -> Vec<Value> {
    results_with(&["--threads", "2"], jobs)
}

fn job(source: &str, target: &str, format: &str) -> Value {
    json!({"source": source, "target": target, "format": format})
}

fn with(mut job: Value, key: &str, value: Value) -> Value {
    job[key] = value;
    job
}

/// A picture with soft colour gradients and a fine texture, the same on every run.
fn photo(width: u32, height: u32) -> RgbImage {
    RgbImage::from_fn(width, height, |x, y| {
        let (fx, fy) = (f64::from(x), f64::from(y));
        let wave = |a: f64, b: f64, c: f64| 128.0 + 90.0 * (fx / a + fy / b + c).sin();
        let grain = 14.0 * (fx * 1.9).sin() * (fy * 1.3).cos();
        let level = |v: f64| (v + grain).clamp(0.0, 255.0).round() as u8;
        Rgb([
            level(wave(31.0, 47.0, 0.0)),
            level(wave(53.0, 29.0, 2.0)),
            level(wave(41.0, 37.0, 4.0)),
        ])
    })
}

fn jpeg_bytes(picture: &RgbImage) -> Vec<u8> {
    jpeg_bytes_at(picture, 92)
}

fn jpeg_bytes_at(picture: &RgbImage, quality: u8) -> Vec<u8> {
    let mut bytes = Vec::new();
    image::codecs::jpeg::JpegEncoder::new_with_quality(&mut bytes, quality)
        .encode_image(picture)
        .expect("jpeg");
    bytes
}

fn png_bytes(picture: DynamicImage) -> Vec<u8> {
    let mut bytes = Vec::new();
    picture
        .write_to(&mut std::io::Cursor::new(&mut bytes), ImageFormat::Png)
        .expect("png");
    bytes
}

/// Writes the photo as `photo.jpg` and `photo.png` and returns the two paths.
fn photos(dir: &Dir, width: u32, height: u32) -> [String; 2] {
    let picture = photo(width, height);
    let (jpeg, png) = (dir.path("photo.jpg"), dir.path("photo.png"));
    fs::write(&jpeg, jpeg_bytes(&picture)).expect("write jpeg");
    fs::write(&png, png_bytes(DynamicImage::ImageRgb8(picture))).expect("write png");
    [jpeg, png]
}

/// A decoded copy: its size, whether the file carries an alpha channel, and its pixels as RGBA.
struct Copy {
    width: u32,
    height: u32,
    alpha: bool,
    pixels: Vec<[u8; 4]>,
}

impl Copy {
    fn at(&self, x: u32, y: u32) -> [u8; 4] {
        self.pixels[(y * self.width + x) as usize]
    }
}

/// Decodes a written copy with a decoder that shares no code with the program's encoders. The file
/// type is taken from the content; an AVIF must be 8 bits deep.
fn decode(path: &str) -> Copy {
    let bytes = fs::read(path).expect("read copy");
    if bytes.starts_with(b"RIFF") && bytes.get(8..12) == Some(b"WEBP".as_slice()) {
        let picture =
            image::load_from_memory_with_format(&bytes, ImageFormat::WebP).expect("decode webp");
        let alpha = picture.color().has_alpha();
        let rgba = picture.into_rgba8();
        return Copy {
            width: rgba.width(),
            height: rgba.height(),
            alpha,
            pixels: rgba.pixels().map(|p| p.0).collect(),
        };
    }
    assert_eq!(bytes.get(4..12), Some(b"ftypavif".as_slice()), "an AVIF");
    let decoder = avif_decode::Decoder::from_avif(&bytes).expect("read avif");
    match decoder.to_image().expect("decode avif") {
        avif_decode::Image::Rgb8(picture) => Copy {
            width: u32::try_from(picture.width()).expect("width"),
            height: u32::try_from(picture.height()).expect("height"),
            alpha: false,
            pixels: picture.pixels().map(|p| [p.r, p.g, p.b, 255]).collect(),
        },
        avif_decode::Image::Rgba8(picture) => Copy {
            width: u32::try_from(picture.width()).expect("width"),
            height: u32::try_from(picture.height()).expect("height"),
            alpha: true,
            pixels: picture.pixels().map(|p| [p.r, p.g, p.b, p.a]).collect(),
        },
        _ => unreachable!("an 8-bit colour picture is expected"),
    }
}

fn near(got: &[u8], want: &[u8], by: u8) -> bool {
    got.iter().zip(want).all(|(g, w)| g.abs_diff(*w) <= by)
}

fn file_len(path: &str) -> u64 {
    fs::metadata(path).expect("metadata").len()
}

fn png_chunk(name: &[u8; 4], body: &[u8]) -> Vec<u8> {
    let mut out = u32::try_from(body.len())
        .expect("len")
        .to_be_bytes()
        .to_vec();
    out.extend_from_slice(name);
    out.extend_from_slice(body);
    let mut crc = crc32fast::Hasher::new();
    crc.update(name);
    crc.update(body);
    out.extend_from_slice(&crc.finalize().to_be_bytes());
    out
}

/// A PNG with extra chunks placed right after its header.
fn png_with(png: &[u8], chunks: &[Vec<u8>]) -> Vec<u8> {
    let mut out = png[..33].to_vec();
    chunks.iter().for_each(|chunk| out.extend_from_slice(chunk));
    out.extend_from_slice(&png[33..]);
    out
}

/// A PNG with extra chunks placed behind its picture data, before the end chunk.
fn png_ending_with(png: &[u8], chunks: &[Vec<u8>]) -> Vec<u8> {
    let end = png.len() - 12;
    let mut out = png[..end].to_vec();
    chunks.iter().for_each(|chunk| out.extend_from_slice(chunk));
    out.extend_from_slice(&png[end..]);
    out
}

/// A progressive JPEG of the photo, 320 by 240. The other JPEGs here are baseline.
fn progressive_jpeg() -> Vec<u8> {
    let picture = photo(320, 240);
    let mut encoder = mozjpeg::Compress::new(mozjpeg::ColorSpace::JCS_RGB);
    encoder.set_size(320, 240);
    encoder.set_quality(90.0);
    encoder.set_progressive_mode();
    let mut started = encoder.start_compress(Vec::new()).expect("start");
    started.write_scanlines(picture.as_raw()).expect("rows");
    let bytes = started.finish().expect("finish");
    assert!(
        bytes.windows(2).any(|pair| pair == [0xFF, 0xC2]),
        "a progressive frame header"
    );
    bytes
}

/// A JPEG with an extra segment placed right after its start marker.
fn jpeg_with(jpeg: &[u8], marker: u8, body: &[u8]) -> Vec<u8> {
    let mut out = jpeg[..2].to_vec();
    out.extend_from_slice(&[0xFF, marker]);
    out.extend_from_slice(&u16::try_from(body.len() + 2).expect("len").to_be_bytes());
    out.extend_from_slice(body);
    out.extend_from_slice(&jpeg[2..]);
    out
}

fn fixed(value: f64) -> [u8; 4] {
    ((value * 65536.0).round() as i32).to_be_bytes()
}

/// The tone curve of sRGB as a parametric curve tag.
fn srgb_curve() -> Vec<u8> {
    let mut tag = b"para\0\0\0\0\0\x03\0\0".to_vec();
    for value in [2.4, 1.0 / 1.055, 0.055 / 1.055, 1.0 / 12.92, 0.04045] {
        tag.extend_from_slice(&fixed(value));
    }
    tag
}

/// The tone curve of sRGB as a table of 1024 points.
fn srgb_table() -> Vec<u8> {
    let mut tag = b"curv\0\0\0\0\0\0\x04\0".to_vec();
    for i in 0..1024 {
        let x = f64::from(i) / 1023.0;
        let y = if x <= 0.04045 {
            x / 12.92
        } else {
            ((x + 0.055) / 1.055).powf(2.4)
        };
        tag.extend_from_slice(&((y * 65535.0).round() as u16).to_be_bytes());
    }
    tag
}

/// A plain power curve tag.
fn gamma_curve(gamma: f64) -> Vec<u8> {
    let mut tag = b"curv\0\0\0\0\0\0\0\x01".to_vec();
    tag.extend_from_slice(&((gamma * 256.0).round() as u16).to_be_bytes());
    tag
}

const SRGB_COLORANTS: [[f64; 3]; 3] = [
    [0.4361, 0.2225, 0.0139],
    [0.3851, 0.7169, 0.0971],
    [0.1431, 0.0606, 0.7141],
];

/// The colorants of a wider gamut than sRGB.
const WIDE_COLORANTS: [[f64; 3]; 3] = [
    [0.5151, 0.2412, -0.0011],
    [0.2920, 0.6922, 0.0419],
    [0.1571, 0.0666, 0.7841],
];

/// A matrix colour profile for RGB data: three colorants and one tone curve for all channels.
fn profile(colorants: [[f64; 3]; 3], curve: &[u8]) -> Vec<u8> {
    let mut data = Vec::new();
    let mut table = 6u32.to_be_bytes().to_vec();
    let start = 128 + 4 + 6 * 12;
    let mut entry = |name: &[u8; 4], at: usize, len: usize| {
        table.extend_from_slice(name);
        table.extend_from_slice(&u32::try_from(start + at).expect("offset").to_be_bytes());
        table.extend_from_slice(&u32::try_from(len).expect("len").to_be_bytes());
    };
    for (name, xyz) in [b"rXYZ", b"gXYZ", b"bXYZ"].into_iter().zip(colorants) {
        entry(name, data.len(), 20);
        data.extend_from_slice(b"XYZ \0\0\0\0");
        xyz.iter().for_each(|v| data.extend_from_slice(&fixed(*v)));
    }
    for name in [b"rTRC", b"gTRC", b"bTRC"] {
        entry(name, data.len(), curve.len());
    }
    data.extend_from_slice(curve);
    let mut out = vec![0u8; 128];
    out[16..20].copy_from_slice(b"RGB ");
    out[36..40].copy_from_slice(b"acsp");
    out.extend_from_slice(&table);
    out.extend_from_slice(&data);
    let len = u32::try_from(out.len()).expect("len").to_be_bytes();
    out[..4].copy_from_slice(&len);
    out
}

fn jpeg_with_profile(jpeg: &[u8], profile: &[u8]) -> Vec<u8> {
    let mut body = b"ICC_PROFILE\0\x01\x01".to_vec();
    body.extend_from_slice(profile);
    jpeg_with(jpeg, 0xE2, &body)
}

fn png_with_profile(png: &[u8], profile: &[u8]) -> Vec<u8> {
    let mut packed = flate2::write::ZlibEncoder::new(Vec::new(), flate2::Compression::new(6));
    packed.write_all(profile).expect("pack");
    let mut body = b"profile\0\0".to_vec();
    body.extend_from_slice(&packed.finish().expect("pack"));
    png_with(png, &[png_chunk(b"iCCP", &body)])
}

/// An Exif block that asks viewers to show the picture in the given orientation.
fn exif(orientation: u8) -> Vec<u8> {
    let mut tiff = b"MM\0*\0\0\0\x08\0\x01\x01\x12\0\x03\0\0\0\x01\0".to_vec();
    tiff.extend_from_slice(&[orientation, 0, 0, 0, 0, 0, 0]);
    tiff
}

/// Converts `bytes` written as `name` to both formats and expects the given stop for each, and no
/// file besides the source.
fn assert_stopped(name: &str, bytes: &[u8], status: &str, reason_start: &str) {
    let dir = Dir::new();
    let source = dir.path(name);
    fs::write(&source, bytes).expect("write source");
    let got = results(&[
        job(&source, &dir.path("out.avif"), "avif"),
        job(&source, &dir.path("out.webp"), "webp"),
    ]);
    assert_eq!(got.len(), 2);
    for result in &got {
        assert_eq!(result["status"], status, "{name}: {result}");
        let reason = result["reason"].as_str().unwrap_or_default();
        assert!(reason.starts_with(reason_start), "{name}: {result}");
        assert!(result.get("bytes_out").is_none(), "{name}: {result}");
    }
    assert_eq!(dir.names(), [name], "{name}");
}

/// Converts `bytes` written as `name` to both formats and expects both written.
fn assert_converted(name: &str, bytes: &[u8]) {
    let dir = Dir::new();
    let source = dir.path(name);
    fs::write(&source, bytes).expect("write source");
    let got = results(&[
        job(&source, &dir.path("out.avif"), "avif"),
        job(&source, &dir.path("out.webp"), "webp"),
    ]);
    for result in &got {
        assert_eq!(result["status"], "ok", "{name}: {result}");
    }
    let mut wanted = [name, "out.avif", "out.webp"];
    wanted.sort_unstable();
    assert_eq!(dir.names(), wanted, "{name}");
}

#[test]
fn prints_its_version() {
    let (code, stdout) = run_with(&["--version"], "umask 0002", "");
    assert_eq!(code, 0);
    assert_eq!(
        stdout.trim(),
        format!("rustprism {}", env!("CARGO_PKG_VERSION"))
    );
}

/// The environment a running process was started with, as `NAME=value` entries.
fn environment_of(process: u32) -> Vec<String> {
    let raw = fs::read(format!("/proc/{process}/environ")).unwrap_or_default();
    raw.split(|byte| *byte == 0)
        .map(|entry| String::from_utf8_lossy(entry).into_owned())
        .collect()
}

#[test]
fn a_run_gives_itself_the_allocator_setting_unless_the_caller_set_one() {
    for (preset, wanted) in [
        (None, "MALLOC_TRIM_THRESHOLD_=131072"),
        (Some("262144"), "MALLOC_TRIM_THRESHOLD_=262144"),
    ] {
        let mut command = Command::new(env!("CARGO_BIN_EXE_rustprism"));
        command.args(["convert", "--threads", "1"]);
        command.env_remove("MALLOC_TRIM_THRESHOLD_");
        if let Some(value) = preset {
            command.env("MALLOC_TRIM_THRESHOLD_", value);
        }
        let mut child = command
            .stdin(Stdio::piped())
            .stdout(Stdio::piped())
            .spawn()
            .expect("spawn");
        // The run waits for its job list, in the same process it was started as.
        let started = std::time::Instant::now();
        let has_setting = |process| environment_of(process).iter().any(|entry| entry == wanted);
        while !has_setting(child.id()) && started.elapsed().as_secs() < 10 {
            std::thread::sleep(std::time::Duration::from_millis(20));
        }
        assert!(has_setting(child.id()), "{:?}", environment_of(child.id()));
        let arguments = fs::read(format!("/proc/{}/cmdline", child.id())).expect("cmdline");
        assert!(arguments.ends_with(b"\0convert\0--threads\x001\0"));
        child
            .stdin
            .take()
            .expect("stdin")
            .write_all(br#"{"jobs":[]}"#)
            .expect("write stdin");
        let output = child.wait_with_output().expect("wait");
        assert_eq!(output.status.code(), Some(0));
        let report: Value = serde_json::from_slice(&output.stdout).expect("report is JSON");
        assert_eq!(report["results"], json!([]));
    }
}

#[test]
fn a_bad_job_list_exits_with_two_and_an_empty_one_gives_no_results() {
    assert_eq!(run_with(&["convert"], "umask 0002", "not json").0, 2);
    assert_eq!(
        run_with(&["convert"], "umask 0002", r#"{"jobs":[{}]}"#).0,
        2
    );
    assert_eq!(run_with(&["convert", "--bogus"], "umask 0002", "").0, 2);
    assert_eq!(
        run_with(&["convert", "--memory-budget", "1000"], "umask 0002", "").0,
        2
    );
    assert_eq!(
        run_with(&[], "umask 0002", r#"{"jobs":[]}"#).0,
        2,
        "a mode is needed"
    );
    assert_eq!(
        run_with(&["--threads", "2", "convert"], "umask 0002", "").0,
        2,
        "the mode comes first"
    );
    assert!(results(&[]).is_empty());
}

#[test]
fn each_format_is_written_from_a_jpeg_and_from_a_png() {
    let dir = Dir::new();
    let original = photo(160, 120);
    let sources = photos(&dir, 160, 120);
    let mut jobs = Vec::new();
    for (source, from) in sources.iter().zip(["jpg", "png"]) {
        for format in ["avif", "webp"] {
            jobs.push(job(
                source,
                &dir.path(&format!("photo.{from}.{format}")),
                format,
            ));
        }
    }
    let got = results(&jobs);
    assert_eq!(got.len(), 4);
    for (result, wanted) in got.iter().zip(&jobs) {
        assert_eq!(result["status"], "ok", "{result}");
        assert_eq!(result["source"], wanted["source"]);
        assert_eq!(result["target"], wanted["target"]);
        assert!(result.get("reason").is_none(), "{result}");
        let (source, target) = (
            result["source"].as_str().expect("source"),
            result["target"].as_str().expect("target"),
        );
        assert_eq!(result["bytes_in"], file_len(source), "{result}");
        assert_eq!(result["bytes_out"], file_len(target), "{result}");
        assert_eq!(result["width"], 160, "{result}");
        assert_eq!(result["height"], 120, "{result}");
        assert!(
            file_len(target) * 10 < file_len(source) * 9,
            "at least a tenth smaller: {result}"
        );
        let copy = decode(target);
        assert_eq!((copy.width, copy.height), (160, 120), "{target}");
        assert!(!copy.alpha, "{target}");
        for (x, y) in [(5, 5), (80, 60), (150, 110), (20, 100)] {
            let (got, want) = (copy.at(x, y), original.get_pixel(x, y).0);
            assert!(
                near(&got[..3], &want, 28),
                "{target} at {x},{y}: {got:?} {want:?}"
            );
        }
    }
    assert_eq!(
        dir.names(),
        [
            "photo.jpg",
            "photo.jpg.avif",
            "photo.jpg.webp",
            "photo.png",
            "photo.png.avif",
            "photo.png.webp"
        ]
    );
}

#[test]
fn quality_has_the_documented_defaults() {
    let dir = Dir::new();
    let [_, png] = photos(&dir, 96, 64);
    let named = |name: &str, format: &str, edits: &[(&str, i64)]| {
        let target = dir.path(name);
        let job = edits
            .iter()
            .fold(job(&png, &target, format), |job, (key, value)| {
                with(job, key, json!(value))
            });
        let got = results(&[with(job, "min_saving_percent", json!(0))]);
        assert_eq!(got[0]["status"], "ok", "{}", got[0]);
        fs::read(&target).expect("read")
    };
    let webp = named("default.webp", "webp", &[]);
    assert_eq!(webp, named("q80.webp", "webp", &[("quality", 80)]));
    assert!(webp.len() > named("q50.webp", "webp", &[("quality", 50)]).len());
    assert!(webp.len() < named("q95.webp", "webp", &[("quality", 95)]).len());

    let avif = named("default.avif", "avif", &[]);
    assert_eq!(avif, named("q65.avif", "avif", &[("quality", 65)]));
    assert!(avif.len() > named("q40.avif", "avif", &[("quality", 40)]).len());
    assert!(avif.len() < named("q90.avif", "avif", &[("quality", 90)]).len());
}

/// Left third fully transparent, middle third half transparent, right third opaque.
fn cut_out(width: u32, height: u32) -> RgbaImage {
    let base = photo(width, height);
    RgbaImage::from_fn(width, height, |x, y| {
        let [r, g, b] = base.get_pixel(x, y).0;
        match x * 3 / width {
            0 => Rgba([r, g, b, 0]),
            1 => Rgba([200, 40, 40, 128]),
            _ => Rgba([40, 40, 200, 255]),
        }
    })
}

#[test]
fn a_png_with_alpha_keeps_it_in_both_formats() {
    let dir = Dir::new();
    let source = dir.path("cut.png");
    fs::write(
        &source,
        png_bytes(DynamicImage::ImageRgba8(cut_out(120, 60))),
    )
    .expect("write");
    for format in ["avif", "webp"] {
        let size = (120, 60);
        let target = dir.path(&format!("cut.{format}"));
        let got = results(&[job(&source, &target, format)]);
        assert_eq!(got[0]["status"], "ok", "{}", got[0]);
        let copy = decode(&target);
        assert_eq!((copy.width, copy.height), size, "{target}");
        assert!(copy.alpha, "{target} has an alpha channel");
        let (y, third) = (size.1 / 2, size.0 / 3);
        let clear = copy.at(third / 2, y);
        assert!(clear[3] <= 6, "{target} transparent: {clear:?}");
        let half = copy.at(third + third / 2, y);
        assert!(
            near(&half, &[200, 40, 40, 128], 16),
            "{target} half transparent: {half:?}"
        );
        let solid = copy.at(2 * third + third / 2, y);
        assert!(
            near(&solid, &[40, 40, 200, 255], 16),
            "{target} opaque: {solid:?}"
        );
    }
}

#[test]
fn a_png_whose_alpha_channel_is_fully_opaque_gets_no_alpha_channel() {
    let dir = Dir::new();
    let source = dir.path("opaque.png");
    let opaque = DynamicImage::ImageRgb8(photo(64, 48)).into_rgba8();
    fs::write(&source, png_bytes(DynamicImage::ImageRgba8(opaque))).expect("write");
    for format in ["avif", "webp"] {
        let target = dir.path(&format!("opaque.{format}"));
        let got = results(&[job(&source, &target, format)]);
        assert_eq!(got[0]["status"], "ok", "{}", got[0]);
        assert!(!decode(&target).alpha, "{target}");
    }
}

#[test]
fn a_copy_that_is_not_smaller_by_the_wanted_share_is_not_written() {
    let dir = Dir::new();
    // A flat picture of a few pixels is smaller as a PNG than the least an AVIF takes, and a
    // roughly packed JPEG of noise is smaller than a copy that keeps nearly everything left of it.
    let (tiny, packed) = (dir.path("tiny.png"), dir.path("packed.jpg"));
    let flat = RgbImage::from_pixel(8, 8, Rgb([10, 20, 30]));
    fs::write(&tiny, png_bytes(DynamicImage::ImageRgb8(flat))).expect("write");
    let mut state = 1u32;
    let noise = RgbImage::from_fn(96, 64, |_, _| {
        let mut next = || {
            state = state.wrapping_mul(1_664_525).wrapping_add(1_013_904_223);
            state.to_be_bytes()[0]
        };
        Rgb([next(), next(), next()])
    });
    fs::write(&packed, jpeg_bytes_at(&noise, 20)).expect("write");
    let kept = dir.path("kept.webp");
    fs::write(&kept, b"an earlier copy").expect("write");
    let fine = |target: &str| with(job(&packed, target, "webp"), "quality", json!(100));
    let got = results(&[
        job(&tiny, &dir.path("tiny.avif"), "avif"),
        fine(&dir.path("packed.webp")),
        fine(&kept),
    ]);
    for (result, (source, size)) in
        got.iter()
            .zip([(&tiny, (8, 8)), (&packed, (96, 64)), (&packed, (96, 64))])
    {
        assert_eq!(result["status"], "not_smaller", "{result}");
        assert!(result.get("reason").is_none(), "{result}");
        let (bytes_in, bytes_out) = (
            result["bytes_in"].as_u64().expect("bytes_in"),
            result["bytes_out"].as_u64().expect("bytes_out"),
        );
        assert_eq!(bytes_in, file_len(source));
        assert!(bytes_out * 100 > bytes_in * 90, "{result}");
        assert_eq!(result["width"], size.0, "{result}");
        assert_eq!(result["height"], size.1, "{result}");
    }
    assert_eq!(dir.names(), ["kept.webp", "packed.jpg", "tiny.png"]);
    assert_eq!(fs::read(&kept).expect("read"), b"an earlier copy");

    // The share is a job field: the same copy passes at one share and not at a larger one.
    let [jpeg, _] = photos(&dir, 160, 120);
    let saving = |percent: i64| {
        let wanted = job(&jpeg, &dir.path("share.webp"), "webp");
        results(&[with(wanted, "min_saving_percent", json!(percent))]).remove(0)
    };
    let free = saving(0);
    assert_eq!(free["status"], "ok", "{free}");
    let (bytes_in, bytes_out) = (
        free["bytes_in"].as_u64().expect("bytes_in"),
        free["bytes_out"].as_u64().expect("bytes_out"),
    );
    let saved = i64::try_from(100 - bytes_out * 100 / bytes_in).expect("percent");
    assert!((11..99).contains(&saved), "saved {saved} %");
    fs::remove_file(dir.path("share.webp")).expect("remove");
    assert_eq!(saving(saved - 1)["status"], "ok");
    fs::remove_file(dir.path("share.webp")).expect("remove");
    let short = saving(saved + 1);
    assert_eq!(short["status"], "not_smaller", "{short}");
    assert!(!Path::new(&dir.path("share.webp")).exists());
    for percent in [-1, 100] {
        let out = saving(percent);
        assert_eq!(out["status"], "refused", "{out}");
        assert_eq!(out["reason"], "min_saving_out_of_range", "{out}");
    }
}

#[test]
fn job_fields_that_cannot_be_honoured_are_refused() {
    let dir = Dir::new();
    let [jpeg, _] = photos(&dir, 32, 24);
    let target = dir.path("out");
    let cases = [
        (job(&jpeg, &target, "jxl"), "unsupported_target_format"),
        (job(&jpeg, &target, "jpeg"), "unsupported_target_format"),
        (job(&jpeg, "out.webp", "webp"), "path_not_absolute"),
        (job("photo.jpg", &target, "webp"), "path_not_absolute"),
        (
            with(job(&jpeg, &target, "webp"), "rotate", json!(90)),
            "unknown_field:rotate",
        ),
        (
            with(job(&jpeg, &target, "webp"), "width", json!(90)),
            "unknown_field:width",
        ),
    ];
    for (wanted, reason) in cases {
        let got = results(&[wanted]);
        assert_eq!(got[0]["status"], "refused", "{}", got[0]);
        assert_eq!(got[0]["reason"], reason, "{}", got[0]);
    }
    for format in ["avif", "webp"] {
        for (key, value, reason) in [
            ("quality", 0, "quality_out_of_range"),
            ("quality", 101, "quality_out_of_range"),
            ("alpha_quality", 90, "unknown_field:alpha_quality"),
            ("speed", 6, "unknown_field:speed"),
        ] {
            let got = results(&[with(job(&jpeg, &target, format), key, json!(value))]);
            assert_eq!(got[0]["status"], "refused", "{format} {key}: {}", got[0]);
            assert_eq!(got[0]["reason"], reason, "{format} {key}: {}", got[0]);
        }
    }
    assert_eq!(dir.names(), ["photo.jpg", "photo.png"]);
}

#[test]
fn a_source_that_is_already_webp_or_avif_is_refused() {
    let dir = Dir::new();
    let [jpeg, _] = photos(&dir, 64, 48);
    let (webp, avif) = (dir.path("made.webp"), dir.path("made.avif"));
    let made = results(&[
        with(job(&jpeg, &webp, "webp"), "min_saving_percent", json!(0)),
        with(job(&jpeg, &avif, "avif"), "min_saving_percent", json!(0)),
    ]);
    assert_eq!(made[0]["status"], "ok", "{}", made[0]);
    assert_eq!(made[1]["status"], "ok", "{}", made[1]);
    // The name plays no part: the content decides.
    assert_stopped(
        "copy.jpg",
        &fs::read(&webp).expect("read"),
        "refused",
        "already_modern_format",
    );
    assert_stopped(
        "copy.png",
        &fs::read(&avif).expect("read"),
        "refused",
        "already_modern_format",
    );
    assert_stopped(
        "sequence.avif",
        b"\0\0\0\x1cftypavis\0\0\0\0avismsf1",
        "refused",
        "already_modern_format",
    );
}

#[test]
fn sources_that_are_not_decoded_here_are_not_converted() {
    let png = png_bytes(DynamicImage::ImageRgb8(photo(32, 24)));
    let animated = png_with(&png, &[png_chunk(b"acTL", &[0, 0, 0, 2, 0, 0, 0, 0])]);
    assert_stopped("animated.png", &animated, "refused", "animated");
    assert_stopped(
        "picture.gif",
        b"GIF89a\x01\0\x01\0",
        "refused",
        "unsupported_format",
    );
    assert_stopped("empty.jpg", b"", "refused", "unsupported_format");

    let mut cmyk = vec![0xFF, 0xD8, 0xFF, 0xC0, 0, 20, 8, 0, 4, 0, 4, 4];
    (1..=4).for_each(|c| cmyk.extend_from_slice(&[c, 0x11, 0]));
    cmyk.extend_from_slice(&[0xFF, 0xD9]);
    assert_stopped("cmyk.jpg", &cmyk, "refused", "cmyk_jpeg");

    // A palette PNG without its palette and with picture data that is none.
    let mut damaged = b"\x89PNG\r\n\x1a\n".to_vec();
    damaged.extend(png_chunk(b"IHDR", &[0, 0, 0, 4, 0, 0, 0, 4, 8, 3, 0, 0, 0]));
    damaged.extend(png_chunk(b"IDAT", &[0; 8]));
    assert_stopped("damaged.png", &damaged, "failed", "decode");

    // A bit depth the format does not know for this kind of picture.
    let mut odd = b"\x89PNG\r\n\x1a\n".to_vec();
    odd.extend(png_chunk(b"IHDR", &[0, 0, 0, 4, 0, 0, 0, 4, 4, 2, 0, 0, 0]));
    odd.extend(png_chunk(b"IDAT", &[0; 8]));
    assert_stopped("odd.png", &odd, "failed", "png header unreadable");

    // A JPEG the decoder is not known to read faithfully: twelve bits a sample.
    let mut deep = jpeg_bytes(&photo(32, 24));
    let frame = (2..deep.len())
        .find(|at| deep[*at..].starts_with(&[0xFF, 0xC0]))
        .expect("a frame header");
    deep[frame + 4] = 12;
    assert_stopped("deep.jpg", &deep, "refused", "jpeg_not_exact");
}

/// A pipe at a path, for a source that is no file.
fn pipe(path: &str) {
    let made = Command::new("mkfifo").arg(path).status().expect("mkfifo");
    assert!(made.success());
}

#[test]
fn a_source_that_is_no_regular_file_fails_without_waiting() {
    let dir = Dir::new();
    let [jpeg, _] = photos(&dir, 48, 32);
    let fifo = dir.path("pipe.jpg");
    pipe(&fifo);
    fs::create_dir(dir.path("folder.jpg")).expect("folder");
    // Nothing ever writes to the pipe: a read that waited for it would never return.
    let got = results(&[
        job(&fifo, &dir.path("1.webp"), "webp"),
        job(&dir.path("folder.jpg"), &dir.path("2.webp"), "webp"),
        job("/dev/zero", &dir.path("3.webp"), "webp"),
        job(&jpeg, &dir.path("4.webp"), "webp"),
    ]);
    for result in &got[..3] {
        assert_eq!(result["status"], "failed", "{result}");
        assert_eq!(result["reason"], "read: not a regular file", "{result}");
    }
    assert_eq!(got[3]["status"], "ok", "{}", got[3]);
    assert_eq!(
        dir.names(),
        ["4.webp", "folder.jpg", "photo.jpg", "photo.png", "pipe.jpg"]
    );
}

#[test]
fn a_target_that_is_the_original_is_not_written() {
    let dir = Dir::new();
    let [jpeg, png] = photos(&dir, 96, 64);
    let (jpeg_before, png_before) = (
        fs::read(&jpeg).expect("read"),
        fs::read(&png).expect("read"),
    );
    fs::create_dir(dir.path("sub")).expect("folder");
    std::os::unix::fs::symlink(&dir.0, dir.path("same-folder")).expect("link");
    std::os::unix::fs::symlink(&jpeg, dir.path("link.jpg")).expect("link");
    fs::hard_link(&png, dir.path("second-name.png")).expect("hard link");
    let targets = [
        (jpeg.clone(), jpeg.clone()),
        (jpeg.clone(), dir.path("sub/../photo.jpg")),
        (jpeg.clone(), dir.path("same-folder/photo.jpg")),
        (jpeg.clone(), dir.path("./photo.jpg")),
        // The source is a link: neither the link nor the file it leads to is replaced.
        (dir.path("link.jpg"), dir.path("link.jpg")),
        (dir.path("link.jpg"), jpeg.clone()),
        // The same file under a second name.
        (png.clone(), dir.path("second-name.png")),
    ];
    let before = dir.names();
    for (source, target) in &targets {
        for format in ["avif", "webp"] {
            // A copy of any size would be kept, were it written.
            let asked = with(job(source, target, format), "min_saving_percent", json!(0));
            let got = results(&[asked]);
            assert_eq!(got[0]["status"], "failed", "{target}: {}", got[0]);
            assert_eq!(got[0]["reason"], "target_is_source", "{target}: {}", got[0]);
        }
    }
    assert_eq!(dir.names(), before);
    assert_eq!(fs::read(&jpeg).expect("read"), jpeg_before);
    assert_eq!(fs::read(&png).expect("read"), png_before);
    let link = fs::symlink_metadata(dir.path("link.jpg")).expect("metadata");
    assert!(link.file_type().is_symlink());

    // A link at the target that leads to the original is replaced, not followed: the original stays.
    let linked = dir.path("linked.webp");
    std::os::unix::fs::symlink(&jpeg, &linked).expect("link");
    let got = results(&[job(&jpeg, &linked, "webp")]);
    assert_eq!(got[0]["status"], "ok", "{}", got[0]);
    assert_eq!(fs::read(&jpeg).expect("read"), jpeg_before);
    assert_eq!(decode(&linked).width, 96);
}

/// A PNG written by hand, of any kind the format knows: `rows` are the packed scanlines without their
/// filter bytes, `chunks` go between the header and the picture data.
fn raw_png(
    size: (u32, u32),
    depth: u8,
    colour: u8,
    chunks: &[Vec<u8>],
    rows: &[Vec<u8>],
) -> Vec<u8> {
    let mut header = size.0.to_be_bytes().to_vec();
    header.extend_from_slice(&size.1.to_be_bytes());
    header.extend_from_slice(&[depth, colour, 0, 0, 0]);
    let mut lines = Vec::new();
    for row in rows {
        lines.push(0);
        lines.extend_from_slice(row);
    }
    let mut packer = flate2::write::ZlibEncoder::new(Vec::new(), flate2::Compression::default());
    packer.write_all(&lines).expect("pack");
    let mut out = b"\x89PNG\r\n\x1a\n".to_vec();
    out.extend(png_chunk(b"IHDR", &header));
    chunks.iter().for_each(|chunk| out.extend_from_slice(chunk));
    // A long comment, so that a copy of these flat pictures is smaller than the file.
    let mut comment = b"Comment\0".to_vec();
    comment.resize(4000, b'.');
    out.extend(png_chunk(b"tEXt", &comment));
    out.extend(png_chunk(b"IDAT", &packer.finish().expect("pack")));
    out.extend(png_chunk(b"IEND", &[]));
    out
}

const BANDS_SIZE: (u32, u32) = (64, 48);

/// The band, 0 to 3 from the left, a column of a banded test picture lies in.
fn band(x: u32) -> usize {
    (x * 4 / BANDS_SIZE.0) as usize
}

/// The rows of a banded picture: `pixel` gives the bytes of one pixel of a band.
fn band_rows(pixel: impl Fn(usize) -> Vec<u8>) -> Vec<Vec<u8>> {
    (0..BANDS_SIZE.1)
        .map(|_| (0..BANDS_SIZE.0).flat_map(|x| pixel(band(x))).collect())
        .collect()
}

/// Converts a banded PNG to both formats and compares the decoded copies with the expanded original:
/// `wanted` is the RGBA of each band. A WebP has every alpha value exactly; colours are compared in
/// the middle of each band that is not fully transparent.
fn assert_bands(name: &str, png: &[u8], wanted: [[u8; 4]; 4]) {
    let dir = Dir::new();
    let source = dir.path(name);
    fs::write(&source, png).expect("write source");
    let transparent = wanted.iter().any(|band| band[3] < 255);
    for format in ["avif", "webp"] {
        let target = dir.path(&format!("out.{format}"));
        let job = with(
            job(&source, &target, format),
            "min_saving_percent",
            json!(0),
        );
        let got = results(&[job]);
        assert_eq!(got[0]["status"], "ok", "{name} {format}: {}", got[0]);
        let copy = decode(&target);
        assert_eq!((copy.width, copy.height), BANDS_SIZE, "{name} {format}");
        assert_eq!(copy.alpha, transparent, "{name} {format} alpha channel");
        for (n, want) in wanted.iter().enumerate() {
            let x = u32::try_from(n).expect("band") * 16 + 8;
            let middle = copy.at(x, BANDS_SIZE.1 / 2);
            assert!(
                middle[3].abs_diff(want[3]) <= 16,
                "{name} {format} band {n} alpha: {middle:?}"
            );
            if want[3] > 0 {
                assert!(
                    near(&middle[..3], &want[..3], 16),
                    "{name} {format} band {n}: {middle:?} for {want:?}"
                );
            }
        }
        if format == "webp" {
            for y in 0..BANDS_SIZE.1 {
                for x in 0..BANDS_SIZE.0 {
                    assert_eq!(
                        copy.at(x, y)[3],
                        wanted[band(x)][3],
                        "{name} alpha at {x},{y}"
                    );
                }
            }
        }
    }
}

const BAND_COLOURS: [[u8; 3]; 4] = [[200, 40, 40], [40, 160, 60], [40, 60, 200], [230, 230, 230]];

fn opaque_bands() -> [[u8; 4]; 4] {
    BAND_COLOURS.map(|c| [c[0], c[1], c[2], 255])
}

#[test]
fn a_palette_png_is_expanded_to_its_colours() {
    let palette = png_chunk(b"PLTE", &BAND_COLOURS.concat());
    let eight = band_rows(|band| vec![u8::try_from(band).expect("index")]);
    assert_bands(
        "palette8.png",
        &raw_png(BANDS_SIZE, 8, 3, std::slice::from_ref(&palette), &eight),
        opaque_bands(),
    );
    // Two bits an entry: four pixels in a byte.
    let two: Vec<Vec<u8>> = (0..BANDS_SIZE.1)
        .map(|_| {
            (0..BANDS_SIZE.0 / 4)
                .map(|byte| {
                    let index = u8::try_from(band(byte * 4)).expect("index");
                    index << 6 | index << 4 | index << 2 | index
                })
                .collect()
        })
        .collect();
    assert_bands(
        "palette2.png",
        &raw_png(BANDS_SIZE, 2, 3, &[palette], &two),
        opaque_bands(),
    );
}

#[test]
fn a_palette_png_with_transparent_entries_keeps_their_transparency() {
    let palette = png_chunk(b"PLTE", &BAND_COLOURS.concat());
    // The first entry is fully transparent, the second half; the others have no entry and are opaque.
    let transparency = png_chunk(b"tRNS", &[0, 128]);
    let rows = band_rows(|band| vec![u8::try_from(band).expect("index")]);
    let mut wanted = opaque_bands();
    wanted[0][3] = 0;
    wanted[1][3] = 128;
    assert_bands(
        "palette-alpha.png",
        &raw_png(BANDS_SIZE, 8, 3, &[palette, transparency], &rows),
        wanted,
    );
}

#[test]
fn a_sixteen_bit_png_is_reduced_to_eight_bits() {
    let wide = |value: u8| (u16::from(value) * 257).to_be_bytes();
    let colour = band_rows(|band| BAND_COLOURS[band].iter().flat_map(|c| wide(*c)).collect());
    assert_bands(
        "deep.png",
        &raw_png(BANDS_SIZE, 16, 2, &[], &colour),
        opaque_bands(),
    );
    let alphas = [0, 128, 255, 255];
    let with_alpha = band_rows(|band| {
        let mut pixel: Vec<u8> = BAND_COLOURS[band].iter().flat_map(|c| wide(*c)).collect();
        pixel.extend_from_slice(&wide(alphas[band]));
        pixel
    });
    let mut wanted = opaque_bands();
    (0..4).for_each(|band| wanted[band][3] = alphas[band]);
    assert_bands(
        "deep-alpha.png",
        &raw_png(BANDS_SIZE, 16, 6, &[], &with_alpha),
        wanted,
    );
}

#[test]
fn a_colour_named_as_transparent_becomes_an_alpha_channel() {
    // In colour: the first band's colour is the transparent one.
    let key = png_chunk(b"tRNS", &[0, 200, 0, 40, 0, 40]);
    let colour = band_rows(|band| BAND_COLOURS[band].to_vec());
    let mut wanted = opaque_bands();
    wanted[0][3] = 0;
    assert_bands(
        "keyed.png",
        &raw_png(BANDS_SIZE, 8, 2, &[key], &colour),
        wanted,
    );
    // In greyscale: the level 230 of the last band.
    let greys = [20, 90, 160, 230];
    let key = png_chunk(b"tRNS", &[0, 230]);
    let grey = band_rows(|band| vec![greys[band]]);
    let mut wanted = greys.map(|g| [g, g, g, 255]);
    wanted[3][3] = 0;
    assert_bands(
        "keyed-grey.png",
        &raw_png(BANDS_SIZE, 8, 0, &[key], &grey),
        wanted,
    );
}

#[test]
fn a_greyscale_png_of_few_bits_is_widened() {
    // Four bits a pixel: two pixels in a byte; the levels 1, 6, 10 and 15 of 15.
    let levels = [1u8, 6, 10, 15];
    let rows: Vec<Vec<u8>> = (0..BANDS_SIZE.1)
        .map(|_| {
            (0..BANDS_SIZE.0 / 2)
                .map(|byte| {
                    let level = levels[band(byte * 2)];
                    level << 4 | level
                })
                .collect()
        })
        .collect();
    let wanted = levels.map(|l| [l * 17, l * 17, l * 17, 255]);
    assert_bands("grey4.png", &raw_png(BANDS_SIZE, 4, 0, &[], &rows), wanted);
}

#[test]
fn a_colour_profile_other_than_srgb_is_refused_and_srgb_is_converted() {
    let jpeg = jpeg_bytes(&photo(48, 32));
    let png = png_bytes(DynamicImage::ImageRgb8(photo(48, 32)));
    let wide = profile(WIDE_COLORANTS, &srgb_curve());
    let soft = profile(SRGB_COLORANTS, &gamma_curve(1.8));
    let linear = profile(SRGB_COLORANTS, b"curv\0\0\0\0\0\0\0\0");
    for (name, other) in [("wide", &wide), ("soft", &soft), ("linear", &linear)] {
        assert_stopped(
            &format!("{name}.jpg"),
            &jpeg_with_profile(&jpeg, other),
            "refused",
            "colour_profile",
        );
        assert_stopped(
            &format!("{name}.png"),
            &png_with_profile(&png, other),
            "refused",
            "colour_profile",
        );
    }
    assert_stopped(
        "damaged-profile.jpg",
        &jpeg_with_profile(&jpeg, b"not a profile"),
        "refused",
        "colour_profile",
    );
    assert_stopped(
        "unpackable-profile.png",
        &png_with(&png, &[png_chunk(b"iCCP", b"profile\0\0not packed")]),
        "refused",
        "colour_profile",
    );

    for (name, same) in [
        ("curve", profile(SRGB_COLORANTS, &srgb_curve())),
        ("table", profile(SRGB_COLORANTS, &srgb_table())),
    ] {
        assert_converted(&format!("{name}.jpg"), &jpeg_with_profile(&jpeg, &same));
        assert_converted(&format!("{name}.png"), &png_with_profile(&png, &same));
    }
    // A profile split over two segments is put together in their order.
    let whole = profile(SRGB_COLORANTS, &srgb_table());
    let (first, second) = whole.split_at(700);
    let mut body = b"ICC_PROFILE\0\x02\x02".to_vec();
    body.extend_from_slice(second);
    let split = jpeg_with(&jpeg, 0xE2, &body);
    let mut body = b"ICC_PROFILE\0\x01\x02".to_vec();
    body.extend_from_slice(first);
    assert_converted("split.jpg", &jpeg_with(&split, 0xE2, &body));
}

#[test]
fn a_png_that_states_its_colours_without_a_profile_is_judged_by_what_it_states() {
    let png = png_bytes(DynamicImage::ImageRgb8(photo(48, 32)));
    let gamma = |value: u32| png_chunk(b"gAMA", &value.to_be_bytes());
    let primaries = |values: [u32; 8]| {
        let body: Vec<u8> = values.iter().flat_map(|v| v.to_be_bytes()).collect();
        png_chunk(b"cHRM", &body)
    };
    let srgb_primaries = [
        31_270, 32_900, 64_000, 33_000, 30_000, 60_000, 15_000, 6_000,
    ];
    let wide_primaries = [
        31_270, 32_900, 68_000, 32_000, 26_500, 69_000, 15_000, 6_000,
    ];

    assert_converted("stated.png", &png_with(&png, &[png_chunk(b"sRGB", &[0])]));
    assert_converted(
        "usual.png",
        &png_with(&png, &[gamma(45_455), primaries(srgb_primaries)]),
    );
    // The statement that the picture is sRGB wins over the values next to it.
    assert_converted(
        "both.png",
        &png_with(&png, &[png_chunk(b"sRGB", &[0]), gamma(100_000)]),
    );
    assert_stopped(
        "linear.png",
        &png_with(&png, &[gamma(100_000)]),
        "refused",
        "colour_profile",
    );
    assert_stopped(
        "wide.png",
        &png_with(&png, &[gamma(45_455), primaries(wide_primaries)]),
        "refused",
        "colour_profile",
    );
}

#[test]
fn a_picture_that_viewers_turn_is_refused() {
    let jpeg = jpeg_bytes(&photo(48, 32));
    let png = png_bytes(DynamicImage::ImageRgb8(photo(48, 32)));
    let segment = |orientation: u8| {
        let mut body = b"Exif\0\0".to_vec();
        body.extend_from_slice(&exif(orientation));
        jpeg_with(&jpeg, 0xE1, &body)
    };
    for orientation in 2..=8 {
        assert_stopped(
            "turned.jpg",
            &segment(orientation),
            "refused",
            "orientation",
        );
    }
    assert_stopped(
        "turned.png",
        &png_with(&png, &[png_chunk(b"eXIf", &exif(6))]),
        "refused",
        "orientation",
    );
    assert_converted("upright.jpg", &segment(1));
    assert_converted(
        "upright.png",
        &png_with(&png, &[png_chunk(b"eXIf", &exif(1))]),
    );

    // A PNG may carry its Exif block behind the picture data.
    for orientation in [3, 6, 8] {
        assert_stopped(
            "turned-late.png",
            &png_ending_with(&png, &[png_chunk(b"eXIf", &exif(orientation))]),
            "refused",
            "orientation",
        );
    }
    assert_converted(
        "upright-late.png",
        &png_ending_with(&png, &[png_chunk(b"eXIf", &exif(1))]),
    );

    // An orientation entry that is not one short value is none to a browser: four bytes, or two
    // shorts stored elsewhere, whose first bytes would read as "turned".
    let odd = |kind: u8, count: u8| {
        let mut tiff = b"MM\0*\0\0\0\x08\0\x01\x01\x12\0".to_vec();
        tiff.extend_from_slice(&[kind, 0, 0, 0, count, 0, 6, 0, 0, 0, 0, 0, 0]);
        tiff
    };
    for (kind, count) in [(1, 4), (3, 2), (4, 1)] {
        let mut body = b"Exif\0\0".to_vec();
        body.extend_from_slice(&odd(kind, count));
        assert_converted("odd-entry.jpg", &jpeg_with(&jpeg, 0xE1, &body));
        assert_converted(
            "odd-entry.png",
            &png_ending_with(&png, &[png_chunk(b"eXIf", &odd(kind, count))]),
        );
    }
    let mut body = b"Exif\0\0".to_vec();
    body.extend_from_slice(&odd(3, 1));
    assert_stopped(
        "short-entry.jpg",
        &jpeg_with(&jpeg, 0xE1, &body),
        "refused",
        "orientation",
    );
}

#[test]
fn a_png_that_names_another_colour_space_by_code_points_is_refused() {
    let png = png_bytes(DynamicImage::ImageRgb8(photo(48, 32)));
    let coded = |points: [u8; 4]| png_chunk(b"cICP", &points);
    // Display P3, BT.2020 with the PQ curve, BT.709 with its own curve, sRGB in narrow range.
    for points in [[12, 13, 0, 1], [9, 16, 0, 1], [1, 1, 0, 1], [1, 13, 0, 0]] {
        assert_stopped(
            "coded.png",
            &png_with(&png, &[coded(points)]),
            "refused",
            "colour_profile",
        );
        // What else the file says about its colours does not change that.
        assert_stopped(
            "coded-and-marked.png",
            &png_with(&png, &[coded(points), png_chunk(b"sRGB", &[0])]),
            "refused",
            "colour_profile",
        );
    }
    assert_stopped(
        "coded-short.png",
        &png_with(&png, &[png_chunk(b"cICP", &[1, 13])]),
        "refused",
        "colour_profile",
    );
    assert_converted("coded-srgb.png", &png_with(&png, &[coded([1, 13, 0, 1])]));
    // The code points of sRGB do not excuse a profile that is not sRGB.
    let wide = png_with_profile(&png, &profile(WIDE_COLORANTS, &srgb_curve()));
    assert_stopped(
        "coded-srgb-wide-profile.png",
        &png_with(&wide, &[coded([1, 13, 0, 1])]),
        "refused",
        "colour_profile",
    );
}

#[test]
fn a_missing_or_damaged_source_fails_and_leaves_nothing() {
    let dir = Dir::new();
    let missing = results(&[job(&dir.path("missing.jpg"), &dir.path("out.webp"), "webp")]);
    assert_eq!(missing[0]["status"], "failed", "{}", missing[0]);
    let reason = missing[0]["reason"].as_str().unwrap_or_default();
    assert!(reason.starts_with("read:"), "{}", missing[0]);
    assert!(dir.names().is_empty());

    let png = png_bytes(DynamicImage::ImageRgb8(photo(64, 48)));
    assert_stopped("cut-off.png", &png[..png.len() / 2], "failed", "decode:");
}

/// Where the picture data of a JPEG begins: behind the header of its first scan.
fn jpeg_scan_start(jpeg: &[u8]) -> usize {
    let mut at = 2;
    loop {
        let len = usize::from(u16::from_be_bytes([jpeg[at + 2], jpeg[at + 3]]));
        at += 2 + len;
        if jpeg[at - 2 - len + 1] == 0xDA {
            return at;
        }
    }
}

#[test]
fn a_jpeg_with_damaged_or_missing_picture_data_fails() {
    let jpeg = jpeg_bytes(&photo(640, 480));
    let data = jpeg_scan_start(&jpeg);
    assert!(jpeg.ends_with(&[0xFF, 0xD9]) && jpeg.len() > data + 4000);
    let damaged = "decode: jpeg damaged";

    // Cut off, with and without an end marker put behind what is left.
    for keep in [jpeg.len() / 2, jpeg.len() / 3, data + 100, jpeg.len() - 200] {
        let mut ended = jpeg[..keep].to_vec();
        assert_stopped("cut-off.jpg", &ended, "failed", damaged);
        ended.extend_from_slice(&[0xFF, 0xD9]);
        assert_stopped("cut-off-ended.jpg", &ended, "failed", damaged);
    }
    // Only the end marker is missing.
    assert_stopped("no-end.jpg", &jpeg[..jpeg.len() - 2], "failed", damaged);

    // Two hundred bytes in the middle of the picture data written over, the length unchanged.
    let middle = data + (jpeg.len() - data) / 2;
    let noise: Vec<u8> = (0..200u32)
        .map(|i| (i.wrapping_mul(2_654_435_761) >> 24) as u8)
        .collect();
    let fills: [&dyn Fn(usize) -> u8; 4] =
        [&|_| 0, &|_| 0xAA, &|i| noise[i], &|i| !jpeg[middle + i]];
    for (number, fill) in fills.iter().enumerate() {
        let mut overwritten = jpeg.clone();
        (0..200).for_each(|i| overwritten[middle + i] = fill(i));
        assert_stopped(
            &format!("overwritten-{number}.jpg"),
            &overwritten,
            "failed",
            damaged,
        );
    }

    // A file that is a JPEG by its headers only, and one cut off inside them.
    let mut headers = jpeg[..data].to_vec();
    headers.extend_from_slice(&[0xFF, 0xD9]);
    assert_stopped("headers.jpg", &headers, "failed", "decode:");
    let cut = &jpeg[..data - 20];
    assert_stopped("cut-headers.jpg", cut, "failed", "jpeg header unreadable");

    // The same in a progressive JPEG, which the test's own encoder does not write.
    let progressive = progressive_jpeg();
    let data = jpeg_scan_start(&progressive);
    assert_converted("progressive.jpg", &progressive);
    assert_stopped(
        "progressive-cut.jpg",
        &progressive[..data + (progressive.len() - data) / 2],
        "failed",
        damaged,
    );
    let mut ended = progressive[..data + (progressive.len() - data) / 2].to_vec();
    ended.extend_from_slice(&[0xFF, 0xD9]);
    assert_stopped("progressive-ended.jpg", &ended, "failed", damaged);
}

#[test]
fn bytes_after_the_end_of_a_jpeg_are_not_damage() {
    let picture = photo(96, 64);
    let jpeg = jpeg_bytes(&picture);
    let dir = Dir::new();
    let plain = dir.path("plain.jpg");
    fs::write(&plain, &jpeg).expect("write");
    for (name, trailing) in [
        ("zeros.jpg", vec![0u8; 700]),
        ("text.jpg", b"\n<!-- exported -->\n".to_vec()),
        ("second-end.jpg", vec![0xFF, 0xD9, 0xFF, 0xD9]),
        ("one-byte.jpg", vec![0xFF]),
    ] {
        let mut bytes = jpeg.clone();
        bytes.extend_from_slice(&trailing);
        let source = dir.path(name);
        fs::write(&source, bytes).expect("write");
        for format in ["avif", "webp"] {
            let (with_trailing, without) = (dir.path("a"), dir.path("b"));
            let got = results(&[
                with(
                    job(&source, &with_trailing, format),
                    "min_saving_percent",
                    json!(0),
                ),
                with(
                    job(&plain, &without, format),
                    "min_saving_percent",
                    json!(0),
                ),
            ]);
            assert_eq!(got[0]["status"], "ok", "{name}: {}", got[0]);
            // The picture is the one of the file without the bytes behind it.
            assert_eq!(
                fs::read(&with_trailing).expect("read"),
                fs::read(&without).expect("read"),
                "{name}"
            );
        }
    }
}

#[test]
fn one_bad_job_does_not_stop_the_others_and_results_keep_input_order() {
    let dir = Dir::new();
    let [jpeg, png] = photos(&dir, 96, 64);
    let gif = dir.path("picture.gif");
    fs::write(&gif, b"GIF89a\x01\0\x01\0").expect("write");
    let jobs = [
        job(&dir.path("missing.jpg"), &dir.path("1.webp"), "webp"),
        job(&jpeg, &dir.path("2.avif"), "avif"),
        job(&gif, &dir.path("3.webp"), "webp"),
        job(&png, &dir.path("no-such-folder/4.webp"), "webp"),
        job(&png, &dir.path("5.webp"), "webp"),
        with(
            job(&jpeg, &dir.path("6.webp"), "webp"),
            "quality",
            json!(500),
        ),
        with(
            job(&jpeg, &dir.path("7.avif"), "avif"),
            "min_saving_percent",
            json!(99),
        ),
        job(&jpeg, &dir.path("8.webp"), "webp"),
    ];
    for threads in ["1", "2", "3"] {
        let got = results_with(&["--threads", threads], &jobs);
        let statuses: Vec<&str> = got.iter().filter_map(|r| r["status"].as_str()).collect();
        assert_eq!(
            statuses,
            [
                "failed",
                "ok",
                "refused",
                "failed",
                "ok",
                "refused",
                "not_smaller",
                "ok"
            ],
            "{got:?}"
        );
        for (result, wanted) in got.iter().zip(&jobs) {
            assert_eq!(result["target"], wanted["target"]);
        }
        let reason = got[3]["reason"].as_str().unwrap_or_default();
        assert!(reason.starts_with("write:"), "{}", got[3]);
        assert_eq!(
            dir.names(),
            [
                "2.avif",
                "5.webp",
                "8.webp",
                "photo.jpg",
                "photo.png",
                "picture.gif"
            ]
        );
    }
}

#[test]
fn copies_are_0664_less_the_umask_and_replace_what_is_at_the_target() {
    let dir = Dir::new();
    let [jpeg, _] = photos(&dir, 96, 64);
    for (umask, mode) in [("0002", 0o664), ("0027", 0o640), ("0000", 0o664)] {
        for format in ["avif", "webp"] {
            let target = dir.path(&format!("mode.{format}"));
            fs::write(&target, b"an earlier copy").expect("write");
            let list = json!({"jobs": [job(&jpeg, &target, format)]}).to_string();
            let (code, stdout) = run_with(&["convert"], &format!("umask {umask}"), &list);
            assert_eq!(code, 0, "{stdout}");
            assert!(stdout.contains(r#""status":"ok""#), "{stdout}");
            let got = fs::metadata(&target)
                .expect("metadata")
                .permissions()
                .mode()
                & 0o7777;
            assert_eq!(got, mode, "umask {umask}");
            assert_eq!(decode(&target).width, 96);
        }
    }
    assert_eq!(
        dir.names(),
        ["mode.avif", "mode.webp", "photo.jpg", "photo.png"]
    );
}

#[test]
fn a_link_at_the_target_is_replaced_and_what_it_pointed_to_is_left_alone() {
    let dir = Dir::new();
    let [jpeg, _] = photos(&dir, 96, 64);
    let (elsewhere, target) = (dir.path("elsewhere.txt"), dir.path("linked.webp"));
    fs::write(&elsewhere, b"not a picture").expect("write");
    std::os::unix::fs::symlink(&elsewhere, &target).expect("link");
    let got = results(&[job(&jpeg, &target, "webp")]);
    assert_eq!(got[0]["status"], "ok", "{}", got[0]);
    assert_eq!(fs::read(&elsewhere).expect("read"), b"not a picture");
    let kind = fs::symlink_metadata(&target).expect("metadata").file_type();
    assert!(kind.is_file(), "the target is a file of its own now");
    assert_eq!(decode(&target).width, 96);

    // A link that points nowhere, and one that points at a folder, are replaced the same way.
    let dangling = dir.path("dangling.avif");
    std::os::unix::fs::symlink(dir.path("nowhere"), &dangling).expect("link");
    let got = results(&[job(&jpeg, &dangling, "avif")]);
    assert_eq!(got[0]["status"], "ok", "{}", got[0]);
    assert!(!Path::new(&dir.path("nowhere")).exists());
    assert_eq!(
        dir.names(),
        [
            "dangling.avif",
            "elsewhere.txt",
            "linked.webp",
            "photo.jpg",
            "photo.png"
        ]
    );
}

#[test]
fn the_same_job_gives_the_same_bytes_every_time_and_on_any_number_of_threads() {
    let dir = Dir::new();
    let [jpeg, _] = photos(&dir, 160, 120);
    let cut = dir.path("cut.png");
    fs::write(&cut, png_bytes(DynamicImage::ImageRgba8(cut_out(120, 60)))).expect("write");
    let run = |threads: &str, round: &str| -> Vec<Vec<u8>> {
        let mut jobs = Vec::new();
        for (source, from) in [(&jpeg, "jpg"), (&cut, "png")] {
            for format in ["avif", "webp"] {
                let target = dir.path(&format!("{round}.{from}.{format}"));
                jobs.push(job(source, &target, format));
            }
        }
        let got = results_with(&["--threads", threads], &jobs);
        got.iter()
            .map(|result| {
                assert_eq!(result["status"], "ok", "{result}");
                fs::read(result["target"].as_str().expect("target")).expect("read")
            })
            .collect()
    };
    let first = run("2", "first");
    assert_eq!(first, run("2", "second"));
    assert_eq!(first, run("1", "third"));
}

/// Rewrites the width and height in a PNG's header, with the header's checksum set right again.
fn claim_png_size(bytes: &mut [u8], width: u32, height: u32) {
    bytes[16..20].copy_from_slice(&width.to_be_bytes());
    bytes[20..24].copy_from_slice(&height.to_be_bytes());
    let crc = crc32fast::hash(&bytes[12..29]);
    bytes[29..33].copy_from_slice(&crc.to_be_bytes());
}

/// Rewrites the width and height in a JPEG's frame header; the picture data stays as it was.
fn claim_jpeg_size(bytes: &mut [u8], width: u16, height: u16) {
    let mut at = 2;
    loop {
        let (marker, len) = (
            bytes[at + 1],
            usize::from(u16::from_be_bytes([bytes[at + 2], bytes[at + 3]])),
        );
        if (0xC0..=0xC2).contains(&marker) {
            bytes[at + 5..at + 7].copy_from_slice(&height.to_be_bytes());
            bytes[at + 7..at + 9].copy_from_slice(&width.to_be_bytes());
            return;
        }
        at += 2 + len;
    }
}

#[test]
fn a_source_whose_header_claims_more_pixels_than_the_cap_is_refused_before_decoding() {
    let dir = Dir::new();
    let mut png = png_bytes(DynamicImage::ImageRgb8(photo(16, 16)));
    claim_png_size(&mut png, 60_000, 60_000);
    let mut jpeg = jpeg_bytes(&photo(16, 16));
    claim_jpeg_size(&mut jpeg, 65_535, 65_535);
    for (name, bytes) in [("claimed.png", png), ("claimed.jpg", jpeg)] {
        let source = dir.path(name);
        fs::write(&source, bytes).expect("write");
        for format in ["avif", "webp"] {
            let target = dir.path("out");
            let list = json!({"jobs": [job(&source, &target, format)]}).to_string();
            let started = std::time::Instant::now();
            // An address space far too small to hold what the header claims.
            let (code, stdout) =
                run_with(&["convert", "--threads", "2"], "ulimit -v 524288", &list);
            assert_eq!(code, 0, "{stdout}");
            let report: Value = serde_json::from_str(&stdout).expect("report is JSON");
            let result = &report["results"][0];
            assert_eq!(result["status"], "refused", "{result}");
            assert_eq!(result["reason"], "source_too_large", "{result}");
            assert!(started.elapsed().as_secs_f64() < 5.0);
            assert!(!Path::new(&target).exists());
        }
    }
}

#[test]
fn the_pixel_cap_is_an_option_and_a_copy_wider_than_webp_allows_is_refused() {
    let dir = Dir::new();
    let [jpeg, png] = photos(&dir, 100, 80);
    for source in [&jpeg, &png] {
        let target = dir.path("out.webp");
        let capped = results_with(
            &["--max-source-pixels", "7999"],
            &[job(source, &target, "webp")],
        );
        assert_eq!(capped[0]["status"], "refused", "{}", capped[0]);
        assert_eq!(capped[0]["reason"], "source_too_large", "{}", capped[0]);
        assert!(!Path::new(&target).exists());
        let at_cap = results_with(
            &["--max-source-pixels", "8000"],
            &[job(source, &target, "webp")],
        );
        assert_eq!(at_cap[0]["status"], "ok", "{}", at_cap[0]);
        fs::remove_file(&target).expect("remove");
    }
    // 16,384 pixels wide is one more than a WebP can be.
    let wide = dir.path("wide.png");
    let strip = RgbImage::from_pixel(16_384, 2, Rgb([90, 120, 150]));
    fs::write(&wide, png_bytes(DynamicImage::ImageRgb8(strip))).expect("write");
    let fits = dir.path("fits.png");
    let strip = RgbImage::from_pixel(16_383, 2, Rgb([90, 120, 150]));
    fs::write(&fits, png_bytes(DynamicImage::ImageRgb8(strip))).expect("write");
    let got = results(&[
        job(&wide, &dir.path("wide.webp"), "webp"),
        job(&fits, &dir.path("fits.webp"), "webp"),
    ]);
    assert_eq!(got[0]["status"], "refused", "{}", got[0]);
    assert_eq!(got[0]["reason"], "output_too_large", "{}", got[0]);
    assert_ne!(got[1]["status"], "refused", "{}", got[1]);
    assert!(!Path::new(&dir.path("wide.webp")).exists());

    // The side is taken from the header, before anything is decoded: these files claim a width
    // their picture data does not have, and are refused for it, not found damaged.
    let mut png = png_bytes(DynamicImage::ImageRgb8(photo(16, 16)));
    claim_png_size(&mut png, 16_384, 16);
    let mut jpeg = jpeg_bytes(&photo(16, 16));
    claim_jpeg_size(&mut jpeg, 16, 16_384);
    for (name, bytes) in [("claimed.png", png), ("claimed.jpg", jpeg)] {
        let source = dir.path(name);
        fs::write(&source, bytes).expect("write");
        let got = results(&[job(&source, &dir.path("claimed.webp"), "webp")]);
        assert_eq!(got[0]["status"], "refused", "{}", got[0]);
        assert_eq!(got[0]["reason"], "output_too_large", "{}", got[0]);
    }
    assert_eq!(
        run_with(
            &["convert", "--max-source-pixels", "0"],
            "umask 0002",
            r#"{"jobs":[]}"#
        )
        .0,
        2,
        "a cap of no pixels is a usage error"
    );
}
