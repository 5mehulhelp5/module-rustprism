//! AVIF and WebP copies of an original: what is refused, the size of the copy, and the encoders.

use std::io::Read;
use std::path::Path;

use rgb::FromSlice;

use crate::job::{ConvertJob, Stop, failed, refused};
use crate::source::{self, Header, Kind, Source};
use crate::target;

#[derive(Clone, Copy, PartialEq, Eq, Debug)]
pub enum Format {
    Avif,
    Webp,
}

/// The AVIF encoder's speed, 1 (slowest, smallest) to 10.
const AVIF_SPEED: u8 = 6;

/// A WebP cannot be larger than this a side.
const WEBP_MAX_SIDE: u32 = 16_383;

/// One job with its defaults filled in and its values checked.
#[derive(Clone, Copy, PartialEq, Debug)]
pub struct Plan {
    pub format: Format,
    pub quality: f32,
    pub alpha_quality: f32,
    /// The copy is kept only when it is at least this many percent smaller than the original file.
    pub min_saving_percent: u64,
}

fn within(value: Option<i64>, default: u8, range: std::ops::RangeInclusive<u8>) -> Option<u8> {
    match value {
        None => Some(default),
        Some(value) => u8::try_from(value).ok().filter(|v| range.contains(v)),
    }
}

impl ConvertJob {
    /// Checks that need no pixels, and the defaults: WebP quality 80, AVIF quality 65. The alpha
    /// channel of an AVIF has the colour quality; a WebP stores its alpha channel exactly.
    pub fn plan(&self) -> Result<Plan, Stop> {
        if let Some(name) = self.unknown.keys().next() {
            return Err(refused(&format!("unknown_field:{name}")));
        }
        if !self.source.starts_with('/') || !self.target.starts_with('/') {
            return Err(refused("path_not_absolute"));
        }
        let format = match self.format.as_str() {
            "avif" => Format::Avif,
            "webp" => Format::Webp,
            _ => return Err(refused("unsupported_target_format")),
        };
        let quality = |value, default| {
            within(value, default, 1..=100).ok_or_else(|| refused("quality_out_of_range"))
        };
        let colour = quality(
            self.quality,
            match format {
                Format::Avif => 65,
                Format::Webp => 80,
            },
        )?;
        let alpha = match format {
            Format::Avif => colour,
            Format::Webp => 100,
        };
        let min_saving = within(self.min_saving_percent, 10, 0..=99)
            .ok_or_else(|| refused("min_saving_out_of_range"))?;
        Ok(Plan {
            format,
            quality: f32::from(colour),
            alpha_quality: f32::from(alpha),
            min_saving_percent: u64::from(min_saving),
        })
    }
}

impl Plan {
    /// Refuses a picture whose copy the format cannot hold, by its header.
    pub fn admit(&self, header: &Header) -> Result<(), Stop> {
        if self.format == Format::Webp && header.width.max(header.height) > WEBP_MAX_SIDE {
            return Err(refused("output_too_large"));
        }
        Ok(())
    }

    /// The most memory encoding takes, in bytes, on top of the decoded pixels. Measured as the peak
    /// memory of whole runs, per pixel and less the decoded pixels, on pictures of 0.25 to 24 million
    /// pixels: 20 to 27 bytes for an AVIF (26 to 34 with an alpha channel) and 6 to 8 for a WebP (27
    /// to 30 with an alpha channel, which is stored exactly); the smaller the picture, the more per
    /// pixel. The values here are the largest with a margin. A picture of pure noise, which no
    /// photograph comes near, measured 37 and 22 (41 and 37 with an alpha channel).
    pub fn encode_bytes(&self, header: &Header) -> u64 {
        let per_pixel = match (self.format, header.alpha) {
            (Format::Avif, false) => 29,
            (Format::Avif, true) => 36,
            (Format::Webp, false) => 10,
            (Format::Webp, true) => 32,
        };
        header.pixels().saturating_mul(per_pixel)
    }

    /// Whether a copy of `bytes_out` bytes saves enough against an original of `bytes_in`.
    pub fn saves_enough(&self, bytes_in: u64, bytes_out: u64) -> bool {
        u128::from(bytes_out) * 100
            <= u128::from(bytes_in) * u128::from(100 - self.min_saving_percent)
    }
}

