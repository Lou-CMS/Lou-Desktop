//! Lou Desktop's own log, for finding out what went wrong: <app data>/lou-desktop.log, one line per event, also written
//! by the PHP side (php/src/AppLog.php). Help → Show log file opens its folder, so a person can send it along.
//! It never holds page contents or passwords, the person's own folder is written as ~, and it stays on this computer.

use std::io::Write;
use std::path::{Path, PathBuf};
use std::sync::{Mutex, OnceLock};
use std::time::{SystemTime, UNIX_EPOCH};

pub const FILE: &str = "lou-desktop.log";
const MAX_BYTES: u64 = 1024 * 1024;
/// lou-desktop.log.1 (the newest) to .3; with the log itself about 4 MB at most
const OLD_FILES: u32 = 3;
const MAX_LINE: usize = 2000;

static DATA: OnceLock<PathBuf> = OnceLock::new();

/// Names the log's folder and logs panics too. Until then (and in `lou-desktop mcp`) nothing is written.
pub fn init(data: PathBuf) {
    let _ = DATA.set(data);
    let before = std::panic::take_hook();
    std::panic::set_hook(Box::new(move |info| {
        line("crash", &info.to_string());
        before(info);
    }));
}

/// The first line of a run.
pub fn start(version: &str, channel: &str) {
    line("start", &format!("Lou Desktop {version} ({channel}), {} {}", std::env::consts::OS, std::env::consts::ARCH));
}

pub fn file() -> Option<PathBuf> {
    DATA.get().map(|d| d.join(FILE))
}

pub fn line(kind: &str, text: &str) {
    if let Some(f) = file() {
        static ONE: Mutex<()> = Mutex::new(());
        let _one = ONE.lock();
        rotate(&f, MAX_BYTES);
        append(&f, kind, text);
    }
}

/// A log that has reached `max` bytes becomes .1, .1 becomes .2 and so on, and the oldest goes. When Windows refuses
/// (a background publish has the file open just now), the next line tries again; then nothing is moved or lost.
fn rotate(file: &Path, max: u64) {
    if !std::fs::metadata(file).is_ok_and(|m| m.len() >= max) {
        return;
    }
    let old = |n: u32| file.with_extension(format!("log.{n}"));
    let aside = file.with_extension("log.0");
    if std::fs::rename(file, &aside).is_err() {
        return;
    }
    for n in (1..OLD_FILES).rev() {
        let _ = std::fs::rename(old(n), old(n + 1));
    }
    let _ = std::fs::rename(&aside, old(1));
}

fn append(file: &Path, kind: &str, text: &str) {
    if let Some(dir) = file.parent() {
        let _ = std::fs::create_dir_all(dir);
    }
    let text = clean(text, dirs::home_dir().as_deref());
    let secs = SystemTime::now().duration_since(UNIX_EPOCH).map(|d| d.as_secs()).unwrap_or(0);
    if let Ok(mut f) = std::fs::OpenOptions::new().create(true).append(true).open(file) {
        // one write, so lines of the app and of PHP don't mix
        let _ = f.write_all(format!("{} {kind}: {text}\n", utc(secs)).as_bytes());
    }
}

/// One line without the person's folder name and without anything that looks like a key or a password in an address.
fn clean(text: &str, home: Option<&Path>) -> String {
    let mut t = text.split(['\r', '\n']).map(str::trim).filter(|l| !l.is_empty()).collect::<Vec<_>>().join(" | ");
    if let Some(home) = home.map(|h| h.to_string_lossy().to_string()).filter(|h| h.len() > 3) {
        t = t.replace(&home, "~").replace(&home.replace('\\', "/"), "~");
    }
    let t = hide_keys(&hide_logins(&t));
    if t.chars().count() > MAX_LINE {
        t.chars().take(MAX_LINE).collect::<String>() + "…"
    } else {
        t
    }
}

/// https://name:password@host → https://[hidden]@host
fn hide_logins(text: &str) -> String {
    let mut out = String::new();
    let mut rest = text;
    while let Some(i) = rest.find("://") {
        let (before, after) = rest.split_at(i + 3);
        out.push_str(before);
        let end = after.find(|c: char| c.is_whitespace() || "/?#\"'".contains(c)).unwrap_or(after.len());
        rest = match after[..end].rfind('@') {
            Some(at) => {
                out.push_str("[hidden]");
                &after[at..]
            }
            None => after,
        };
    }
    out + rest
}

