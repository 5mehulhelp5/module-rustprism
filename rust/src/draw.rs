//! Geometry, drawing and encoding with the behaviour of the framework's GD image adapter.

use std::fs;
use std::io::{self, Cursor, Write};
use std::os::unix::fs::OpenOptionsExt;
use std::path::Path;
use std::sync::atomic::{AtomicU64, Ordering};

use image::{DynamicImage, ImageDecoder, ImageFormat, ImageReader};
use rayon::prelude::*;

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

#[derive(Clone, Copy, PartialEq, Eq, Debug)]
pub enum Kind {
    Jpeg,
    Png,
}

/// What a file's header says about the picture, read before anything is decoded.
#[derive(Clone, Copy, PartialEq, Eq, Debug)]
pub struct Header {
    pub kind: Kind,
    pub width: u32,
    pub height: u32,
    pub alpha: bool,
    /// A progressive JPEG: the JPEG library keeps every coefficient in memory while it decodes.
    pub progressive: bool,
}

impl Header {
    pub fn pixels(&self) -> u64 {
        u64::from(self.width) * u64::from(self.height)
    }

    /// The most memory decoding takes, in bytes, on top of the file itself: the decoded pixels (three
    /// bytes each, four with an alpha channel), for a progressive JPEG the library's coefficients (at
    /// most three components of two bytes per pixel), and for a greyscale PNG the copy it is widened
    /// from (one byte per pixel, two with an alpha channel).
    pub fn decode_bytes(&self) -> u64 {
        let per_pixel = match (self.kind, self.progressive, self.alpha) {
            (Kind::Jpeg, false, _) => 3,
            (Kind::Jpeg, true, _) => 3 + 6,
            (Kind::Png, _, false) => 3 + 1,
            (Kind::Png, _, true) => 4 + 2,
        };
        self.pixels().saturating_mul(per_pixel)
    }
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
/// file without its end marker (the adapter keeps what a damaged file still gives). Returns the width
/// and height of the frame header and whether the file is progressive.
fn check_jpeg(bytes: &[u8]) -> Result<(u32, u32, bool), Stop> {
    let inexact = || refused("jpeg_not_exact");
    if !bytes.ends_with(&[0xFF, 0xD9]) {
        return Err(inexact());
    }
    let (mut at, mut frame, mut adobe_transform) = (2, None, None);
    let mut size = (0, 0, false);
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
                        let height = be16(segment, 1).ok_or_else(inexact)?;
                        let width = be16(segment, 3).ok_or_else(inexact)?;
                        size = (width, height, marker == 0xC2);
                        frame = Some((segment.first().copied(), segment.get(5).copied()));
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
    let (width, height, progressive) = size;
    let size = |v: usize| u32::try_from(v).map_err(|_| inexact());
    match frame {
        Some((Some(8), Some(1))) => Ok((size(width)?, size(height)?, progressive)),
        Some((Some(8), Some(3))) if adobe_transform != Some(0) => {
            Ok((size(width)?, size(height)?, progressive))
        }
        Some((Some(8), Some(4))) => Err(refused("cmyk_jpeg")),
        _ => Err(inexact()),
    }
}

/// Refuses PNGs the adapter treats in ways not drawn here: a palette, a transparent colour without an
/// alpha channel, and any bit depth but eight. Returns the width and height of the header and whether
/// the file has an alpha channel.
fn check_png(bytes: &[u8]) -> Result<(u32, u32, bool), Stop> {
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
    let be32 = |at: usize| {
        bytes
            .get(at..at + 4)
            .and_then(|b| b.try_into().ok())
            .map(u32::from_be_bytes)
            .ok_or_else(damaged)
    };
    let (width, height) = (be32(16)?, be32(20)?);
    match colour {
        0 | 2 => Ok((width, height, false)),
        4 | 6 => Ok((width, height, true)),
        _ => Err(damaged()),
    }
}

/// An alpha value after the adapter's 7-bit store and its way back to eight bits.
fn gd_alpha(alpha: u8) -> u8 {
    let stored = 127 - (alpha >> 1);
    255 - ((stored << 1) + (stored >> 6))
}

/// Reads a file's header and refuses what is not drawn here. Nothing is decoded and no memory is
/// taken for pixels, so the caller can weigh the picture's size before it decodes.
pub fn inspect(bytes: &[u8]) -> Result<Header, Stop> {
    let kind = sniff(bytes).ok_or_else(|| refused("unsupported_format"))?;
    let (width, height, alpha, progressive) = match kind {
        Kind::Jpeg => {
            let (width, height, progressive) = check_jpeg(bytes)?;
            (width, height, false, progressive)
        }
        Kind::Png => {
            let (width, height, alpha) = check_png(bytes)?;
            (width, height, alpha, false)
        }
    };
    Ok(Header {
        kind,
        width,
        height,
        alpha,
        progressive,
    })
}

/// Decodes an original once for drawing: the pixels of `decode_exact`, with an alpha channel stored
/// the adapter's way.
pub fn decode(bytes: &[u8], header: &Header) -> Result<Source, Stop> {
    let mut source = decode_exact(bytes, header)?;
    if source.alpha {
        for p in source.pixels.as_chunks_mut::<4>().0 {
            p[3] = gd_alpha(p[3]);
        }
    }
    Ok(source)
}

/// Decodes an original once; the caller has weighed `header` (from `inspect`) against its limits.
/// Orientation tags and colour profiles are left unapplied, as the adapter leaves them. A JPEG is read
/// by the same JPEG library family the adapter uses, with its default settings, into RGB; a PNG keeps
/// its alpha channel as the file has it. A decoder that finds another size than the header gave
/// stops before it takes memory for the pixels.
pub fn decode_exact(bytes: &[u8], header: &Header) -> Result<Source, Stop> {
    let (kind, alpha) = (header.kind, header.alpha);
    let size = (header.width, header.height);
    let other_size = || failed("decode: unexpected picture size");
    let pixels = match kind {
        Kind::Jpeg => decode_jpeg(bytes, size)
            .map_err(|e| failed(format!("decode: {e}")))?
            .ok_or_else(other_size)?,
        Kind::Png => {
            let reader = ImageReader::with_format(Cursor::new(bytes), ImageFormat::Png);
            let mut decoder = reader
                .into_decoder()
                .map_err(|e| failed(format!("decode: {e}")))?;
            if decoder.dimensions() != size {
                return Err(other_size());
            }
            // The decoder's own allowance is no smaller than what the caller already accepted.
            let _ = decoder.set_limits(image::Limits::no_limits());
            let decoded =
                DynamicImage::from_decoder(decoder).map_err(|e| failed(format!("decode: {e}")))?;
            match (decoded, alpha) {
                (image @ (DynamicImage::ImageLuma8(_) | DynamicImage::ImageRgb8(_)), false) => {
                    image.into_rgb8().into_raw()
                }
                (image @ (DynamicImage::ImageLumaA8(_) | DynamicImage::ImageRgba8(_)), true) => {
                    image.into_rgba8().into_raw()
                }
                _ => return Err(refused("pixel_format")),
            }
        }
    };
    let (width, height) = size;
    if width == 0
        || height == 0
        || pixels.len() != width as usize * height as usize * if alpha { 4 } else { 3 }
    {
        return Err(other_size());
    }
    Ok(Source {
        kind,
        width,
        height,
        alpha,
        pixels,
    })
}

/// The RGB pixels of a JPEG of the expected size; `None` when the library reads another size from
/// the file, before it takes any memory for the picture. The library reports an error by unwinding,
/// which the caller catches.
fn decode_jpeg(bytes: &[u8], expected: (u32, u32)) -> io::Result<Option<Vec<u8>>> {
    let opened = mozjpeg::Decompress::new_mem(bytes)?;
    let size = |v: usize| u32::try_from(v).map_err(io::Error::other);
    if (size(opened.width())?, size(opened.height())?) != expected {
        return Ok(None);
    }
    let mut started = opened.rgb()?;
    let pixels = started.read_scanlines::<u8>()?;
    started.finish()?;
    Ok(Some(pixels))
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

/// For each output position along one axis: the first source position it covers and the share of
/// every covered source position, summing to one. The output position `i` covers the source span from
/// `i * n / m` to `(i + 1) * n / m`, and a source position counts by the part of it inside that span.
#[allow(
    clippy::cast_precision_loss,
    clippy::cast_possible_truncation,
    clippy::cast_sign_loss
)]
fn spans(n: usize, m: usize) -> Vec<(usize, Vec<f32>)> {
    let scale = n as f64 / m as f64;
    (0..m)
        .map(|i| {
            let (from, to) = (i as f64 * scale, (i + 1) as f64 * scale);
            let first = (from.floor() as usize).min(n - 1);
            let mut shares: Vec<f32> = (first..n)
                .take_while(|j| (*j as f64) < to)
                .map(|j| ((((j + 1) as f64).min(to) - (j as f64).max(from)) / scale) as f32)
                .collect();
            if shares.is_empty() {
                shares.push(1.0);
            }
            (first, shares)
        })
        .collect()
}

