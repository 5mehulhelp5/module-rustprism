//! Geometry, drawing and encoding with the behaviour of the framework's GD image adapter.

use std::fs;
use std::io::{self, Cursor, Write};
use std::os::unix::fs::OpenOptionsExt;
use std::path::Path;
use std::sync::atomic::{AtomicU64, Ordering};

use fast_image_resize::images::{Image, ImageRef};
use fast_image_resize::{FilterType, PixelType, ResizeAlg, ResizeOptions, Resizer};
use image::{DynamicImage, ImageFormat, ImageReader};

use crate::job::{Stop, failed, refused};

/// The rules of one size that decide its geometry.
#[derive(Clone, Copy, Debug)]
pub struct Rules {
    pub keep_aspect_ratio: bool,
    pub keep_frame: bool,
    pub constrain_only: bool,
}

/// Where the scaled picture sits inside the output frame, as the adapter computes it.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub struct Geometry {
    pub dst_x: i64,
    pub dst_y: i64,
    pub dst_width: i64,
    pub dst_height: i64,
    pub frame_width: i64,
    pub frame_height: i64,
}

/// The adapter's resize values for a source of the given size, step by step as `_adaptResizeValues`
/// and `_checkAspectRatio` compute them (same order of floating-point operations, same rounding).
/// `None` where the adapter throws: no dimension, a dimension below one, or a division by zero.
#[allow(clippy::cast_precision_loss, clippy::cast_possible_truncation)]
pub fn geometry(
    src_width: u32,
    src_height: u32,
    width: Option<i64>,
    height: Option<i64>,
    rules: Rules,
) -> Option<Geometry> {
    if width.is_some_and(|w| w <= 0)
        || height.is_some_and(|h| h <= 0)
        || src_width == 0
        || src_height == 0
    {
        return None;
    }
    let (src_width, src_height) = (f64::from(src_width), f64::from(src_height));
    let (mut frame_width, mut frame_height) = match (width, height) {
        (None, None) => return None,
        (Some(w), Some(h)) => (w as f64, h as f64),
        (None, Some(h)) if rules.keep_frame => (h as f64, h as f64),
        (Some(w), None) if rules.keep_frame => (w as f64, w as f64),
        (None, Some(h)) => ((h as f64 * (src_width / src_height)).round(), h as f64),
        (Some(w), None) => (w as f64, (w as f64 * (src_height / src_width)).round()),
    };

    let (mut dst_width, mut dst_height) = (frame_width, frame_height);
    if rules.keep_aspect_ratio {
        if rules.constrain_only && frame_width >= src_width && frame_height >= src_height {
            dst_width = src_width;
            dst_height = src_height;
        }
        if frame_height == 0.0 {
            return None;
        }
        if src_width / src_height >= frame_width / frame_height {
            dst_height = (dst_width / src_width * src_height).round().max(1.0);
        } else {
            dst_width = (dst_height / src_height * src_width).round().max(1.0);
        }
    }

    let mut dst_y = ((frame_height - dst_height) / 2.0).round();
    let mut dst_x = ((frame_width - dst_width) / 2.0).round();
    if !rules.keep_frame {
        frame_width = dst_width;
        frame_height = dst_height;
        dst_y = 0.0;
        dst_x = 0.0;
    }
    Some(Geometry {
        dst_x: dst_x as i64,
        dst_y: dst_y as i64,
        dst_width: dst_width.round() as i64,
        dst_height: dst_height.round() as i64,
        frame_width: frame_width.round() as i64,
        frame_height: frame_height.round() as i64,
    })
}

/// The resampling used unless `--filter` names another one: of the library's filters the closest to the
/// adapter's area averaging on the golden set (Test/golden).
pub const DEFAULT_FILTER: &str = "box";

/// A resampling filter of the resize library by name.
pub fn filter(name: &str) -> Option<ResizeAlg> {
    Some(match name {
        "nearest" => ResizeAlg::Nearest,
        "box" => ResizeAlg::Convolution(FilterType::Box),
        "bilinear" => ResizeAlg::Convolution(FilterType::Bilinear),
        "hamming" => ResizeAlg::Convolution(FilterType::Hamming),
        "catmull-rom" => ResizeAlg::Convolution(FilterType::CatmullRom),
        "mitchell" => ResizeAlg::Convolution(FilterType::Mitchell),
        "gaussian" => ResizeAlg::Convolution(FilterType::Gaussian),
        "lanczos3" => ResizeAlg::Convolution(FilterType::Lanczos3),
        _ => return None,
    })
}