fn be16(bytes: &[u8], at: usize) -> Option<u16> {
    Some(u16::from_be_bytes(
        bytes.get(at..at.checked_add(2)?)?.try_into().ok()?,
    ))
}

fn be32(bytes: &[u8], at: usize) -> Option<u32> {
    Some(u32::from_be_bytes(
        bytes.get(at..at.checked_add(4)?)?.try_into().ok()?,
    ))
}

/// A WebP, or an AVIF picture or sequence, by its content.
fn is_modern(bytes: &[u8]) -> bool {
    let webp = bytes.starts_with(b"RIFF") && bytes.get(8..12) == Some(b"WEBP".as_slice());
    let avif = bytes.get(4..8) == Some(b"ftyp".as_slice())
        && matches!(bytes.get(8..12), Some(b"avif" | b"avis"));
    webp || avif
}

/// What a file says about its picture besides the pixels, as far as a browser acts on it.
#[derive(Default)]
struct Tags<'a> {
    /// More than one frame.
    animated: bool,
    /// An embedded colour profile; `Some(None)` when there is one that cannot be read.
    profile: Option<Option<Vec<u8>>>,
    /// The Exif block, from its byte order mark on.
    exif: Option<&'a [u8]>,
    /// A PNG's statement that it is sRGB.
    srgb: bool,
    /// A PNG's gamma, times 100,000.
    gamma: Option<u32>,
    /// A PNG's white point and primaries (x and y of white, red, green, blue), times 100,000.
    primaries: Option<[u32; 8]>,
    /// A PNG's statement, by code points, of a colour space other than sRGB.
    other_coding: bool,
}

/// A colour profile larger than this is not looked at: the picture is refused.
const MAX_PROFILE_BYTES: u64 = 4 << 20;

/// The tags of a JPEG whose structure `source::inspect` has accepted: the segments before the first scan.
fn jpeg_tags(bytes: &[u8]) -> Tags<'_> {
    let mut tags = Tags::default();
    let mut parts: Vec<(u8, &[u8])> = Vec::new();
    let mut at = 2;
    while bytes.get(at) == Some(&0xFF) {
        let Some(&marker) = bytes.get(at + 1) else {
            break;
        };
        match marker {
            0xFF => at += 1,
            0x01 | 0xD0..=0xD8 => at += 2,
            0xD9 | 0xDA => break,
            _ => {
                let Some(len) = be16(bytes, at + 2).map(usize::from) else {
                    break;
                };
                let Some(segment) = bytes.get(at + 4..at + 2 + len) else {
                    break;
                };
                if marker == 0xE1 && tags.exif.is_none() {
                    tags.exif = segment.strip_prefix(b"Exif\0\0");
                } else if marker == 0xE2
                    && let Some(part) = segment.strip_prefix(b"ICC_PROFILE\0")
                    && let Some((number, part)) = part.split_first()
                {
                    parts.push((*number, part.get(1..).unwrap_or_default()));
                }
                at += 2 + len;
            }
        }
    }
    if !parts.is_empty() {
        parts.sort_by_key(|(number, _)| *number);
        tags.profile = Some(Some(
            parts.iter().flat_map(|(_, part)| *part).copied().collect(),
        ));
    }
    tags
}

/// The code points of sRGB in a PNG: the primaries of BT.709, the sRGB tone curve, RGB, full range.
const SRGB_CODING: [u8; 4] = [1, 13, 0, 1];

