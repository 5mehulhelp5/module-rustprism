//! The job list read from stdin and the per-copy results written to stdout.

use std::collections::BTreeMap;

use serde::{Deserialize, Serialize};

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
    /// Not converted on purpose: this kind of picture is left as it is.
    Refused,
    /// Tried and not written.
    Failed,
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

/// Why a copy is not made: `(status, reason)`.
pub type Stop = (Status, String);

pub fn refused(reason: &str) -> Stop {
    (Status::Refused, reason.to_owned())
}

pub fn failed(reason: impl Into<String>) -> Stop {
    (Status::Failed, reason.into())
}