#[derive(Clone, Copy, PartialEq, Eq, Debug)]
pub enum Kind {
    Jpeg,
    Png,
}

/// A decoded original: 8-bit RGB, or RGBA when the file has an alpha channel.
pub struct Source {
    pub kind: Kind,
    pub width: u32,
    pub height: u32,
    pub alpha: bool,
    pub pixels: Vec<u8>,
}

impl Source {
    fn channels(&self) -> usize {
        if self.alpha { 4 } else { 3 }
    }
}

/// The file type from the content, as the adapter takes it; the name plays no part.
fn sniff(bytes: &[u8]) -> Option<Kind> {
    if bytes.starts_with(&[0xFF, 0xD8, 0xFF]) {
        Some(Kind::Jpeg)
    } else if bytes.starts_with(b"\x89PNG\r\n\x1a\n") {
        Some(Kind::Png)
    } else {
        None
    }
}

fn be16(bytes: &[u8], at: usize) -> Option<usize> {
    Some(usize::from(u16::from_be_bytes([
        *bytes.get(at)?,
        *bytes.get(at + 1)?,
    ])))
}

/// Refuses every JPEG this decoder is not known to read as the adapter's does: anything but 8-bit
/// baseline or progressive with one or three components, RGB stored without a colour transform, and a
/// file without its end marker (the adapter keeps what a damaged file still gives).
fn check_jpeg(bytes: &[u8]) -> Result<(), Stop> {
    let inexact = || refused("jpeg_not_exact");
    if !bytes.ends_with(&[0xFF, 0xD9]) {
        return Err(inexact());
    }
    let (mut at, mut frame, mut adobe_transform) = (2, None, None);
    loop {
        if bytes.get(at) != Some(&0xFF) {
            return Err(inexact());
        }
        let marker = *bytes.get(at + 1).ok_or_else(inexact)?;
        match marker {
            0xFF => at += 1,
            0x01 | 0xD0..=0xD8 => at += 2,
            0xD9 | 0xDA => break,
            _ => {
                let len = be16(bytes, at + 2).ok_or_else(inexact)?;
                let segment = bytes.get(at + 4..at + 2 + len).ok_or_else(inexact)?;
                match marker {
                    0xC0..=0xC2 => {
                        frame = Some((segment.first().copied(), segment.get(5).copied()))
                    }
                    0xC3 | 0xC5..=0xC7 | 0xC9..=0xCB | 0xCD..=0xCF => return Err(inexact()),
                    0xEE if segment.starts_with(b"Adobe") => {
                        adobe_transform = segment.get(11).copied()
                    }
                    _ => {}
                }
                at += 2 + len;
            }
        }
    }
    match frame {
        Some((Some(8), Some(1))) => Ok(()),
        Some((Some(8), Some(3))) if adobe_transform != Some(0) => Ok(()),
        Some((Some(8), Some(4))) => Err(refused("cmyk_jpeg")),
        _ => Err(inexact()),
    }
}

/// Refuses PNGs the adapter treats in ways not drawn here: a palette, a transparent colour without an
/// alpha channel, and any bit depth but eight. Returns whether the file has an alpha channel.
fn check_png(bytes: &[u8]) -> Result<bool, Stop> {
    let damaged = || failed("png header unreadable");
    if bytes.get(12..16) != Some(b"IHDR".as_slice()) {
        return Err(damaged());
    }
    let (depth, colour) = (
        *bytes.get(24).ok_or_else(damaged)?,
        *bytes.get(25).ok_or_else(damaged)?,
    );
    if colour == 3 {
        return Err(refused("palette_png"));
    }
    if depth != 8 {
        return Err(refused("png_bit_depth"));
    }
    let mut at = 8;
    while let Some(head) = bytes.get(at..at + 8) {
        let len = u32::from_be_bytes([head[0], head[1], head[2], head[3]]) as usize;
        match &head[4..8] {
            b"tRNS" => return Err(refused("png_transparent_colour")),
            b"IDAT" => break,
            _ => at = at.saturating_add(len).saturating_add(12),
        }
    }
    match colour {
        0 | 2 => Ok(false),
        4 | 6 => Ok(true),
        _ => Err(damaged()),
    }
}