/// The tags of a PNG: the chunks before the picture data, and an Exif block wherever it stands (it
/// may follow the picture data; the chunks about colour and animation may not).
fn png_tags(bytes: &[u8]) -> Tags<'_> {
    let mut tags = Tags::default();
    let (mut at, mut data_seen) = (8, false);
    while let (Some(len), Some(name)) = (be32(bytes, at), bytes.get(at + 4..at + 8)) {
        let len = len as usize;
        let Some(body) = bytes.get(at + 8..(at + 8).saturating_add(len)) else {
            break;
        };
        data_seen |= name == b"IDAT";
        match name {
            b"IEND" => break,
            b"eXIf" => tags.exif = Some(body),
            _ if data_seen => {}
            b"acTL" => tags.animated = true,
            b"cICP" => tags.other_coding = *body != SRGB_CODING,
            b"sRGB" => tags.srgb = true,
            b"gAMA" => tags.gamma = be32(body, 0),
            b"cHRM" => {
                let mut values = [0; 8];
                let read = (0..8).all(|i| be32(body, i * 4).map(|v| values[i] = v).is_some());
                tags.primaries = read.then_some(values);
            }
            b"iCCP" => {
                // A name, a zero byte, the packing method, then the profile packed with zlib.
                let packed = body
                    .iter()
                    .position(|b| *b == 0)
                    .and_then(|end| body.get(end + 2..));
                tags.profile = Some(packed.and_then(|packed| {
                    let mut profile = Vec::new();
                    flate2::read::ZlibDecoder::new(packed)
                        .take(MAX_PROFILE_BYTES + 1)
                        .read_to_end(&mut profile)
                        .ok()
                        .map(|_| profile)
                }));
            }
            _ => {}
        }
        at = at.saturating_add(len).saturating_add(12);
    }
    tags
}

/// The orientation an Exif block asks viewers for, when it names one: the entry counts only as one
/// short value (type 3), as browsers read it. The value of an entry of another type or count is
/// laid out differently, and browsers show such a picture unturned.
fn orientation(exif: &[u8]) -> Option<u16> {
    let little = match exif.get(..2)? {
        b"II" => true,
        b"MM" => false,
        _ => return None,
    };
    let short = |at: usize| {
        let bytes: [u8; 2] = exif.get(at..at.checked_add(2)?)?.try_into().ok()?;
        Some(if little {
            u16::from_le_bytes(bytes)
        } else {
            u16::from_be_bytes(bytes)
        })
    };
    let long = |at: usize| {
        let bytes: [u8; 4] = exif.get(at..at.checked_add(4)?)?.try_into().ok()?;
        Some(if little {
            u32::from_le_bytes(bytes)
        } else {
            u32::from_be_bytes(bytes)
        })
    };
    let directory = long(4)? as usize;
    let entries = usize::from(short(directory)?);
    (0..entries)
        .map(|entry| directory + 2 + entry * 12)
        .find(|at| short(*at) == Some(0x0112))
        .filter(|at| short(at + 2) == Some(3) && long(at + 4) == Some(1))
        .and_then(|at| short(at + 8))
}

/// The tone curve of sRGB.
fn srgb_curve(x: f64) -> f64 {
    if x <= 0.04045 {
        x / 12.92
    } else {
        ((x + 0.055) / 1.055).powf(2.4)
    }
}

/// A profile's tone curve tag at `x` (0 to 1); `None` for a tag this does not read.
#[allow(
    clippy::cast_precision_loss,
    clippy::cast_possible_truncation,
    clippy::cast_sign_loss
)]
fn curve_at(tag: &[u8], x: f64) -> Option<f64> {
    match tag.get(..4)? {
        b"curv" => match be32(tag, 8)? as usize {
            0 => Some(x),
            1 => Some(x.powf(f64::from(be16(tag, 12)?) / 256.0)),
            points => {
                let point = |i: usize| Some(f64::from(be16(tag, 12 + 2 * i)?) / 65535.0);
                let position = x * (points - 1) as f64;
                let below = (position.floor() as usize).min(points - 1);
                let (low, high) = (point(below)?, point((below + 1).min(points - 1))?);
                Some(low + (high - low) * (position - below as f64))
            }
        },
        b"para" => {
            let value = |i: usize| {
                let bytes: [u8; 4] = tag.get(12 + 4 * i..16 + 4 * i)?.try_into().ok()?;
                Some(f64::from(i32::from_be_bytes(bytes)) / 65536.0)
            };
            let gamma = value(0)?;
            Some(match be16(tag, 8)? {
                0 => x.powf(gamma),
                1 => {
                    let (a, b) = (value(1)?, value(2)?);
                    if x >= -b / a {
                        (a * x + b).powf(gamma)
                    } else {
                        0.0
                    }
                }
                2 => {
                    let (a, b, c) = (value(1)?, value(2)?, value(3)?);
                    if x >= -b / a {
                        (a * x + b).powf(gamma) + c
                    } else {
                        c
                    }
                }
                3 => {
                    let (a, b, c, d) = (value(1)?, value(2)?, value(3)?, value(4)?);
                    if x >= d {
                        (a * x + b).powf(gamma)
                    } else {
                        c * x
                    }
                }
                4 => {
                    let (a, b, c, d) = (value(1)?, value(2)?, value(3)?, value(4)?);
                    let (e, f) = (value(5)?, value(6)?);
                    if x >= d {
                        (a * x + b).powf(gamma) + e
                    } else {
                        c * x + f
                    }
                }
                _ => return None,
            })
        }
        _ => None,
    }
}