/// A channel value as the adapter's resampling stores it: half up, then cut to a whole number.
#[allow(clippy::cast_possible_truncation, clippy::cast_sign_loss)]
fn channel(value: f32, max: f32) -> u8 {
    if value >= max + 0.5 {
        max as u8
    } else {
        (value + 0.5) as u8
    }
}

/// Scales pixels by area averaging, as the adapter's `imagecopyresampled` does for reducing and for
/// enlarging: every output pixel is the mean of the source area it covers. With an alpha channel
/// (`alpha`, four bytes per pixel) the colours are weighted by opacity, the alpha is averaged in the
/// adapter's 7-bit scale, and a pixel whose whole area is fully transparent comes out black.
/// The rows are shared out over the worker threads.
pub fn area_resize(
    src: &[u8],
    src_width: usize,
    src_height: usize,
    alpha: bool,
    width: usize,
    height: usize,
) -> Vec<u8> {
    area_resize_on(src, src_width, src_height, alpha, width, height, true)
}

/// `area_resize` with every row scaled by the calling thread, for a caller that runs whole jobs side
/// by side and must not be handed another job while it waits for its rows.
pub fn area_resize_in_this_thread(
    src: &[u8],
    src_width: usize,
    src_height: usize,
    alpha: bool,
    width: usize,
    height: usize,
) -> Vec<u8> {
    area_resize_on(src, src_width, src_height, alpha, width, height, false)
}