/// An alpha value after the adapter's 7-bit store and its way back to eight bits.
fn gd_alpha(alpha: u8) -> u8 {
    let stored = 127 - (alpha >> 1);
    255 - ((stored << 1) + (stored >> 6))
}

/// Decodes an original once. Orientation tags and colour profiles are left unapplied, as the adapter
/// leaves them.
pub fn decode(bytes: &[u8]) -> Result<Source, Stop> {
    let kind = sniff(bytes).ok_or_else(|| refused("unsupported_format"))?;
    let (format, alpha) = match kind {
        Kind::Jpeg => (ImageFormat::Jpeg, check_jpeg(bytes).map(|()| false)?),
        Kind::Png => (ImageFormat::Png, check_png(bytes)?),
    };
    let decoded = ImageReader::with_format(Cursor::new(bytes), format)
        .decode()
        .map_err(|e| failed(format!("decode: {e}")))?;
    let (width, height) = (decoded.width(), decoded.height());
    let pixels = match (decoded, alpha) {
        (image @ (DynamicImage::ImageLuma8(_) | DynamicImage::ImageRgb8(_)), false) => {
            image.into_rgb8().into_raw()
        }
        (image @ (DynamicImage::ImageLumaA8(_) | DynamicImage::ImageRgba8(_)), true) => {
            let mut pixels = image.into_rgba8().into_raw();
            for p in pixels.as_chunks_mut::<4>().0 {
                p[3] = gd_alpha(p[3]);
            }
            pixels
        }
        _ => return Err(refused("pixel_format")),
    };
    if width == 0 || height == 0 {
        return Err(failed("empty picture"));
    }
    Ok(Source {
        kind,
        width,
        height,
        alpha,
        pixels,
    })
}

/// The pixel rules of one size.
#[derive(Clone, Copy, Debug)]
pub struct Paint {
    pub keep_transparency: bool,
    pub background: Option<[u8; 3]>,
}

/// A drawn frame: `channels` bytes per pixel, rows top to bottom.
pub struct Frame {
    pub width: usize,
    pub height: usize,
    pub channels: usize,
    pub pixels: Vec<u8>,
}

/// More pixels than this in one output are left to the caller's own image code.
const MAX_FRAME_PIXELS: i64 = 64_000_000;

/// Draws one size as the adapter does: a frame filled with the background colour (transparent for a
/// source with an alpha channel when transparency is kept), then the scaled picture copied over its
/// rectangle. The picture replaces the frame's pixels; a source with an alpha channel keeps it.
pub fn render(source: &Source, g: Geometry, paint: Paint, alg: ResizeAlg) -> Result<Frame, Stop> {
    let inside = g.dst_x >= 0
        && g.dst_y >= 0
        && g.dst_x + g.dst_width <= g.frame_width
        && g.dst_y + g.dst_height <= g.frame_height;
    if g.dst_width < 1
        || g.dst_height < 1
        || !inside
        || g.frame_width > 65_535
        || g.frame_height > 65_535
    {
        return Err(refused("geometry"));
    }
    if g.frame_width * g.frame_height > MAX_FRAME_PIXELS {
        return Err(refused("frame_too_large"));
    }
    let size = |v: i64| usize::try_from(v).map_err(|_| refused("geometry"));
    let (frame_width, frame_height) = (size(g.frame_width)?, size(g.frame_height)?);
    let (dst_x, dst_y, dst_width, dst_height) = (
        size(g.dst_x)?,
        size(g.dst_y)?,
        size(g.dst_width)?,
        size(g.dst_height)?,
    );
    let channels = source.channels();

    let mut scaled =
        if (g.dst_width, g.dst_height) == (i64::from(source.width), i64::from(source.height)) {
            source.pixels.clone()
        } else {
            let pixel_type = if source.alpha {
                PixelType::U8x4
            } else {
                PixelType::U8x3
            };
            let from = ImageRef::new(source.width, source.height, &source.pixels, pixel_type)
                .map_err(|e| failed(format!("resize: {e}")))?;
            let (width, height) = (
                u32::try_from(dst_width).map_err(|_| refused("geometry"))?,
                u32::try_from(dst_height).map_err(|_| refused("geometry"))?,
            );
            let mut to = Image::new(width, height, pixel_type);
            Resizer::new()
                .resize(&from, &mut to, &ResizeOptions::new().resize_alg(alg))
                .map_err(|e| failed(format!("resize: {e}")))?;
            to.into_vec()
        };
    if source.alpha {
        for p in scaled.as_chunks_mut::<4>().0 {
            p[3] = gd_alpha(p[3]);
            if p[3] == 0 {
                p[..3].fill(0);
            }
        }
    }

    let [red, green, blue] = paint.background.unwrap_or([0, 0, 0]);
    let fill: &[u8] = match (source.alpha, paint.keep_transparency) {
        (true, true) => &[0, 0, 0, 0],
        (true, false) => &[red, green, blue, 255],
        (false, _) => &[red, green, blue],
    };
    let mut pixels = fill.repeat(frame_width * frame_height);
    let row = dst_width * channels;
    for (y, line) in scaled.chunks_exact(row).enumerate() {
        let at = ((dst_y + y) * frame_width + dst_x) * channels;
        pixels[at..at + row].copy_from_slice(line);
    }
    Ok(Frame {
        width: frame_width,
        height: frame_height,
        channels,
        pixels,
    })
}