/// The colorants of sRGB as profiles store them (adapted to the profile white), by tag.
const SRGB_COLORANTS: [(&[u8; 4], [f64; 3]); 3] = [
    (b"rXYZ", [0.4361, 0.2225, 0.0139]),
    (b"gXYZ", [0.3851, 0.7169, 0.0971]),
    (b"bXYZ", [0.1431, 0.0606, 0.7141]),
];

/// Whether a colour profile describes sRGB: a matrix profile for RGB data with the colorants of sRGB
/// (each within 0.005) and its tone curve (within 0.004 at a fifth, a half and four fifths), or a
/// greyscale profile with that curve. Any other profile, and one that cannot be read, does not.
fn is_srgb(profile: &[u8]) -> bool {
    let tag = |name: &[u8; 4]| {
        let count = be32(profile, 128)? as usize;
        (0..count.min(256))
            .map(|i| 132 + i * 12)
            .find(|at| profile.get(*at..*at + 4) == Some(name.as_slice()))
            .and_then(|at| {
                let (from, len) = (
                    be32(profile, at + 4)? as usize,
                    be32(profile, at + 8)? as usize,
                );
                profile.get(from..from.checked_add(len)?)
            })
    };
    let curve = |name: &[u8; 4]| {
        tag(name).is_some_and(|tag| {
            [0.2, 0.5, 0.8]
                .iter()
                .all(|x| curve_at(tag, *x).is_some_and(|y| (y - srgb_curve(*x)).abs() <= 0.004))
        })
    };
    let colorant = |name: &[u8; 4], wanted: &[f64; 3]| {
        tag(name).is_some_and(|tag| {
            tag.starts_with(b"XYZ ")
                && wanted.iter().enumerate().all(|(i, wanted)| {
                    let stored: Option<[u8; 4]> = tag
                        .get(8 + 4 * i..12 + 4 * i)
                        .and_then(|b| b.try_into().ok());
                    stored.is_some_and(|b| {
                        (f64::from(i32::from_be_bytes(b)) / 65536.0 - wanted).abs() <= 0.005
                    })
                })
        })
    };
    match profile.get(16..20) {
        Some(b"RGB ") => {
            SRGB_COLORANTS
                .iter()
                .all(|(name, wanted)| colorant(name, wanted))
                && [b"rTRC", b"gTRC", b"bTRC"].into_iter().all(curve)
        }
        Some(b"GRAY") => curve(b"kTRC"),
        _ => false,
    }
}

/// The white point and primaries of sRGB as a PNG states them.
const SRGB_PRIMARIES: [u32; 8] = [
    31_270, 32_900, 64_000, 33_000, 30_000, 60_000, 15_000, 6_000,
];

/// Whether the picture's colours are sRGB as a browser would take them: no statement at all, an sRGB
/// profile, or for a PNG without a profile its own statement, or else a gamma of 0.45455 (within
/// 0.005) and the primaries of sRGB (within 0.01) where it names them. A PNG that names another
/// colour space by code points is not sRGB, whatever else it carries.
fn colours_are_srgb(tags: &Tags) -> bool {
    if tags.other_coding {
        return false;
    }
    match &tags.profile {
        Some(Some(profile)) => {
            u64::try_from(profile.len()).is_ok_and(|len| len <= MAX_PROFILE_BYTES)
                && is_srgb(profile)
        }
        Some(None) => false,
        None => {
            tags.srgb
                || (tags.gamma.is_none_or(|gamma| gamma.abs_diff(45_455) <= 500)
                    && tags.primaries.is_none_or(|primaries| {
                        primaries
                            .iter()
                            .zip(SRGB_PRIMARIES)
                            .all(|(got, wanted)| got.abs_diff(wanted) <= 1000)
                    }))
        }
    }
}

