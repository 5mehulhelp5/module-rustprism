//! The program end to end: job list in, files and results out.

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
            "rustprism-test-{}-{}",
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

fn run_with(args: &[&str], umask: &str, stdin: &str) -> (i32, String) {
    let mut command = Command::new("sh");
    command
        .arg("-c")
        .arg(format!("umask {umask}; exec \"$0\" \"$@\""))
        .arg(env!("CARGO_BIN_EXE_rustprism"))
        .args(args);
    let mut child = command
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

/// Runs a job list and returns the results array.
fn results(jobs: &Value) -> Vec<Value> {
    let (code, stdout) = run_with(&["--threads", "2"], "0002", &jobs.to_string());
    assert_eq!(code, 0, "stdout: {stdout}");
    let report: Value = serde_json::from_str(&stdout).expect("report is JSON");
    assert_eq!(report["version"], env!("CARGO_PKG_VERSION"));
    report["results"].as_array().expect("results").clone()
}

fn size(target: &str, width: i64, height: i64) -> Value {
    json!({"target": target, "width": width, "height": height, "keep_aspect_ratio": true, "keep_frame": true,
        "keep_transparency": true, "constrain_only": true, "background": [255, 255, 255], "quality": 80})
}

fn with(mut size: Value, key: &str, value: Value) -> Value {
    size[key] = value;
    size
}

fn one(source: &str, size: Value) -> Value {
    json!({"jobs": [{"source": source, "sizes": [size]}]})
}

fn save_jpeg(path: &str, width: u32, height: u32, colour: [u8; 3]) {
    DynamicImage::ImageRgb8(RgbImage::from_pixel(width, height, Rgb(colour)))
        .save_with_format(path, ImageFormat::Jpeg)
        .expect("save jpeg");
}

fn save_png(path: &str, width: u32, height: u32, colour: [u8; 3]) {
    DynamicImage::ImageRgb8(RgbImage::from_pixel(width, height, Rgb(colour)))
        .save_with_format(path, ImageFormat::Png)
        .expect("save png");
}

fn save_png_alpha(path: &str, width: u32, height: u32, colour: [u8; 4]) {
    DynamicImage::ImageRgba8(RgbaImage::from_pixel(width, height, Rgba(colour)))
        .save_with_format(path, ImageFormat::Png)
        .expect("save png");
}

fn near(got: &[u8], want: &[u8]) -> bool {
    got.iter().zip(want).all(|(g, w)| g.abs_diff(*w) <= 6)
}

/// Frame type and sampling factors of a JPEG's first frame header.
fn jpeg_frame(bytes: &[u8]) -> (u8, Vec<u8>) {
    let mut at = 2;
    loop {
        let (marker, len) = (
            bytes[at + 1],
            usize::from(u16::from_be_bytes([bytes[at + 2], bytes[at + 3]])),
        );
        if (0xC0..=0xC2).contains(&marker) {
            let components = usize::from(bytes[at + 9]);
            return (
                marker,
                (0..components).map(|c| bytes[at + 11 + c * 3]).collect(),
            );
        }
        at += 2 + len;
    }
}

fn png_chunk(name: &[u8; 4], body: &[u8]) -> Vec<u8> {
    let mut out = u32::try_from(body.len())
        .expect("len")
        .to_be_bytes()
        .to_vec();
    out.extend_from_slice(name);
    out.extend_from_slice(body);
    out.extend_from_slice(&[0; 4]);
    out
}

/// The start of a PNG with the given bit depth and colour type, and extra chunks before the data.
fn png_head(depth: u8, colour: u8, extra: &[u8]) -> Vec<u8> {
    let mut out = b"\x89PNG\r\n\x1a\n".to_vec();
    out.extend(png_chunk(
        b"IHDR",
        &[0, 0, 0, 4, 0, 0, 0, 4, depth, colour, 0, 0, 0],
    ));
    out.extend_from_slice(extra);
    out.extend(png_chunk(b"IDAT", &[0; 8]));
    out
}

/// A JPEG shell with one frame header of the given type, precision and component count.
fn jpeg_head(frame_marker: u8, precision: u8, components: u8) -> Vec<u8> {
    let mut out = vec![
        0xFF,
        0xD8,
        0xFF,
        frame_marker,
        0,
        8 + 3 * components,
        precision,
        0,
        4,
        0,
        4,
        components,
    ];
    (0..components).for_each(|c| out.extend_from_slice(&[c + 1, 0x11, 0]));
    out.extend_from_slice(&[0xFF, 0xD9]);
    out
}

fn assert_stopped(
    dir: &Dir,
    source_name: &str,
    bytes: &[u8],
    size_edit: impl Fn(Value) -> Value,
    status: &str,
    reason_start: &str,
) {
    let source = dir.path(source_name);
    fs::write(&source, bytes).expect("write source");
    let target = dir.path("stopped-target");
    let got = results(&one(&source, size_edit(size(&target, 10, 10))));
    assert_eq!(got.len(), 1);
    assert_eq!(got[0]["status"], status, "{}", got[0]);
    let reason = got[0]["reason"].as_str().unwrap_or_default();
    assert!(
        reason.starts_with(reason_start),
        "reason {reason:?} should start with {reason_start:?}"
    );
    assert!(
        !Path::new(&target).exists(),
        "a stopped size must write nothing"
    );
}

#[test]
fn prints_its_version() {
    let (code, stdout) = run_with(&["--version"], "0022", "");
    assert_eq!(
        (code, stdout.trim()),
        (0, concat!("rustprism ", env!("CARGO_PKG_VERSION")))
    );
}

#[test]
fn a_bad_option_or_job_list_exits_with_two() {
    assert_eq!(run_with(&["--threads", "many"], "0022", "{}").0, 2);
    assert_eq!(run_with(&["--threads", "0"], "0022", "{}").0, 2);
    assert_eq!(run_with(&["--filter", "box"], "0022", "{}").0, 2);
    assert_eq!(run_with(&["--unknown"], "0022", "{}").0, 2);
    assert_eq!(run_with(&[], "0022", "not json").0, 2);
    assert_eq!(run_with(&[], "0022", r#"{"jobs":[{"source":"/a"}]}"#).0, 2);
}

#[test]
fn an_empty_job_list_gives_no_results() {
    assert!(results(&json!({"jobs": []})).is_empty());
}

#[test]
fn a_jpeg_is_centred_in_its_frame_on_the_background_colour() {
    let dir = Dir::new();
    let (source, target) = (dir.path("wide.jpg"), dir.path("out.jpg"));
    save_jpeg(&source, 200, 100, [220, 20, 20]);
    let got = results(&one(
        &source,
        with(size(&target, 64, 64), "background", json!([20, 20, 220])),
    ));
    assert_eq!(got[0]["status"], "ok", "{}", got[0]);
    assert_eq!(got[0]["source"], source.as_str());
    assert_eq!(got[0]["target"], target.as_str());
    assert!(got[0].get("reason").is_none());

    let bytes = fs::read(&target).expect("target");
    assert_eq!(
        jpeg_frame(&bytes),
        (0xC2, vec![0x22, 0x11, 0x11]),
        "progressive with 4:2:0 chroma"
    );
    let picture = image::load_from_memory(&bytes).expect("decode").into_rgb8();
    assert_eq!(picture.dimensions(), (64, 64));
    assert!(
        near(&picture.get_pixel(32, 32).0, &[220, 20, 20]),
        "picture in the middle: {:?}",
        picture.get_pixel(32, 32)
    );
    assert!(
        near(&picture.get_pixel(32, 4).0, &[20, 20, 220]),
        "frame above: {:?}",
        picture.get_pixel(32, 4)
    );
    assert!(
        near(&picture.get_pixel(32, 60).0, &[20, 20, 220]),
        "frame below: {:?}",
        picture.get_pixel(32, 60)
    );
    assert_eq!(
        dir.names(),
        ["out.jpg", "wide.jpg"],
        "no temporary file stays behind"
    );
}

#[test]
fn without_a_background_the_frame_is_black() {
    let dir = Dir::new();
    let (source, target) = (dir.path("wide.png"), dir.path("out.png"));
    save_png(&source, 20, 10, [200, 200, 200]);
    let got = results(&one(
        &source,
        with(size(&target, 20, 20), "background", Value::Null),
    ));
    assert_eq!(got[0]["status"], "ok", "{}", got[0]);
    let picture = image::open(&target).expect("decode").into_rgb8();
    assert_eq!(picture.get_pixel(0, 0).0, [0, 0, 0]);
    assert_eq!(picture.get_pixel(10, 10).0, [200, 200, 200]);
}

#[test]
fn an_opaque_png_stays_an_interlaced_rgb_png() {
    let dir = Dir::new();
    let (source, target) = (dir.path("tall.png"), dir.path("out.png"));
    save_png(&source, 100, 200, [10, 200, 30]);
    let got = results(&one(
        &source,
        with(size(&target, 50, 50), "background", json!([1, 2, 3])),
    ));
    assert_eq!(got[0]["status"], "ok", "{}", got[0]);
    let bytes = fs::read(&target).expect("target");
    assert_eq!(
        &bytes[16..29],
        &[0, 0, 0, 50, 0, 0, 0, 50, 8, 2, 0, 0, 1],
        "50x50, 8-bit RGB, interlaced"
    );
    let picture = image::load_from_memory(&bytes).expect("decode").into_rgb8();
    assert_eq!(picture.get_pixel(0, 25).0, [1, 2, 3]);
    assert_eq!(picture.get_pixel(12, 25).0, [1, 2, 3]);
    assert_eq!(picture.get_pixel(13, 25).0, [10, 200, 30]);
    assert_eq!(picture.get_pixel(37, 0).0, [10, 200, 30]);
    assert_eq!(picture.get_pixel(38, 49).0, [1, 2, 3]);
}

#[test]
fn a_png_with_alpha_keeps_it_and_gets_a_transparent_frame() {
    let dir = Dir::new();
    let (source, target) = (dir.path("glass.png"), dir.path("out.png"));
    save_png_alpha(&source, 40, 20, [10, 200, 30, 255]);
    let got = results(&one(&source, size(&target, 20, 20)));
    assert_eq!(got[0]["status"], "ok", "{}", got[0]);
    let bytes = fs::read(&target).expect("target");
    assert_eq!(&bytes[24..29], &[8, 6, 0, 0, 1], "8-bit RGBA, interlaced");
    let picture = image::load_from_memory(&bytes)
        .expect("decode")
        .into_rgba8();
    assert_eq!(picture.get_pixel(0, 0).0, [0, 0, 0, 0]);
    assert_eq!(picture.get_pixel(10, 10).0, [10, 200, 30, 255]);
}

#[test]
fn a_png_with_alpha_gets_an_opaque_frame_when_transparency_is_not_kept() {
    let dir = Dir::new();
    let (source, target) = (dir.path("glass.png"), dir.path("out.png"));
    save_png_alpha(&source, 40, 20, [10, 200, 30, 128]);
    let job = with(
        with(size(&target, 20, 20), "keep_transparency", json!(false)),
        "background",
        json!([9, 8, 7]),
    );
    let got = results(&one(&source, job));
    assert_eq!(got[0]["status"], "ok", "{}", got[0]);
    let picture = image::open(&target).expect("decode").into_rgba8();
    assert_eq!(picture.get_pixel(0, 0).0, [9, 8, 7, 255]);
    assert_eq!(
        picture.get_pixel(10, 10).0,
        [10, 200, 30, 129],
        "the picture keeps its own alpha, through the adapter's 7-bit store"
    );
}

#[test]
fn a_fully_transparent_pixel_comes_out_black() {
    let dir = Dir::new();
    let (source, target) = (dir.path("ghost.png"), dir.path("out.png"));
    save_png_alpha(&source, 8, 8, [90, 90, 90, 1]);
    let got = results(&one(&source, size(&target, 8, 8)));
    assert_eq!(got[0]["status"], "ok", "{}", got[0]);
    assert_eq!(
        image::open(&target)
            .expect("decode")
            .into_rgba8()
            .get_pixel(4, 4)
            .0,
        [0, 0, 0, 0]
    );
}

/// A progressive JPEG with 4:2:0 chroma, written by the JPEG library itself.
fn progressive_jpeg(width: usize, height: usize, colour: [u8; 3]) -> Vec<u8> {
    let mut compress = mozjpeg::Compress::new(mozjpeg::ColorSpace::JCS_RGB);
    compress.set_size(width, height);
    compress.set_quality(90.0);
    compress.set_progressive_mode();
    let mut started = compress.start_compress(Vec::new()).expect("start");
    started
        .write_scanlines(&colour.repeat(width * height))
        .expect("scanlines");
    started.finish().expect("finish")
}

#[test]
fn a_progressive_jpeg_is_read() {
    let dir = Dir::new();
    let (source, target) = (dir.path("progressive.jpg"), dir.path("out.jpg"));
    let bytes = progressive_jpeg(120, 80, [30, 160, 220]);
    assert_eq!(jpeg_frame(&bytes).0, 0xC2, "the source is progressive");
    fs::write(&source, bytes).expect("write");
    let got = results(&one(
        &source,
        with(size(&target, 60, 60), "keep_frame", json!(false)),
    ));
    assert_eq!(got[0]["status"], "ok", "{}", got[0]);
    let picture = image::open(&target).expect("decode").into_rgb8();
    assert_eq!(picture.dimensions(), (60, 40));
    assert!(
        near(&picture.get_pixel(30, 20).0, &[30, 160, 220]),
        "{:?}",
        picture.get_pixel(30, 20)
    );
}

#[test]
fn a_greyscale_jpeg_is_read_and_written_in_colour_as_the_adapter_does() {
    let dir = Dir::new();
    let (source, target) = (dir.path("grey.jpg"), dir.path("out.jpg"));
    DynamicImage::ImageLuma8(image::GrayImage::from_pixel(90, 60, image::Luma([140])))
        .save_with_format(&source, ImageFormat::Jpeg)
        .expect("save jpeg");
    assert_eq!(
        jpeg_frame(&fs::read(&source).expect("source")).1.len(),
        1,
        "the source has one component"
    );
    let got = results(&one(
        &source,
        with(size(&target, 30, 30), "keep_frame", json!(false)),
    ));
    assert_eq!(got[0]["status"], "ok", "{}", got[0]);
    let bytes = fs::read(&target).expect("target");
    assert_eq!(jpeg_frame(&bytes), (0xC2, vec![0x22, 0x11, 0x11]));
    let picture = image::load_from_memory(&bytes).expect("decode").into_rgb8();
    assert_eq!(picture.dimensions(), (30, 20));
    assert!(
        near(&picture.get_pixel(15, 10).0, &[140, 140, 140]),
        "{:?}",
        picture.get_pixel(15, 10)
    );
}

#[test]
fn a_baseline_jpeg_keeps_its_colours_and_is_not_turned_by_an_orientation_tag() {
    let dir = Dir::new();
    let (source, target) = (dir.path("tagged.jpg"), dir.path("out.jpg"));
    let mut plain = Vec::new();
    DynamicImage::ImageRgb8(RgbImage::from_fn(80, 40, |x, _| {
        if x < 40 {
            Rgb([200, 30, 30])
        } else {
            Rgb([30, 30, 200])
        }
    }))
    .write_to(&mut std::io::Cursor::new(&mut plain), ImageFormat::Jpeg)
    .expect("jpeg");
    assert_eq!(jpeg_frame(&plain).0, 0xC0, "the source is baseline");
    // An Exif segment that asks viewers to turn the picture a quarter.
    let mut tagged = plain[..2].to_vec();
    tagged.extend_from_slice(&[0xFF, 0xE1, 0, 34]);
    tagged.extend_from_slice(
        b"Exif\0\0MM\0*\0\0\0\x08\0\x01\x01\x12\0\x03\0\0\0\x01\0\x06\0\0\0\0\0\0",
    );
    tagged.extend_from_slice(&plain[2..]);
    fs::write(&source, tagged).expect("write");
    let got = results(&one(
        &source,
        with(size(&target, 40, 40), "keep_frame", json!(false)),
    ));
    assert_eq!(got[0]["status"], "ok", "{}", got[0]);
    let picture = image::open(&target).expect("decode").into_rgb8();
    assert_eq!(picture.dimensions(), (40, 20), "still landscape");
    assert!(
        near(&picture.get_pixel(8, 10).0, &[200, 30, 30]),
        "{:?}",
        picture.get_pixel(8, 10)
    );
    assert!(
        near(&picture.get_pixel(32, 10).0, &[30, 30, 200]),
        "{:?}",
        picture.get_pixel(32, 10)
    );
}

#[test]
fn the_type_comes_from_the_content_not_the_name() {
    let dir = Dir::new();
    let (source, target) = (dir.path("named.jpg"), dir.path("out.jpg"));
    save_png(&dir.path("real.png"), 10, 10, [5, 6, 7]);
    fs::rename(dir.path("real.png"), &source).expect("rename");
    let got = results(&one(&source, size(&target, 10, 10)));
    assert_eq!(got[0]["status"], "ok", "{}", got[0]);
    assert!(fs::read(&target).expect("target").starts_with(b"\x89PNG"));
}

#[test]
fn every_size_of_an_original_gets_its_result_in_input_order() {
    let dir = Dir::new();
    let source = dir.path("photo.jpg");
    save_jpeg(&source, 300, 200, [90, 120, 150]);
    let targets = [
        dir.path("a.jpg"),
        dir.path("b.jpg"),
        dir.path("c.jpg"),
        dir.path("d.jpg"),
    ];
    let jobs = json!({"jobs": [{"source": source, "sizes": [
        size(&targets[0], 30, 30),
        with(size(&targets[1], 30, 30), "watermark", json!("logo.png")),
        with(size(&targets[2], 60, 90), "keep_frame", json!(false)),
        with(size(&targets[3], 500, 500), "constrain_only", json!(false)),
    ]}]});
    let got = results(&jobs);
    let seen: Vec<(&str, &str)> = got
        .iter()
        .map(|r| {
            (
                r["target"].as_str().unwrap_or(""),
                r["status"].as_str().unwrap_or(""),
            )
        })
        .collect();
    assert_eq!(
        seen,
        [
            (targets[0].as_str(), "ok"),
            (targets[1].as_str(), "refused"),
            (targets[2].as_str(), "ok"),
            (targets[3].as_str(), "ok")
        ]
    );
    assert_eq!(
        image::open(&targets[2])
            .expect("decode")
            .into_rgb8()
            .dimensions(),
        (60, 40)
    );
    assert_eq!(
        image::open(&targets[3])
            .expect("decode")
            .into_rgb8()
            .dimensions(),
        (500, 500)
    );
    assert!(!Path::new(&targets[1]).exists());
}

#[test]
fn files_are_0664_less_the_umask_and_replace_an_existing_target() {
    let dir = Dir::new();
    let (source, target) = (dir.path("photo.jpg"), dir.path("out.jpg"));
    save_jpeg(&source, 30, 30, [1, 2, 3]);
    fs::write(&target, b"old").expect("old target");
    for (umask, mode) in [("0002", 0o664), ("0027", 0o640), ("0000", 0o664)] {
        let (code, stdout) = run_with(&[], umask, &one(&source, size(&target, 10, 10)).to_string());
        assert_eq!(code, 0, "{stdout}");
        let meta = fs::metadata(&target).expect("target");
        assert_eq!(meta.permissions().mode() & 0o777, mode, "umask {umask}");
        assert!(meta.len() > 100, "the old content is replaced");
    }
    assert_eq!(dir.names(), ["out.jpg", "photo.jpg"]);
}

#[test]
fn rules_that_are_not_drawn_here_are_refused() {
    let dir = Dir::new();
    let mut photo = Vec::new();
    DynamicImage::ImageRgb8(RgbImage::from_pixel(20, 20, Rgb([1, 2, 3])))
        .write_to(&mut std::io::Cursor::new(&mut photo), ImageFormat::Jpeg)
        .expect("jpeg");
    assert_stopped(
        &dir,
        "a.jpg",
        &photo,
        |s| with(s, "watermark", json!("logo.png")),
        "refused",
        "watermark",
    );
    assert_stopped(
        &dir,
        "a.jpg",
        &photo,
        |s| with(s, "width", Value::Null),
        "refused",
        "no_resize",
    );
    assert_stopped(
        &dir,
        "a.jpg",
        &photo,
        |s| with(s, "height", Value::Null),
        "refused",
        "no_resize",
    );
    assert_stopped(
        &dir,
        "a.jpg",
        &photo,
        |s| with(s, "height", json!(0)),
        "refused",
        "invalid_dimensions",
    );
    assert_stopped(
        &dir,
        "a.jpg",
        &photo,
        |s| with(s, "angle", json!(90)),
        "refused",
        "unknown_field:angle",
    );
    assert_stopped(
        &dir,
        "a.jpg",
        &photo,
        |s| with(s, "quality", json!(101)),
        "refused",
        "quality_out_of_range",
    );
    assert_stopped(
        &dir,
        "a.jpg",
        &photo,
        |s| with(s, "quality", json!(23)),
        "refused",
        "quality_out_of_range",
    );
    assert_stopped(
        &dir,
        "a.jpg",
        &photo,
        |s| {
            with(
                with(s, "width", json!(70_000)),
                "constrain_only",
                json!(false),
            )
        },
        "refused",
        "geometry",
    );
    assert_stopped(
        &dir,
        "a.jpg",
        &photo,
        |s| with(with(s, "width", json!(9000)), "height", json!(9000)),
        "refused",
        "frame_too_large",
    );
}

#[test]
fn file_types_that_are_not_drawn_here_are_refused() {
    let dir = Dir::new();
    let keep = |s: Value| s;
    assert_stopped(
        &dir,
        "a.gif",
        b"GIF89a\x01\x00\x01\x00\x00\x00\x00;",
        keep,
        "refused",
        "unsupported_format",
    );
    assert_stopped(
        &dir,
        "a.webp",
        b"RIFF\x00\x00\x00\x00WEBPVP8 ",
        keep,
        "refused",
        "unsupported_format",
    );
    assert_stopped(
        &dir,
        "empty.jpg",
        b"",
        keep,
        "refused",
        "unsupported_format",
    );
    assert_stopped(
        &dir,
        "palette.png",
        &png_head(8, 3, &png_chunk(b"PLTE", &[0; 6])),
        keep,
        "refused",
        "palette_png",
    );
    assert_stopped(
        &dir,
        "deep.png",
        &png_head(16, 2, &[]),
        keep,
        "refused",
        "png_bit_depth",
    );
    assert_stopped(
        &dir,
        "bits.png",
        &png_head(1, 0, &[]),
        keep,
        "refused",
        "png_bit_depth",
    );
    assert_stopped(
        &dir,
        "keyed.png",
        &png_head(8, 2, &png_chunk(b"tRNS", &[0; 6])),
        keep,
        "refused",
        "png_transparent_colour",
    );
    assert_stopped(
        &dir,
        "cmyk.jpg",
        &jpeg_head(0xC0, 8, 4),
        keep,
        "refused",
        "cmyk_jpeg",
    );
    assert_stopped(
        &dir,
        "deep.jpg",
        &jpeg_head(0xC1, 12, 3),
        keep,
        "refused",
        "jpeg_not_exact",
    );
    assert_stopped(
        &dir,
        "lossless.jpg",
        &jpeg_head(0xC3, 8, 3),
        keep,
        "refused",
        "jpeg_not_exact",
    );
    assert_stopped(
        &dir,
        "arithmetic.jpg",
        &jpeg_head(0xC9, 8, 3),
        keep,
        "refused",
        "jpeg_not_exact",
    );
}

#[test]
fn a_jpeg_stored_as_plain_rgb_is_refused() {
    let dir = Dir::new();
    let mut bytes = vec![0xFF, 0xD8, 0xFF, 0xEE, 0, 14];
    bytes.extend_from_slice(b"Adobe\x00\x64\x00\x00\x00\x00\x00");
    bytes.extend_from_slice(&jpeg_head(0xC0, 8, 3)[2..]);
    assert_stopped(&dir, "rgb.jpg", &bytes, |s| s, "refused", "jpeg_not_exact");
}

#[test]
fn a_cut_off_jpeg_is_refused_so_the_adapter_decides_what_it_still_shows() {
    let dir = Dir::new();
    let mut photo = Vec::new();
    DynamicImage::ImageRgb8(RgbImage::from_fn(64, 64, |x, y| {
        Rgb([(x * 4) as u8, (y * 4) as u8, 90])
    }))
    .write_to(&mut std::io::Cursor::new(&mut photo), ImageFormat::Jpeg)
    .expect("jpeg");
    assert_stopped(
        &dir,
        "cut.jpg",
        &photo[..photo.len() / 2],
        |s| s,
        "refused",
        "jpeg_not_exact",
    );
}

#[test]
fn a_damaged_or_missing_original_fails_every_size_and_writes_nothing() {
    let dir = Dir::new();
    assert_stopped(
        &dir,
        "broken.png",
        &png_head(8, 2, &[]),
        |s| s,
        "failed",
        "decode:",
    );
    let mut scrambled = vec![0xFF, 0xD8, 0xFF, 0xE0, 0, 16];
    scrambled.extend_from_slice(&[7; 40]);
    scrambled.extend_from_slice(&[0xFF, 0xD9]);
    let source = dir.path("scrambled.jpg");
    fs::write(&source, &scrambled).expect("write");
    let got = results(&one(&source, size(&dir.path("never.jpg"), 10, 10)));
    assert_ne!(got[0]["status"], "ok", "{}", got[0]);

    let (first, second) = (dir.path("x.jpg"), dir.path("y.jpg"));
    let jobs = json!({"jobs": [{"source": dir.path("missing.jpg"), "sizes": [size(&first, 10, 10), size(&second, 20, 20)]}]});
    let got = results(&jobs);
    assert_eq!(got.len(), 2);
    for result in &got {
        assert_eq!(result["status"], "failed");
        assert!(result["reason"].as_str().unwrap_or("").starts_with("read:"));
    }
    assert!(
        !dir.names()
            .iter()
            .any(|n| n.ends_with(".jpg") && n != "scrambled.jpg"),
        "{:?}",
        dir.names()
    );
}

#[test]
fn a_missing_target_folder_fails_that_size_only() {
    let dir = Dir::new();
    let source = dir.path("photo.jpg");
    save_jpeg(&source, 30, 30, [1, 2, 3]);
    let (lost, kept) = (dir.path("no-such-folder/out.jpg"), dir.path("out.jpg"));
    let got = results(
        &json!({"jobs": [{"source": source, "sizes": [size(&lost, 10, 10), size(&kept, 10, 10)]}]}),
    );
    assert_eq!(got[0]["status"], "failed");
    assert!(
        got[0]["reason"]
            .as_str()
            .unwrap_or("")
            .starts_with("write:")
    );
    assert_eq!(got[1]["status"], "ok");
    assert_eq!(dir.names(), ["out.jpg", "photo.jpg"]);
}

#[test]
fn a_relative_source_is_refused() {
    let dir = Dir::new();
    let got = results(&one("photo.jpg", size(&dir.path("out.jpg"), 10, 10)));
    assert_eq!(
        (got[0]["status"].as_str(), got[0]["reason"].as_str()),
        (Some("refused"), Some("path_not_absolute"))
    );
}

#[test]
fn one_bad_original_does_not_stop_the_others() {
    let dir = Dir::new();
    let good = dir.path("good.png");
    save_png(&good, 12, 12, [3, 4, 5]);
    let bad = dir.path("bad.png");
    fs::write(&bad, png_head(8, 3, &[])).expect("write");
    let jobs = json!({"jobs": [
        {"source": bad, "sizes": [size(&dir.path("bad-out.png"), 6, 6)]},
        {"source": good, "sizes": [size(&dir.path("good-out.png"), 6, 6)]},
    ]});
    let got = results(&jobs);
    assert_eq!(
        (got[0]["status"].as_str(), got[1]["status"].as_str()),
        (Some("refused"), Some("ok"))
    );
}

/// Runs the program with its address space limited to `kib` kibibytes; returns the exit status, the
/// report and the seconds it took.
fn run_limited(args: &[&str], kib: u32, jobs: &Value) -> (i32, String, f64) {
    let started = std::time::Instant::now();
    let mut child = Command::new("sh")
        .arg("-c")
        .arg(format!("ulimit -v {kib}; exec \"$0\" \"$@\""))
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
        .write_all(jobs.to_string().as_bytes())
        .expect("write stdin");
    let output = child.wait_with_output().expect("wait");
    (
        output.status.code().unwrap_or(-1),
        String::from_utf8_lossy(&output.stdout).into_owned(),
        started.elapsed().as_secs_f64(),
    )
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

/// Rewrites the width and height in a PNG's header, with the header's checksum set right again.
fn claim_png_size(bytes: &mut [u8], width: u32, height: u32) {
    bytes[16..20].copy_from_slice(&width.to_be_bytes());
    bytes[20..24].copy_from_slice(&height.to_be_bytes());
    let crc = crc32fast::hash(&bytes[12..29]);
    bytes[29..33].copy_from_slice(&crc.to_be_bytes());
}

/// A picture whose header claims more pixels than the cap is refused from the header alone: quickly,
/// and inside an address space far too small to hold what the header claims.
fn assert_refused_from_the_header(source: &str, target: &str) {
    let (code, stdout, seconds) = run_limited(
        &["--threads", "2"],
        512 * 1024,
        &one(source, size(target, 10, 10)),
    );
    assert_eq!(code, 0, "stdout: {stdout}");
    let report: Value = serde_json::from_str(&stdout).expect("report is JSON");
    let result = &report["results"][0];
    assert_eq!(result["status"], "refused", "{result}");
    assert_eq!(result["reason"], "source_too_large", "{result}");
    assert!(seconds < 5.0, "took {seconds} s");
    assert!(!Path::new(target).exists());
}

#[test]
fn a_jpeg_whose_header_claims_more_pixels_than_the_cap_is_refused_before_decoding() {
    let dir = Dir::new();
    let (small, target) = (dir.path("small.jpg"), dir.path("out.jpg"));
    save_jpeg(&small, 16, 16, [10, 20, 30]);
    let bytes = fs::read(&small).expect("read");
    for (width, height) in [(12_000, 12_000), (65_535, 65_535)] {
        for progressive in [false, true] {
            let mut claimed = if progressive {
                progressive_jpeg(16, 16, [10, 20, 30])
            } else {
                bytes.clone()
            };
            claim_jpeg_size(&mut claimed, width, height);
            let source = dir.path("claimed.jpg");
            fs::write(&source, &claimed).expect("write");
            assert_refused_from_the_header(&source, &target);
        }
    }
}

#[test]
fn a_png_whose_header_claims_more_pixels_than_the_cap_is_refused_before_decoding() {
    let dir = Dir::new();
    let (small, target) = (dir.path("small.png"), dir.path("out.png"));
    save_png(&small, 16, 16, [10, 20, 30]);
    let bytes = fs::read(&small).expect("read");
    for (width, height) in [(12_000, 12_000), (65_535, 65_535), (u32::MAX, u32::MAX)] {
        let mut claimed = bytes.clone();
        claim_png_size(&mut claimed, width, height);
        let source = dir.path("claimed.png");
        fs::write(&source, &claimed).expect("write");
        assert_refused_from_the_header(&source, &target);
    }
}

#[test]
fn a_large_picture_under_the_cap_still_draws_and_the_cap_is_an_option() {
    let dir = Dir::new();
    let (jpeg, png) = (dir.path("large.jpg"), dir.path("large.png"));
    save_jpeg(&jpeg, 2000, 1500, [90, 120, 150]);
    save_png(&png, 2000, 1500, [90, 120, 150]);
    for (source, target) in [(&jpeg, dir.path("out.jpg")), (&png, dir.path("out.png"))] {
        let jobs = one(source, size(&target, 240, 300));
        let status = |args: &[&str]| {
            let _ = fs::remove_file(&target);
            let (code, stdout) = run_with(args, "0002", &jobs.to_string());
            assert_eq!(code, 0, "stdout: {stdout}");
            let report: Value = serde_json::from_str(&stdout).expect("report is JSON");
            (
                report["results"][0]["status"].clone(),
                report["results"][0]["reason"].clone(),
                Path::new(&target).exists(),
            )
        };
        assert_eq!(status(&[]), (json!("ok"), Value::Null, true));
        assert_eq!(
            status(&["--max-source-pixels", "3000000"]),
            (json!("ok"), Value::Null, true),
            "a picture of exactly the cap is drawn"
        );
        assert_eq!(
            status(&["--max-source-pixels", "2999999"]),
            (json!("refused"), json!("source_too_large"), false)
        );
        assert_eq!(
            status(&["--max-source-pixels", "0"]),
            (json!("refused"), json!("source_too_large"), false)
        );
    }
    assert_eq!(
        run_with(&["--max-source-pixels", "many"], "0022", "{}").0,
        2
    );
    assert_eq!(run_with(&["--max-source-pixels"], "0022", "{}").0, 2);
}

#[test]
fn originals_over_their_share_of_the_memory_budget_are_drawn_alone_and_results_keep_input_order() {
    let dir = Dir::new();
    let mut jobs = Vec::new();
    let mut targets = Vec::new();
    for (n, side) in [400u32, 40, 500, 30, 450].into_iter().enumerate() {
        let (source, target) = (
            dir.path(&format!("in{n}.jpg")),
            dir.path(&format!("out{n}.jpg")),
        );
        save_jpeg(&source, side, side, [90, 120, 150]);
        jobs.push(json!({"source": source, "sizes": [size(&target, 20, 20)]}));
        targets.push(target);
    }
    let jobs = json!({ "jobs": jobs });
    // 400 x 400 x 3 bytes is over a third of 1 MiB; 40 x 40 is far under it.
    for budget in ["1048576", "1073741824"] {
        targets.iter().for_each(|t| {
            let _ = fs::remove_file(t);
        });
        let (code, stdout) = run_with(
            &["--threads", "3", "--memory-budget", budget],
            "0002",
            &jobs.to_string(),
        );
        assert_eq!(code, 0, "stdout: {stdout}");
        let report: Value = serde_json::from_str(&stdout).expect("report is JSON");
        let seen: Vec<(&str, &str)> = report["results"]
            .as_array()
            .expect("results")
            .iter()
            .map(|r| {
                (
                    r["target"].as_str().unwrap_or(""),
                    r["status"].as_str().unwrap_or(""),
                )
            })
            .collect();
        let want: Vec<(&str, &str)> = targets.iter().map(|t| (t.as_str(), "ok")).collect();
        assert_eq!(seen, want, "budget {budget}");
        assert!(targets.iter().all(|t| Path::new(t).exists()));
    }
    // A file larger than the whole budget is not read at all.
    let (code, stdout) = run_with(&["--memory-budget", "100"], "0002", &jobs.to_string());
    assert_eq!(code, 0, "stdout: {stdout}");
    let report: Value = serde_json::from_str(&stdout).expect("report is JSON");
    for result in report["results"].as_array().expect("results") {
        assert_eq!(result["status"], "refused", "{result}");
        assert_eq!(result["reason"], "source_too_large", "{result}");
    }
    assert_eq!(run_with(&["--memory-budget", "0"], "0022", "{}").0, 2);
    assert_eq!(run_with(&["--memory-budget", "lots"], "0022", "{}").0, 2);
}

#[test]
fn a_flat_png_is_packed_as_small_as_the_adapters_deflate_library_packs_it() {
    let dir = Dir::new();
    let (source, target) = (dir.path("flat.png"), dir.path("out.png"));
    save_png(&source, 50, 50, [200, 30, 60]);
    let enlarge = with(size(&target, 700, 700), "constrain_only", json!(false));
    let got = results(&one(&source, enlarge));
    assert_eq!(got[0]["status"], "ok", "{}", got[0]);
    // The adapter's file for this picture is 3,348 bytes, 21 of them a chunk not written here.
    let bytes = fs::metadata(&target).expect("target").len();
    assert!(bytes <= 3_400, "{bytes} bytes");
}