/// The file bytes in the source's own type, as the adapter saves them: a progressive JPEG with
/// 4:2:0 chroma at the given quality, or an interlaced PNG at the highest compression level.
pub fn encode(kind: Kind, frame: &Frame, quality: u8) -> Result<Vec<u8>, Stop> {
    match kind {
        Kind::Jpeg => {
            let dimension = |v: usize| u16::try_from(v).map_err(|_| refused("geometry"));
            let mut out = Vec::new();
            let mut encoder = jpeg_encoder::Encoder::new(&mut out, quality);
            encoder.set_progressive(true);
            encoder.set_sampling_factor(jpeg_encoder::SamplingFactor::R_4_2_0);
            encoder.set_optimized_huffman_tables(true);
            encoder
                .encode(
                    &ycbcr_420(frame),
                    dimension(frame.width)?,
                    dimension(frame.height)?,
                    jpeg_encoder::ColorType::Ycbcr,
                )
                .map_err(|e| failed(format!("jpeg: {e}")))?;
            Ok(out)
        }
        Kind::Png => encode_png(frame).map_err(|e| failed(format!("png: {e}"))),
    }
}

/// RGB as YCbCr with the JPEG library's fixed-point conversion, and the chroma of every 2x2 block
/// replaced by the block's average with the library's alternating rounding. The encoder takes one
/// chroma sample per block, so it then stores what the library's own downsampling stores.
fn ycbcr_420(frame: &Frame) -> Vec<u8> {
    let (width, height) = (frame.width, frame.height);
    let mut out = Vec::with_capacity(frame.pixels.len());
    for p in frame.pixels.as_chunks::<3>().0 {
        let (r, g, b) = (i32::from(p[0]), i32::from(p[1]), i32::from(p[2]));
        let y = (19595 * r + 38470 * g + 7471 * b + 32768) >> 16;
        let cb = (-11059 * r - 21709 * g + 32768 * b + (128 << 16) + 32767) >> 16;
        let cr = (32768 * r - 27439 * g - 5329 * b + (128 << 16) + 32767) >> 16;
        out.extend([y, cb, cr].map(|v| u8::try_from(v.clamp(0, 255)).unwrap_or(0)));
    }
    for top in (0..height).step_by(2) {
        let bottom = (top + 1).min(height - 1);
        for left in (0..width).step_by(2) {
            let right = (left + 1).min(width - 1);
            let block = [
                (top * width + left) * 3,
                (top * width + right) * 3,
                (bottom * width + left) * 3,
                (bottom * width + right) * 3,
            ];
            let bias = if left % 4 == 0 { 1 } else { 2 };
            for channel in 1..3 {
                let sum: u16 = block.iter().map(|at| u16::from(out[at + channel])).sum();
                let mean = u8::try_from((sum + bias) >> 2).unwrap_or(255);
                block.iter().for_each(|at| out[at + channel] = mean);
            }
        }
    }
    out
}

/// Start column, start row, column step and row step of the seven interlace passes.
const PASSES: [(usize, usize, usize, usize); 7] = [
    (0, 0, 8, 8),
    (4, 0, 8, 8),
    (0, 4, 4, 8),
    (2, 0, 4, 4),
    (0, 2, 2, 4),
    (1, 0, 2, 2),
    (0, 1, 1, 2),
];

