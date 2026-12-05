//! Reading an original: what its header says, what is refused, its decoded pixels, and how a file
//! is written in one step.

use std::fs;
use std::io::{self, Cursor, Write};
use std::os::unix::fs::OpenOptionsExt;
use std::path::Path;
use std::sync::atomic::{AtomicU64, Ordering};

use image::{DynamicImage, ImageDecoder, ImageFormat, ImageReader};

use crate::job::{Stop, failed, refused};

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
    /// A PNG of sixteen bits a sample: it is decoded at that depth and then reduced to eight.
    pub deep: bool,
}

impl Header {
    pub fn pixels(&self) -> u64 {
        u64::from(self.width) * u64::from(self.height)
    }

    /// The most memory decoding takes, in bytes, on top of the file itself: the decoded pixels (three
    /// bytes each, four with an alpha channel), for a progressive JPEG the library's coefficients (at
    /// most three components of two bytes per pixel), for a greyscale PNG the copy it is widened
    /// from (one byte per pixel, two with an alpha channel), and for a sixteen-bit PNG the pixels at
    /// that depth (six bytes each, eight with an alpha channel).
    pub fn decode_bytes(&self) -> u64 {
        let per_pixel = match (self.kind, self.progressive || self.deep, self.alpha) {
            (Kind::Jpeg, false, _) => 3,
            (Kind::Jpeg, true, _) => 3 + 6,
            (Kind::Png, false, false) => 3 + 1,
            (Kind::Png, false, true) => 4 + 2,
            (Kind::Png, true, false) => 3 + 6,
            (Kind::Png, true, true) => 4 + 8,
        };
        self.pixels().saturating_mul(per_pixel)
    }
}

/// A decoded original: 8-bit RGB, or RGBA when the file has an alpha channel.
pub struct Source {
    pub width: u32,
    pub height: u32,
    pub alpha: bool,
    pub pixels: Vec<u8>,
}

/// The file type from the content; the name plays no part.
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

/// Refuses every JPEG this decoder is not known to read faithfully: anything but 8-bit baseline or
/// progressive with one or three components, RGB stored without a colour transform, and a file
/// without its end marker (a damaged file). Returns the width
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

/// Reads the header of a PNG. Every kind the format knows is decoded: greyscale, colour and palette,
/// at any bit depth, with an alpha channel or with transparency named for a colour or for palette
/// entries (which is decoded into an alpha channel). Returns the width and height of the header,
/// whether the decoded picture has an alpha channel, and whether it has sixteen bits a sample.
fn check_png(bytes: &[u8]) -> Result<(u32, u32, bool, bool), Stop> {
    let damaged = || failed("png header unreadable");
    if bytes.get(12..16) != Some(b"IHDR".as_slice()) {
        return Err(damaged());
    }
    let (depth, colour) = (
        *bytes.get(24).ok_or_else(damaged)?,
        *bytes.get(25).ok_or_else(damaged)?,
    );
    let known = match colour {
        0 => matches!(depth, 1 | 2 | 4 | 8 | 16),
        3 => matches!(depth, 1 | 2 | 4 | 8),
        2 | 4 | 6 => matches!(depth, 8 | 16),
        _ => false,
    };
    if !known {
        return Err(damaged());
    }
    let (mut at, mut transparency) = (8, false);
    while let Some(head) = bytes.get(at..at + 8) {
        let len = u32::from_be_bytes([head[0], head[1], head[2], head[3]]) as usize;
        match &head[4..8] {
            b"IDAT" => break,
            name => {
                transparency |= name == b"tRNS";
                at = at.saturating_add(len).saturating_add(12);
            }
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
    let alpha = transparency || matches!(colour, 4 | 6);
    Ok((width, height, alpha, depth == 16))
}

/// Reads a file's header and refuses what is not decoded here. Nothing is decoded and no memory is
/// taken for pixels, so the caller can weigh the picture's size before it decodes.
pub fn inspect(bytes: &[u8]) -> Result<Header, Stop> {
    let kind = sniff(bytes).ok_or_else(|| refused("unsupported_format"))?;
    let (width, height, alpha, progressive, deep) = match kind {
        Kind::Jpeg => {
            let (width, height, progressive) = check_jpeg(bytes)?;
            (width, height, false, progressive, false)
        }
        Kind::Png => {
            let (width, height, alpha, deep) = check_png(bytes)?;
            (width, height, alpha, false, deep)
        }
    };
    Ok(Header {
        kind,
        width,
        height,
        alpha,
        progressive,
        deep,
    })
}

/// Decodes an original once; the caller has weighed `header` (from `inspect`) against its limits.
/// Orientation tags and colour profiles are left unapplied (the caller refuses the pictures that
/// need them). A JPEG is read by the libjpeg family with its default settings, into RGB. A PNG is
/// expanded to eight bits a sample of RGB, or of RGBA when the file has an alpha channel or names
/// transparency: palette entries become their colours, low depths are widened and sixteen bits are
/// reduced; the alpha values are the file's own. A decoder that finds another size than the header gave
/// stops before it takes memory for the pixels.
pub fn decode(bytes: &[u8], header: &Header) -> Result<Source, Stop> {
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
            if decoded.color().has_alpha() != alpha {
                return Err(failed("decode: unexpected pixel format"));
            }
            if alpha {
                decoded.into_rgba8().into_raw()
            } else {
                decoded.into_rgb8().into_raw()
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

    #[test]
    fn the_temporary_name_has_the_form_the_caller_cleans_up() {
        assert_eq!(temp_name("a b.jpg", 4711, 3), ".a b.jpg.4711-3.tmp");
    }
}
