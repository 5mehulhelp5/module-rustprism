//! The job list read from stdin and the per-size results written to stdout.

use std::collections::BTreeMap;

use serde::{Deserialize, Serialize};

#[derive(Deserialize)]
pub struct JobList {
    pub jobs: Vec<Job>,
}

/// One original and every size to draw from it.
#[derive(Deserialize)]
pub struct Job {
    pub source: String,
    pub sizes: Vec<Size>,
}

/// One target file with the rules the image adapter was given for it.
#[derive(Deserialize)]
pub struct Size {
    pub target: String,
    pub width: Option<i64>,
    pub height: Option<i64>,
    pub keep_aspect_ratio: bool,
    pub keep_frame: bool,
    pub keep_transparency: bool,
    pub constrain_only: bool,
    /// Frame colour; the adapter fills black when none is set.
    pub background: Option<[u8; 3]>,
    pub quality: Option<i64>,
    #[serde(default)]
    pub watermark: Option<serde_json::Value>,
    /// A rule this program does not know cannot be honoured, so the size is refused.
    #[serde(flatten)]
    pub unknown: BTreeMap<String, serde_json::Value>,
}

#[derive(Deserialize)]
pub struct ConvertList {
    pub jobs: Vec<ConvertJob>,
}

/// One copy of an original in another file type. Values left out take the defaults of the format.
#[derive(Deserialize)]
pub struct ConvertJob {
    pub source: String,
    pub target: String,
    /// `avif` or `webp`; kept as text so that an unknown one costs this job, not the list.
    pub format: String,
    pub quality: Option<i64>,
    pub alpha_quality: Option<i64>,
    /// The AVIF encoder's speed; a WebP is not affected.
    pub speed: Option<i64>,
    /// The copy is scaled down to this width; a narrower original keeps its size.
    pub width: Option<i64>,
    pub min_saving_percent: Option<i64>,
    /// A field this program does not know cannot be honoured, so the job is refused.
    #[serde(flatten)]
    pub unknown: BTreeMap<String, serde_json::Value>,
}

#[derive(Serialize, Clone, Copy, PartialEq, Eq, Debug)]
#[serde(rename_all = "lowercase")]
pub enum Status {
    Ok,
    /// Converted, and not written: the copy is not smaller than the original by the wanted share.
    #[serde(rename = "not_smaller")]
    NotSmaller,
    /// Not drawn on purpose: the caller's own image code must draw it.
    Refused,
    /// Tried and not written.
    Failed,
}

#[derive(Serialize, Debug)]
pub struct Outcome {
    pub source: String,
    pub target: String,
    pub status: Status,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub reason: Option<String>,
}

/// The result of one convert job. The sizes are there whenever the copy was encoded: the original
/// file's bytes, the copy's bytes, and the copy's width and height.
#[derive(Serialize, Debug)]
pub struct Converted {
    pub source: String,
    pub target: String,
    pub status: Status,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub reason: Option<String>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub bytes_in: Option<u64>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub bytes_out: Option<u64>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub width: Option<u32>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub height: Option<u32>,
}

#[derive(Serialize)]
pub struct Report<T> {
    pub version: &'static str,
    pub results: Vec<T>,
}

/// Why a size is not drawn: `(status, reason)`.
pub type Stop = (Status, String);

pub fn refused(reason: &str) -> Stop {
    (Status::Refused, reason.to_owned())
}

pub fn failed(reason: impl Into<String>) -> Stop {
    (Status::Failed, reason.into())
}

/// The JPEG quality the adapter would use: it passes none to the encoder when the value is empty,
/// and the encoder then uses 75. Below 24 the adapter's encoder cuts its quantization tables to one
/// byte per entry, which is not done here, so those are refused.
pub fn jpeg_quality(quality: Option<i64>) -> Result<u8, Stop> {
    match quality {
        None | Some(0) => Ok(75),
        Some(q @ 24..=100) => u8::try_from(q).map_err(|_| refused("quality_out_of_range")),
        Some(_) => Err(refused("quality_out_of_range")),
    }
}