fn paeth(a: u8, b: u8, c: u8) -> u8 {
    let (pa, pb, pc) = (
        i16::from(b) - i16::from(c),
        i16::from(a) - i16::from(c),
        i16::from(a) + i16::from(b) - 2 * i16::from(c),
    );
    let (pa, pb, pc) = (pa.abs(), pb.abs(), pc.abs());
    if pa <= pb && pa <= pc {
        a
    } else if pb <= pc {
        b
    } else {
        c
    }
}

/// One scanline through PNG filter `kind` (0 none, 1 sub, 2 up, 3 average, 4 Paeth).
fn filter_row(kind: u8, bpp: usize, prev: &[u8], cur: &[u8], out: &mut [u8]) {
    for i in 0..cur.len() {
        let (a, c) = if i >= bpp {
            (cur[i - bpp], prev[i - bpp])
        } else {
            (0, 0)
        };
        let b = prev[i];
        let predicted = match kind {
            1 => a,
            2 => b,
            3 => u8::try_from((u16::from(a) + u16::from(b)) / 2).unwrap_or(0),
            4 => paeth(a, b, c),
            _ => 0,
        };
        out[i] = cur[i].wrapping_sub(predicted);
    }
}

/// An interlaced 8-bit RGB or RGBA PNG; each scanline takes the filter with the smallest sum of
/// absolute differences.
fn encode_png(frame: &Frame) -> io::Result<Vec<u8>> {
    let (width, height, bpp) = (frame.width, frame.height, frame.channels);
    let mut zlib = flate2::write::ZlibEncoder::new(Vec::new(), flate2::Compression::new(9));
    for (x0, y0, dx, dy) in PASSES {
        if x0 >= width || y0 >= height {
            continue;
        }
        let len = (width - x0).div_ceil(dx) * bpp;
        let (mut prev, mut cur) = (vec![0u8; len], vec![0u8; len]);
        let (mut best, mut candidate) = (vec![0u8; len + 1], vec![0u8; len + 1]);
        for y in (y0..height).step_by(dy) {
            for (i, x) in (x0..width).step_by(dx).enumerate() {
                let at = (y * width + x) * bpp;
                cur[i * bpp..(i + 1) * bpp].copy_from_slice(&frame.pixels[at..at + bpp]);
            }
            let mut best_sum = u64::MAX;
            for kind in 0..5u8 {
                candidate[0] = kind;
                filter_row(kind, bpp, &prev, &cur, &mut candidate[1..]);
                let sum = candidate[1..]
                    .iter()
                    .map(|&v| u64::from(v.min(v.wrapping_neg())))
                    .sum();
                if sum < best_sum {
                    best_sum = sum;
                    std::mem::swap(&mut best, &mut candidate);
                }
            }
            zlib.write_all(&best)?;
            std::mem::swap(&mut prev, &mut cur);
        }
    }
    let data = zlib.finish()?;

    let be32 = |v: usize| {
        u32::try_from(v)
            .map(u32::to_be_bytes)
            .map_err(io::Error::other)
    };
    let mut header = Vec::with_capacity(13);
    header.extend_from_slice(&be32(width)?);
    header.extend_from_slice(&be32(height)?);
    header.extend_from_slice(&[8, if bpp == 4 { 6 } else { 2 }, 0, 0, 1]);
    let mut out = b"\x89PNG\r\n\x1a\n".to_vec();
    for (name, body) in [
        (b"IHDR", header.as_slice()),
        (b"IDAT", data.as_slice()),
        (b"IEND", &[]),
    ] {
        out.extend_from_slice(&be32(body.len())?);
        let mut crc = crc32fast::Hasher::new();
        crc.update(name);
        crc.update(body);
        out.extend_from_slice(name);
        out.extend_from_slice(body);
        out.extend_from_slice(&crc.finalize().to_be_bytes());
    }
    Ok(out)
}

static TEMP_SEQUENCE: AtomicU64 = AtomicU64::new(0);

