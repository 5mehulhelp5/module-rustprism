//! Writing a copy: that the target is not the original, and how the file is written in one step.

use std::fs;
use std::io::{self, Write};
use std::os::unix::fs::{MetadataExt, OpenOptionsExt};
use std::path::{Path, PathBuf};
use std::sync::atomic::{AtomicU64, Ordering};

/// A path with the links in its folder followed, and its own name left as it is.
fn entry(path: &Path) -> Option<PathBuf> {
    Some(
        fs::canonicalize(path.parent()?)
            .ok()?
            .join(path.file_name()?),
    )
}

/// Whether writing `target` would replace the original: the two name the same folder entry, the
/// target is the entry a link at `source` leads to, or the file at the target (a link there is not
/// followed, as when it is written) is the original itself under another name. What cannot be
/// looked up is not the same file; reading or writing says what is wrong with it.
pub fn is_source(source: &Path, target: &Path) -> bool {
    let Some(target_entry) = entry(target) else {
        return false;
    };
    let same_entry = entry(source).is_some_and(|source| source == target_entry);
    let link_end = fs::canonicalize(source).is_ok_and(|source| source == target_entry);
    let same_file = match (fs::metadata(source), fs::symlink_metadata(target)) {
        (Ok(source), Ok(target)) => (source.dev(), source.ino()) == (target.dev(), target.ino()),
        _ => false,
    };
    same_entry || link_end || same_file
}

static TEMP_SEQUENCE: AtomicU64 = AtomicU64::new(0);

/// The temporary name of a target while it is written: `.<target name>.<process id>-<number>.tmp`.
/// The caller relies on this form to remove what a stopped run left behind.
fn temp_name(target_name: &str, process: u32, sequence: u64) -> String {
    format!(".{target_name}.{process}-{sequence}.tmp")
}

/// Writes under a temporary name in the target's folder, then renames, so a reader never sees a
/// partial file. The mode is 0664 less the umask. The folder must exist. Nothing is synced to the
/// disk: a copy is a cache the caller can build again from its original, and a sync per file would
/// slow every run to guard against a power cut.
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