impl Size {
    /// Checks that need no pixels. Anything the adapter would do differently is refused.
    pub fn precheck(&self) -> Result<(), Stop> {
        if let Some(name) = self.unknown.keys().next() {
            return Err(refused(&format!("unknown_field:{name}")));
        }
        if self.watermark.as_ref().is_some_and(|w| !w.is_null()) {
            return Err(refused("watermark"));
        }
        if self.width.is_none() || self.height.is_none() {
            return Err(refused("no_resize"));
        }
        if self.width.is_some_and(|w| w <= 0) || self.height.is_some_and(|h| h <= 0) {
            return Err(refused("invalid_dimensions"));
        }
        if !self.target.starts_with('/') {
            return Err(refused("path_not_absolute"));
        }
        jpeg_quality(self.quality).map(|_| ())
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    fn size(json: &str) -> Size {
        match serde_json::from_str(json) {
            Ok(size) => size,
            Err(e) => unreachable!("test size must parse: {e}"),
        }
    }

    const BASE: &str = r#""target":"/t/a.jpg","keep_aspect_ratio":true,"keep_frame":true,
        "keep_transparency":true,"constrain_only":true,"background":[255,255,255]"#;

    fn reason(json: &str) -> Option<String> {
        size(json).precheck().err().map(|(status, reason)| {
            assert_eq!(status, Status::Refused);
            reason
        })
    }

    #[test]
    fn a_plain_resize_passes() {
        assert_eq!(
            reason(&format!(
                r#"{{{BASE},"width":240,"height":300,"quality":80}}"#
            )),
            None
        );
    }

    #[test]
    fn a_missing_width_or_height_is_refused() {
        for dims in [
            r#""width":null,"height":300"#,
            r#""width":240,"height":null"#,
            r#""width":null,"height":null"#,
        ] {
            assert_eq!(
                reason(&format!(r#"{{{BASE},{dims},"quality":80}}"#)).as_deref(),
                Some("no_resize")
            );
        }
    }

    #[test]
    fn a_dimension_below_one_is_refused() {
        for dims in [r#""width":0,"height":300"#, r#""width":240,"height":-1"#] {
            assert_eq!(
                reason(&format!(r#"{{{BASE},{dims},"quality":80}}"#)).as_deref(),
                Some("invalid_dimensions")
            );
        }
    }

    #[test]
    fn a_watermark_is_refused() {
        let json =
            format!(r#"{{{BASE},"width":240,"height":300,"quality":80,"watermark":"logo.png"}}"#);
        assert_eq!(reason(&json).as_deref(), Some("watermark"));
        let json = format!(r#"{{{BASE},"width":240,"height":300,"quality":80,"watermark":null}}"#);
        assert_eq!(reason(&json), None);
    }

    #[test]
    fn an_unknown_rule_is_refused() {
        let json = format!(r#"{{{BASE},"width":240,"height":300,"quality":80,"rotate":90}}"#);
        assert_eq!(reason(&json).as_deref(), Some("unknown_field:rotate"));
    }

    #[test]
    fn a_relative_target_is_refused() {
        let json = r#"{"target":"a.jpg","width":1,"height":1,"keep_aspect_ratio":true,"keep_frame":true,
            "keep_transparency":true,"constrain_only":true,"background":null,"quality":80}"#;
        assert_eq!(reason(json).as_deref(), Some("path_not_absolute"));
    }

    #[test]
    fn quality_follows_the_adapter() {
        assert_eq!(jpeg_quality(None).ok(), Some(75));
        assert_eq!(jpeg_quality(Some(0)).ok(), Some(75));
        assert_eq!(jpeg_quality(Some(24)).ok(), Some(24));
        assert!(jpeg_quality(Some(23)).is_err());
        assert!(jpeg_quality(Some(1)).is_err());
        assert_eq!(jpeg_quality(Some(100)).ok(), Some(100));
        assert!(jpeg_quality(Some(101)).is_err());
        assert!(jpeg_quality(Some(-1)).is_err());
    }
}