/// 32 or more letters, digits, _ and - in a row, with a digit among them: a token, a key or a hash.
fn hide_keys(text: &str) -> String {
    let mut out = String::new();
    let mut run = String::new();
    for c in text.chars().map(Some).chain([None]) {
        match c {
            Some(c) if c.is_ascii_alphanumeric() || c == '_' || c == '-' => run.push(c),
            _ => {
                let key = run.len() >= 32 && run.bytes().any(|b| b.is_ascii_digit());
                out.push_str(if key { "[hidden]" } else { &run });
                run.clear();
                out.extend(c);
            }
        }
    }
    out
}

/// Seconds since 1970 as 2027-01-01T22:51:56Z (days to a date: Howard Hinnant's civil_from_days).
fn utc(secs: u64) -> String {
    let (days, s) = (secs / 86_400 + 719_468, secs % 86_400);
    let (era, doe) = (days / 146_097, days % 146_097);
    let yoe = (doe - doe / 1460 + doe / 36_524 - doe / 146_096) / 365;
    let doy = doe - (365 * yoe + yoe / 4 - yoe / 100);
    let mp = (5 * doy + 2) / 153;
    let (day, month) = (doy - (153 * mp + 2) / 5 + 1, if mp < 10 { mp + 3 } else { mp - 9 });
    let year = yoe + era * 400 + u64::from(month <= 2);
    format!("{year:04}-{month:02}-{day:02}T{:02}:{:02}:{:02}Z", s / 3600, s / 60 % 60, s % 60)
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn times_are_utc_dates() {
        assert_eq!(utc(0), "1970-01-01T00:00:00Z");
        assert_eq!(utc(951_782_400), "2000-02-29T00:00:00Z");
        assert_eq!(utc(1_798_843_916), "2027-01-01T22:51:56Z");
    }

    #[test]
    fn lines_hold_no_home_folder_keys_or_logins() {
        let home = Path::new("/home/anna");
        assert_eq!(clean("Cannot open /home/anna/My site.lou\n  really\n", Some(home)), "Cannot open ~/My site.lou | really");
        assert_eq!(clean(r"C:\Users\Anna\a.lou and C:/Users/Anna/b.lou", Some(Path::new(r"C:\Users\Anna"))), r"~\a.lou and ~/b.lou");
        assert_eq!(clean("token ghp_0123456789abcdefghijABCDEFGHIJ012345 refused", None), "token [hidden] refused");
        assert_eq!(clean("sites/0123456789abcdef stays", None), "sites/0123456789abcdef stays");
        assert_eq!(clean("ftp://me:p@ss@example.com/x failed, see https://example.com/a@b", None), "ftp://[hidden]@example.com/x failed, see https://example.com/a@b");
        assert_eq!(clean(&"é".repeat(3000), None).chars().count(), MAX_LINE + 1);
    }

    #[test]
    fn a_full_log_moves_on_and_three_old_ones_stay() {
        let dir = std::env::temp_dir().join(format!("lou-desktop-rotate-{}", std::process::id()));
        let f = dir.join(FILE);
        for n in 1..=6 {
            rotate(&f, 10);
            append(&f, "n", &n.to_string());
        }
        let last = |name: &str| std::fs::read_to_string(dir.join(name)).unwrap().trim_end().chars().last().unwrap();
        let found: String = ["lou-desktop.log", "lou-desktop.log.1", "lou-desktop.log.2", "lou-desktop.log.3"].map(last).iter().collect();
        let files = std::fs::read_dir(&dir).unwrap().count();
        rotate(&f, 10_000);
        let stays = f.is_file();
        let _ = std::fs::remove_dir_all(&dir);
        assert_eq!((found.as_str(), files, stays), ("6543", 4, true));
    }

    #[test]
    fn events_are_added_line_by_line() {
        let dir = std::env::temp_dir().join(format!("lou-desktop-log-{}", std::process::id()));
        let f = dir.join(FILE);
        append(&f, "start", "one");
        append(&f, "error", "two\nlines");
        let text = std::fs::read_to_string(&f).unwrap();
        let _ = std::fs::remove_dir_all(&dir);
        let lines: Vec<&str> = text.lines().collect();
        assert_eq!(lines.len(), 2);
        assert!(lines[0].ends_with("Z start: one") && lines[1].ends_with("Z error: two | lines"));
    }
}