fn area_resize_on(
    src: &[u8],
    src_width: usize,
    src_height: usize,
    alpha: bool,
    width: usize,
    height: usize,
    shared_out: bool,
) -> Vec<u8> {
    let bytes = if alpha { 4 } else { 3 };
    // Per pixel between the two passes: three colour sums, then for alpha the 7-bit alpha and the opacity.
    let sums = if alpha { 5 } else { 3 };
    let (columns, rows) = (spans(src_width, width), spans(src_height, height));

    // Rows first: a source row enters whole into the one or two output rows it belongs to, which the
    // compiler turns into wide arithmetic. The columns are then reduced on that single row of sums.
    let mut scaled = vec![0u8; width * height * bytes];
    let scale_row = |(out, (first, shares)): (&mut [u8], &(usize, Vec<f32>))| {
        let mut tall = vec![0f32; src_width * sums];
        for (line, share) in src[first * src_width * bytes..]
            .chunks_exact(src_width * bytes)
            .zip(shares)
        {
            if alpha {
                for (acc, p) in tall
                    .as_chunks_mut::<5>()
                    .0
                    .iter_mut()
                    .zip(line.as_chunks::<4>().0)
                {
                    let stored = 127.0 - f32::from(p[3] >> 1);
                    let opacity = (127.0 - stored) * share;
                    acc[0] += f32::from(p[0]) * opacity;
                    acc[1] += f32::from(p[1]) * opacity;
                    acc[2] += f32::from(p[2]) * opacity;
                    acc[3] += stored * share;
                    acc[4] += opacity;
                }
            } else {
                tall.iter_mut()
                    .zip(line)
                    .for_each(|(acc, v)| *acc += f32::from(*v) * share);
            }
        }
        for (out, (first, shares)) in out.chunks_exact_mut(bytes).zip(&columns) {
            let mut acc = [0f32; 5];
            for (sums_here, share) in tall[first * sums..].chunks_exact(sums).zip(shares) {
                acc.iter_mut()
                    .zip(sums_here)
                    .for_each(|(a, v)| *a += v * share);
            }
            if alpha {
                let opacity = acc[4];
                let colour = |sum: f32| {
                    if opacity == 0.0 {
                        0
                    } else {
                        channel(sum / opacity, 255.0)
                    }
                };
                let stored = channel(acc[3], 127.0);
                out.copy_from_slice(&[
                    colour(acc[0]),
                    colour(acc[1]),
                    colour(acc[2]),
                    255 - ((stored << 1) + (stored >> 6)),
                ]);
            } else {
                out.copy_from_slice(&[
                    channel(acc[0], 255.0),
                    channel(acc[1], 255.0),
                    channel(acc[2], 255.0),
                ]);
            }
        }
    };
    if shared_out {
        scaled
            .par_chunks_mut(width * bytes)
            .zip(&rows)
            .for_each(scale_row);
    } else {
        scaled
            .chunks_mut(width * bytes)
            .zip(&rows)
            .for_each(scale_row);
    }
    scaled
}