/// Reads a file's header and refuses what is not converted: a WebP or AVIF, everything that is not
/// decoded here, more than one frame, a picture that viewers turn (the copy would lose the instruction),
/// and colours that are not sRGB (the copy carries no profile, so they would shift). Nothing is
/// decoded.
pub fn inspect(bytes: &[u8]) -> Result<Header, Stop> {
    if is_modern(bytes) {
        return Err(refused("already_modern_format"));
    }
    let header = source::inspect(bytes)?;
    let tags = match header.kind {
        Kind::Jpeg => jpeg_tags(bytes),
        Kind::Png => png_tags(bytes),
    };
    if tags.animated {
        return Err(refused("animated"));
    }
    if tags
        .exif
        .and_then(orientation)
        .is_some_and(|turn| (2..=8).contains(&turn))
    {
        return Err(refused("orientation"));
    }
    if !colours_are_srgb(&tags) {
        return Err(refused("colour_profile"));
    }
    Ok(header)
}

/// The file bytes of a copy: 8-bit RGB, or RGBA when `alpha`, rows top to bottom.
fn encode(
    plan: &Plan,
    pixels: &[u8],
    width: u32,
    height: u32,
    alpha: bool,
) -> Result<Vec<u8>, Stop> {
    match plan.format {
        Format::Avif => {
            // Eight bits deep, and one thread: the jobs run side by side, not the encoder's parts.
            let encoder = ravif::Encoder::new()
                .with_quality(plan.quality)
                .with_alpha_quality(plan.alpha_quality)
                .with_speed(AVIF_SPEED)
                .with_bit_depth(ravif::BitDepth::Eight)
                .with_num_threads(Some(1));
            let (width, height) = (width as usize, height as usize);
            let encoded = if alpha {
                encoder.encode_rgba(ravif::Img::new(pixels.as_rgba(), width, height))
            } else {
                encoder.encode_rgb(ravif::Img::new(pixels.as_rgb(), width, height))
            };
            Ok(encoded.map_err(|e| failed(format!("avif: {e}")))?.avif_file)
        }
        Format::Webp => {
            let mut config = webp::WebPConfig::new().map_err(|()| failed("webp: settings"))?;
            config.lossless = 0;
            config.quality = plan.quality;
            config.method = 4;
            config.alpha_compression = 1;
            // The library takes whole numbers here; the plan holds 1 to 100.
            #[allow(clippy::cast_possible_truncation)]
            {
                config.alpha_quality = plan.alpha_quality as i32;
            }
            let encoder = if alpha {
                webp::Encoder::from_rgba(pixels, width, height)
            } else {
                webp::Encoder::from_rgb(pixels, width, height)
            };
            let encoded = encoder
                .encode_advanced(&config)
                .map_err(|e| failed(format!("webp: {e:?}")))?;
            Ok(encoded.to_vec())
        }
    }
}

/// What converting one original gave.
#[derive(Clone, Copy, PartialEq, Eq, Debug)]
pub struct Done {
    /// False when the copy was not smaller by the wanted share: nothing was written then.
    pub written: bool,
    pub bytes_in: u64,
    pub bytes_out: u64,
    pub width: u32,
    pub height: u32,
}

/// Encodes a decoded original of `bytes_in` file bytes at its own size and writes the copy when it
/// is small enough. Everything runs in the calling thread.
pub fn convert(plan: &Plan, source: &Source, bytes_in: u64, target: &Path) -> Result<Done, Stop> {
    let (width, height) = (source.width, source.height);
    let bytes = encode(plan, &source.pixels, width, height, source.alpha)?;
    if bytes.is_empty() {
        return Err(failed("encode: no data"));
    }
    let bytes_out = u64::try_from(bytes.len()).unwrap_or(u64::MAX);
    let written = plan.saves_enough(bytes_in, bytes_out);
    if written {
        target::write_atomic(target, &bytes).map_err(|e| failed(format!("write: {e}")))?;
    }
    Ok(Done {
        written,
        bytes_in,
        bytes_out,
        width,
        height,
    })
}

#[cfg(test)]
mod tests {
    use super::*;

    fn plan(json: &str) -> Result<Plan, Stop> {
        match serde_json::from_str::<ConvertJob>(json) {
            Ok(job) => job.plan(),
            Err(e) => unreachable!("test job must parse: {e}"),
        }
    }