/// Writes under a temporary name in the target's folder, then renames, so a reader never sees a
/// partial file. The mode is 0664 less the umask. The folder must exist.
pub fn write_atomic(target: &Path, bytes: &[u8]) -> io::Result<()> {
    let (Some(dir), Some(name)) = (target.parent(), target.file_name()) else {
        return Err(io::Error::other("target has no folder or name"));
    };
    let sequence = TEMP_SEQUENCE.fetch_add(1, Ordering::Relaxed);
    let temp = dir.join(format!(
        ".{}.{}-{sequence}.tmp",
        name.to_string_lossy(),
        std::process::id()
    ));
    let written = fs::OpenOptions::new()
        .write(true)
        .create_new(true)
        .mode(0o664)
        .open(&temp)
        .and_then(|mut file| file.write_all(bytes))
        .and_then(|()| fs::rename(&temp, target));
    if written.is_err() {
        let _ = fs::remove_file(&temp);
    }
    written
}

#[cfg(test)]
mod tests {
    use super::*;

    type Row = (u32, u32, Option<i64>, Option<i64>, u8, Option<[i64; 6]>);

    fn rules(bits: u8) -> Rules {
        Rules {
            keep_aspect_ratio: bits & 1 != 0,
            keep_frame: bits & 2 != 0,
            constrain_only: bits & 4 != 0,
        }
    }

    fn rect(g: Option<Geometry>) -> Option<[i64; 6]> {
        g.map(|g| {
            [
                g.dst_x,
                g.dst_y,
                g.dst_width,
                g.dst_height,
                g.frame_width,
                g.frame_height,
            ]
        })
    }

    /// Every row was produced by the adapter itself (Test/golden/core.php geometry).
    #[test]
    fn matches_the_adapter_on_the_whole_grid() {
        let rows: Vec<Row> =
            match serde_json::from_str(include_str!("../tests/fixtures/geometry.json")) {
                Ok(rows) => rows,
                Err(e) => unreachable!("fixture must parse: {e}"),
            };
        assert!(rows.len() > 2000);
        let wrong: Vec<String> = rows
            .iter()
            .filter(|(sw, sh, w, h, bits, want)| {
                rect(geometry(*sw, *sh, *w, *h, rules(*bits))) != *want
            })
            .map(|row| format!("{row:?}"))
            .collect();
        assert!(
            wrong.is_empty(),
            "{} of {} rows differ, first: {:?}",
            wrong.len(),
            rows.len(),
            wrong.first()
        );
    }

    #[test]
    fn landscape_in_a_portrait_frame_is_centred() {
        let g = geometry(2000, 1500, Some(240), Some(300), rules(0b111));
        assert_eq!(rect(g), Some([0, 60, 240, 180, 240, 300]));
    }

    #[test]
    fn without_a_frame_the_output_is_the_scaled_picture() {
        let g = geometry(1500, 2000, Some(240), Some(300), rules(0b101));
        assert_eq!(rect(g), Some([0, 0, 225, 300, 225, 300]));
    }

    #[test]
    fn constrain_only_keeps_a_small_source_at_its_size_inside_the_frame() {
        let g = geometry(40, 30, Some(265), Some(265), rules(0b111));
        assert_eq!(rect(g), Some([113, 118, 40, 30, 265, 265]));
    }

    #[test]
    fn without_constrain_only_a_small_source_is_enlarged() {
        let g = geometry(40, 30, Some(265), Some(265), rules(0b011));
        assert_eq!(rect(g), Some([0, 33, 265, 199, 265, 265]));
    }

    #[test]
    fn one_missing_dimension_follows_the_source_ratio_without_a_frame() {
        let g = geometry(2000, 1500, Some(50), None, rules(0b001));
        assert_eq!(rect(g), Some([0, 0, 50, 38, 50, 38]));
        let g = geometry(2000, 1500, None, Some(50), rules(0b011));
        assert_eq!(rect(g), Some([0, 6, 50, 38, 50, 50]));
    }

    #[test]
    fn no_dimension_or_a_dimension_below_one_has_no_geometry() {
        assert_eq!(geometry(10, 10, None, None, rules(0b111)), None);
        assert_eq!(geometry(10, 10, Some(0), Some(5), rules(0b111)), None);
        assert_eq!(geometry(10, 10, Some(5), Some(-5), rules(0b111)), None);
    }

    #[test]
    fn a_frame_that_rounds_to_zero_height_has_no_geometry_as_the_adapter_divides_by_it() {
        assert_eq!(geometry(300, 1, Some(50), None, rules(0b001)), None);
    }
}