/// Draws one size as the adapter does: a frame filled with the background colour (transparent for a
/// source with an alpha channel when transparency is kept), then the scaled picture copied over its
/// rectangle. The picture replaces the frame's pixels; a source with an alpha channel keeps it.
pub fn render(source: &Source, g: Geometry, paint: Paint) -> Result<Frame, Stop> {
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
    let (src_width, src_height) = (
        size(i64::from(source.width))?,
        size(i64::from(source.height))?,
    );
    let scaled = area_resize(
        &source.pixels,
        src_width,
        src_height,
        source.alpha,
        dst_width,
        dst_height,
    );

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
        Kind::Jpeg => encode_jpeg(frame, quality).map_err(|e| failed(format!("jpeg: {e}"))),
        Kind::Png => encode_png(frame).map_err(|e| failed(format!("png: {e}"))),
    }
}

/// A JPEG as the JPEG library writes it for the adapter: the library's standard quantization tables
/// scaled by the quality, its own colour conversion and 2x2 chroma averaging, and its standard
/// progressive scan sequence with the Huffman tables that go with it. None of the encoder's own
/// size-tuning is used. The library reports an error by unwinding, which the caller catches.
fn encode_jpeg(frame: &Frame, quality: u8) -> io::Result<Vec<u8>> {
    let mut compress = mozjpeg::Compress::new(mozjpeg::ColorSpace::JCS_RGB);
    compress.set_fastest_defaults();
    compress.set_size(frame.width, frame.height);
    compress.set_quality(f32::from(quality));
    compress.set_chroma_sampling_pixel_sizes((2, 2), (2, 2));
    compress.set_progressive_mode();
    let mut started = compress.start_compress(Vec::new())?;
    started.write_scanlines(&frame.pixels)?;
    started.finish()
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

/// The temporary name of a target while it is written: `.<target name>.<process id>-<number>.tmp`.
/// The caller relies on this form to remove what a stopped run left behind.
fn temp_name(target_name: &str, process: u32, sequence: u64) -> String {
    format!(".{target_name}.{process}-{sequence}.tmp")
}

/// Writes under a temporary name in the target's folder, then renames, so a reader never sees a
/// partial file. The mode is 0664 less the umask. The folder must exist.
pub fn write_atomic(target: &Path, bytes: &[u8]) -> io::Result<()> {
    let (Some(dir), Some(name)) = (target.parent(), target.file_name()) else {
        return Err(io::Error::other("target has no folder or name"));
    };
    let sequence = TEMP_SEQUENCE.fetch_add(1, Ordering::Relaxed);
    let temp = dir.join(temp_name(
        &name.to_string_lossy(),
        std::process::id(),
        sequence,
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
    fn the_temporary_name_has_the_form_the_caller_cleans_up() {
        assert_eq!(temp_name("a b.jpg", 4711, 3), ".a b.jpg.4711-3.tmp");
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

    #[test]
    fn a_whole_number_ratio_averages_each_block_and_rounds_half_up() {
        // 4x2 -> 2x1: blocks (0,1,1,1) -> 0.75 -> 1 and (10,20,30,41) -> 25.25 -> 25, per channel.
        let src = [
            0, 0, 0, 1, 1, 1, 10, 10, 10, 20, 20, 20, 1, 1, 1, 1, 1, 1, 30, 30, 30, 41, 41, 41,
        ];
        assert_eq!(area_resize(&src, 4, 2, false, 2, 1), [1, 1, 1, 25, 25, 25]);
        // 2 -> 1 with a mean of exactly x.5 goes up.
        assert_eq!(
            area_resize(&[0, 0, 0, 1, 1, 1], 2, 1, false, 1, 1),
            [1, 1, 1]
        );
    }

    #[test]
    fn a_fractional_ratio_counts_a_source_pixel_by_the_part_covered() {
        // 3 -> 2: the first output covers pixel 0 and half of pixel 1, the second the other half and pixel 2.
        let src = [0, 0, 0, 90, 90, 90, 180, 180, 180];
        assert_eq!(
            area_resize(&src, 3, 1, false, 2, 1),
            [30, 30, 30, 150, 150, 150]
        );
        // The same down a column.
        assert_eq!(
            area_resize(&src, 1, 3, false, 1, 2),
            [30, 30, 30, 150, 150, 150]
        );
        // 5 -> 2: 2.5 source pixels each.
        let src = [10, 0, 0, 20, 0, 0, 30, 0, 0, 40, 0, 0, 50, 0, 0];
        assert_eq!(area_resize(&src, 5, 1, false, 2, 1), [18, 0, 0, 42, 0, 0]);
    }

    #[test]
    fn enlarging_repeats_pixels_and_blends_only_where_an_output_pixel_spans_two() {
        let src = [0, 0, 0, 100, 100, 100];
        assert_eq!(
            area_resize(&src, 2, 1, false, 4, 1),
            [0, 0, 0, 0, 0, 0, 100, 100, 100, 100, 100, 100]
        );
        assert_eq!(
            area_resize(&src, 2, 1, false, 3, 1),
            [0, 0, 0, 50, 50, 50, 100, 100, 100]
        );
        assert_eq!(
            area_resize(&[7, 8, 9], 1, 1, false, 3, 2),
            [7, 8, 9].repeat(6)
        );
    }

    #[test]
    fn the_same_size_is_a_copy() {
        let src: Vec<u8> = (0..=255).cycle().take(7 * 5 * 3).collect();
        assert_eq!(area_resize(&src, 7, 5, false, 7, 5), src);
    }

    #[test]
    fn colours_are_weighted_by_opacity_and_alpha_is_averaged_in_seven_bits() {
        // Opaque red next to fully transparent blue: the colour is all red, the alpha half.
        // Stored alpha 0 and 127 average to 63.5, stored as 64, written back as 255 - 129.
        let src = [255, 0, 0, 255, 0, 0, 255, 0];
        assert_eq!(area_resize(&src, 2, 1, true, 1, 1), [255, 0, 0, 126]);
        // Two opaque pixels average plainly.
        assert_eq!(
            area_resize(&[100, 0, 0, 255, 200, 0, 0, 255], 2, 1, true, 1, 1),
            [150, 0, 0, 255]
        );
        // Opacity 3:1 pulls the colour toward the more opaque pixel: (0 * 127 + 200 * 42) / 169 = 49.7.
        // Alpha 255 is stored as 0, alpha 85 as 85; the mean 42.5 is stored as 43 and written back as 169.
        assert_eq!(
            area_resize(&[0, 0, 0, 255, 200, 0, 0, 85], 2, 1, true, 1, 1),
            [50, 0, 0, 169]
        );
    }

    #[test]
    fn a_fully_transparent_area_comes_out_black_also_at_the_same_size() {
        assert_eq!(
            area_resize(&[9, 9, 9, 0, 80, 80, 80, 1], 2, 1, true, 1, 1),
            [0, 0, 0, 0]
        );
        assert_eq!(
            area_resize(&[9, 9, 9, 0, 80, 80, 80, 255], 2, 1, true, 2, 1),
            [0, 0, 0, 0, 80, 80, 80, 255]
        );
    }
}