    #[test]
    fn each_format_has_its_defaults() {
        let avif = plan(r#"{"source":"/s.jpg","target":"/t.avif","format":"avif"}"#);
        assert_eq!(
            avif,
            Ok(Plan {
                format: Format::Avif,
                quality: 65.0,
                alpha_quality: 65.0,
                min_saving_percent: 10,
            })
        );
        let webp = plan(r#"{"source":"/s.jpg","target":"/t.webp","format":"webp"}"#);
        assert_eq!(
            webp,
            Ok(Plan {
                format: Format::Webp,
                quality: 80.0,
                alpha_quality: 100.0,
                min_saving_percent: 10,
            })
        );
        let named = plan(r#"{"source":"/s","target":"/t","format":"avif","quality":50}"#);
        assert_eq!(named.map(|p| p.alpha_quality), Ok(50.0));
    }

    #[test]
    fn a_copy_is_kept_from_exactly_the_wanted_share_on() {
        let saving = |percent| Plan {
            format: Format::Webp,
            quality: 80.0,
            alpha_quality: 100.0,
            min_saving_percent: percent,
        };
        assert!(saving(10).saves_enough(1000, 900));
        assert!(!saving(10).saves_enough(1000, 901));
        assert!(saving(0).saves_enough(1000, 1000));
        assert!(!saving(0).saves_enough(1000, 1001));
        assert!(saving(99).saves_enough(1000, 10));
        assert!(!saving(99).saves_enough(1000, 11));
        assert!(!saving(10).saves_enough(0, 1));
        assert!(!saving(10).saves_enough(u64::MAX, u64::MAX));
    }

    #[test]
    fn the_orientation_is_read_in_either_byte_order() {
        let big = b"MM\0*\0\0\0\x08\0\x02\x01\x0F\0\x02\0\0\0\x01\0\0\0\0\x01\x12\0\x03\0\0\0\x01\0\x06\0\0";
        assert_eq!(orientation(big), Some(6));
        let little = b"II*\0\x08\0\0\0\x01\0\x12\x01\x03\0\x01\0\0\0\x03\0\0\0";
        assert_eq!(orientation(little), Some(3));
        let without = b"II*\0\x08\0\0\0\x01\0\x0F\x01\x02\0\x01\0\0\0\0\0\0\0";
        assert_eq!(orientation(without), None);
        // An entry that is not one short value is no orientation: a long, two shorts, four bytes.
        let long = b"II*\0\x08\0\0\0\x01\0\x12\x01\x04\0\x01\0\0\0\x06\0\0\0";
        assert_eq!(orientation(long), None);
        let two = b"II*\0\x08\0\0\0\x01\0\x12\x01\x03\0\x02\0\0\0\x06\0\x06\0";
        assert_eq!(orientation(two), None);
        let bytes = b"MM\0*\0\0\0\x08\0\x01\x01\x12\0\x01\0\0\0\x04\0\x06\0\0";
        assert_eq!(orientation(bytes), None);
        assert_eq!(orientation(b"II*\0\xFF\xFF\xFF\xFF"), None);
        assert_eq!(orientation(b"MM\0*\0\0\0\x08\0\x09"), None);
        assert_eq!(orientation(b""), None);
    }

    fn fixed(value: f64) -> [u8; 4] {
        #[allow(clippy::cast_possible_truncation)]
        ((value * 65536.0).round() as i32).to_be_bytes()
    }

    fn parametric(kind: u8, values: &[f64]) -> Vec<u8> {
        let mut tag = vec![b'p', b'a', b'r', b'a', 0, 0, 0, 0, 0, kind, 0, 0];
        values
            .iter()
            .for_each(|v| tag.extend_from_slice(&fixed(*v)));
        tag
    }

    fn close(got: Option<f64>, wanted: f64) -> bool {
        got.is_some_and(|got| (got - wanted).abs() < 0.0005)
    }

    #[test]
    fn every_kind_of_tone_curve_is_followed() {
        assert!(close(curve_at(b"curv\0\0\0\0\0\0\0\0", 0.3), 0.3));
        assert!(close(curve_at(b"curv\0\0\0\0\0\0\0\x01\x02\0", 0.5), 0.25));
        let table = b"curv\0\0\0\0\0\0\0\x03\0\0\x40\0\xFF\xFF";
        assert!(close(curve_at(table, 0.25), 0.125));
        assert!(close(curve_at(table, 0.75), 0.625));
        assert!(close(curve_at(table, 1.0), 1.0));
        assert_eq!(curve_at(b"curv\0\0\0\0\0\0\0\x03\0\0", 0.9), None);
        assert!(close(curve_at(&parametric(0, &[2.0]), 0.5), 0.25));
        assert!(close(
            curve_at(&parametric(1, &[2.0, 1.0, -0.25]), 0.75),
            0.25
        ));
        assert!(close(
            curve_at(&parametric(1, &[2.0, 1.0, -0.25]), 0.1),
            0.0
        ));
        assert!(close(
            curve_at(&parametric(2, &[2.0, 1.0, -0.25, 0.1]), 0.75),
            0.35
        ));
        assert!(close(
            curve_at(&parametric(2, &[2.0, 1.0, -0.25, 0.1]), 0.1),
            0.1
        ));
        let srgb = [2.4, 1.0 / 1.055, 0.055 / 1.055, 1.0 / 12.92, 0.04045];
        for x in [0.01, 0.04, 0.2, 0.5, 0.8, 1.0] {
            assert!(
                close(curve_at(&parametric(3, &srgb), x), srgb_curve(x)),
                "{x}"
            );
        }
        let lifted = [2.0, 1.0, 0.0, 0.5, 0.5, 0.25, 0.125];
        assert!(close(curve_at(&parametric(4, &lifted), 0.6), 0.61));
        assert!(close(curve_at(&parametric(4, &lifted), 0.2), 0.225));
        assert_eq!(curve_at(&parametric(5, &lifted), 0.5), None);
        assert_eq!(curve_at(&parametric(3, &[2.4]), 0.5), None);
        assert_eq!(curve_at(b"mft2\0\0\0\0", 0.5), None);
    }

    /// A profile with the given colour space and tags.
    fn profile(space: &[u8; 4], tags: &[(&[u8; 4], Vec<u8>)]) -> Vec<u8> {
        let mut out = vec![0u8; 128];
        out[16..20].copy_from_slice(space);
        let count = u32::try_from(tags.len()).unwrap_or(0);
        out.extend_from_slice(&count.to_be_bytes());
        let mut at = 132 + tags.len() * 12;
        for (name, body) in tags {
            out.extend_from_slice(*name);
            out.extend_from_slice(&u32::try_from(at).unwrap_or(0).to_be_bytes());
            out.extend_from_slice(&u32::try_from(body.len()).unwrap_or(0).to_be_bytes());
            at += body.len();
        }
        tags.iter()
            .for_each(|(_, body)| out.extend_from_slice(body));
        out
    }

    fn colorant(xyz: [f64; 3]) -> Vec<u8> {
        let mut tag = b"XYZ \0\0\0\0".to_vec();
        xyz.iter().for_each(|v| tag.extend_from_slice(&fixed(*v)));
        tag
    }

    #[test]
    fn only_the_colorants_and_curve_of_srgb_make_a_profile_srgb() {
        let srgb = parametric(3, &[2.4, 1.0 / 1.055, 0.055 / 1.055, 1.0 / 12.92, 0.04045]);
        let rgb = |red: [f64; 3], curve: &[u8]| {
            profile(
                b"RGB ",
                &[
                    (b"rXYZ", colorant(red)),
                    (b"gXYZ", colorant([0.3851, 0.7169, 0.0971])),
                    (b"bXYZ", colorant([0.1431, 0.0606, 0.7141])),
                    (b"rTRC", curve.to_vec()),
                    (b"gTRC", curve.to_vec()),
                    (b"bTRC", curve.to_vec()),
                ],
            )
        };
        assert!(is_srgb(&rgb([0.4361, 0.2225, 0.0139], &srgb)));
        assert!(is_srgb(&rgb([0.4360, 0.2225, 0.0139], &srgb)));
        assert!(!is_srgb(&rgb([0.5151, 0.2412, -0.0011], &srgb)));
        assert!(!is_srgb(&rgb(
            [0.4361, 0.2225, 0.0139],
            &parametric(0, &[2.2])
        )));
        assert!(!is_srgb(&rgb(
            [0.4361, 0.2225, 0.0139],
            &parametric(0, &[1.8])
        )));
        let mut cut = rgb([0.4361, 0.2225, 0.0139], &srgb);
        cut.truncate(cut.len() - 30);
        assert!(!is_srgb(&cut));
        assert!(is_srgb(&profile(b"GRAY", &[(b"kTRC", srgb.clone())])));
        assert!(!is_srgb(&profile(
            b"GRAY",
            &[(b"kTRC", parametric(0, &[1.0]))]
        )));
        assert!(!is_srgb(&profile(b"CMYK", &[(b"kTRC", srgb)])));
        assert!(!is_srgb(b""));
    }

    fn chunk(name: &[u8; 4], body: &[u8]) -> Vec<u8> {
        let mut out = u32::try_from(body.len())
            .unwrap_or(0)
            .to_be_bytes()
            .to_vec();
        out.extend_from_slice(name);
        out.extend_from_slice(body);
        // The checksum, which the tags are read without.
        out.extend_from_slice(&[0; 4]);
        out
    }

    #[test]
    fn of_the_chunks_behind_the_picture_data_of_a_png_only_exif_counts() {
        let exif = b"II*\0\x08\0\0\0\x01\0\x12\x01\x03\0\x01\0\0\0\x06\0\0\0";
        let mut png = b"\x89PNG\r\n\x1a\n".to_vec();
        png.extend(chunk(b"IHDR", &[0; 13]));
        png.extend(chunk(b"IDAT", &[0; 40]));
        png.extend(chunk(b"IDAT", &[0; 7]));
        png.extend(chunk(b"acTL", &[0; 8]));
        png.extend(chunk(b"cICP", &[9, 16, 0, 1]));
        png.extend(chunk(b"gAMA", &[0, 1, 0, 0]));
        png.extend(chunk(b"eXIf", exif));
        png.extend(chunk(b"IEND", &[]));
        // Nothing behind the end chunk is a chunk of the picture.
        png.extend(chunk(b"acTL", &[0; 8]));
        let tags = png_tags(&png);
        assert_eq!(tags.exif.and_then(orientation), Some(6));
        assert!(!tags.animated && !tags.other_coding && tags.gamma.is_none());

        let mut early = png[..33].to_vec();
        early.extend(chunk(b"cICP", &[9, 16, 0, 1]));
        early.extend(chunk(b"acTL", &[0; 8]));
        early.extend_from_slice(&png[33..]);
        let tags = png_tags(&early);
        assert!(tags.animated && tags.other_coding);
        // A picture data chunk that claims more bytes than the file has ends the reading.
        let mut cut = png[..33].to_vec();
        cut.extend_from_slice(&[0xFF, 0xFF, 0xFF, 0xFF]);
        cut.extend_from_slice(b"IDAT");
        assert!(png_tags(&cut).exif.is_none());
    }

    #[test]
    fn a_copy_wider_than_webp_allows_is_refused_by_the_header() {
        let header = |width, height| Header {
            kind: Kind::Png,
            width,
            height,
            alpha: false,
            progressive: false,
            deep: false,
        };
        let plan = |format| Plan {
            format,
            quality: 80.0,
            alpha_quality: 100.0,
            min_saving_percent: 10,
        };
        let too_large = Err(refused("output_too_large"));
        assert_eq!(plan(Format::Webp).admit(&header(16_383, 16_383)), Ok(()));
        assert_eq!(plan(Format::Webp).admit(&header(16_384, 1)), too_large);
        assert_eq!(plan(Format::Webp).admit(&header(1, 16_384)), too_large);
        assert_eq!(plan(Format::Avif).admit(&header(16_384, 16_384)), Ok(()));
    }

    #[test]
    fn webp_and_avif_are_known_by_their_content() {
        assert!(is_modern(b"RIFF\x10\0\0\0WEBPVP8 "));
        assert!(is_modern(b"\0\0\0\x1cftypavif\0\0\0\0"));
        assert!(is_modern(b"\0\0\0\x1cftypavis\0\0\0\0"));
        assert!(!is_modern(b"RIFF\x10\0\0\0WAVEfmt "));
        assert!(!is_modern(b"\0\0\0\x1cftypheic\0\0\0\0"));
        assert!(!is_modern(b"\xFF\xD8\xFF"));
        assert!(!is_modern(b""));
    }
}
