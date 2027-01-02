//! The bundled PHP: runs Lou Desktop's PHP commands (php/desktop.php) and the local server of a site window.

use std::net::{TcpListener, TcpStream};
use std::path::{Path, PathBuf};
use std::process::{Child, Command, Stdio};
use std::time::{Duration, Instant};

use serde_json::Value;

#[cfg(windows)]
use std::os::windows::process::CommandExt;
#[cfg(windows)]
const CREATE_NO_WINDOW: u32 = 0x0800_0000;

/// Where the PHP binary, Lou core and our PHP scripts are.
#[derive(Clone, Debug)]
pub struct Php {
    pub binary: PathBuf,
    pub scripts: PathBuf,
    pub core: PathBuf,
    /// where newer signed Lou releases are downloaded to (php/src/CoreUpdates.php); empty: bundled Lou only
    pub updates: PathBuf,
    /// the app's data folder (the fallback for secrets where the OS has no keychain lives there)
    pub data: PathBuf,
}

/// A path without Windows' verbatim prefix: `\\?\C:\x` → `C:\x`, `\\?\UNC\server\share` → `\\server\share`.
/// Rust's canonicalize and Tauri's resource folder can hand out verbatim paths, and PHP can't open them, so every
/// path given to PHP goes through here. Other paths stay as they are.
pub fn plain(p: PathBuf) -> PathBuf {
    let s = p.to_string_lossy();
    if let Some(rest) = s.strip_prefix(r"\\?\UNC\") {
        PathBuf::from(format!(r"\\{rest}"))
    } else if let Some(rest) = s.strip_prefix(r"\\?\") {
        if rest.as_bytes().get(1) == Some(&b':') {
            PathBuf::from(rest)
        } else {
            p
        }
    } else {
        p
    }
}

impl Php {
    /// The sidecar binary sits next to the app's executable; php/ and lou/ are bundled resources.
    pub fn locate(resource_dir: &Path) -> Result<Self, String> {
        let exe = plain(std::env::current_exe().map_err(|e| e.to_string())?);
        let resource_dir = plain(resource_dir.to_path_buf());
        let resource_dir = resource_dir.as_path();
        let dir = exe.parent().ok_or("no executable folder")?;
        let name = if cfg!(windows) { "lou-php.exe" } else { "lou-php" };
        let binary = dir.join(name);
        if !binary.is_file() {
            return Err(format!("The bundled PHP is missing ({}).", binary.display()));
        }
        Ok(Php { binary, scripts: resource_dir.join("php-scripts"), core: resource_dir.join("lou"), updates: PathBuf::new(), data: PathBuf::new() })
    }

    pub(crate) fn command(&self) -> Command {
        let mut c = Command::new(&self.binary);
        // no php.ini of the user's system: the same settings everywhere. (Debug builds keep it, so a system PHP
        // with shared extensions can stand in for the static one during development.)
        #[cfg(not(debug_assertions))]
        c.arg("-n");
        c.args(["-d", "memory_limit=512M", "-d", "max_execution_time=0", "-d", "upload_max_filesize=256M"])
            .args(["-d", "post_max_size=260M", "-d", "display_errors=0", "-d", "log_errors=1", "-d", "opcache.enable_cli=1"])
            .env("LOU_DESKTOP_CORE", &self.core)
            .stdin(Stdio::null());
        if !self.updates.as_os_str().is_empty() {
            c.env("LOU_DESKTOP_UPDATES", &self.updates);
        }
        if !self.data.as_os_str().is_empty() {
            c.env("LOU_DESKTOP_DATA", &self.data);
        }
        #[cfg(windows)]
        c.creation_flags(CREATE_NO_WINDOW);
        c
    }

    /// Run `php desktop.php <args>` and return its JSON answer, or the error message it gives.
    pub fn run(&self, args: &[&std::ffi::OsStr]) -> Result<Value, String> {
        let out = self
            .command()
            .arg(self.scripts.join("desktop.php"))
            .args(args)
            .stdout(Stdio::piped())
            .stderr(Stdio::piped())
            .output()
            .map_err(|e| format!("Cannot start PHP: {e}"))?;
        // PHP's own warnings, which nobody would see otherwise
        let warnings = String::from_utf8_lossy(&out.stderr);
        if !warnings.trim().is_empty() {
            crate::log::line("php", &format!("{}: {warnings}", args.first().map(|a| a.to_string_lossy()).unwrap_or_default()));
        }
        let text = String::from_utf8_lossy(&out.stdout);
        let line = text.lines().last().unwrap_or("");
        match serde_json::from_str::<Value>(line) {
            Ok(v) if v["ok"].as_bool() == Some(true) => Ok(v),
            Ok(v) => Err(v["error"].as_str().unwrap_or("Something went wrong.").to_string()),
            Err(_) => Err(format!(
                "PHP gave no answer. {}{}",
                text.trim(),
                warnings.trim()
            )),
        }
    }

    /// Start the local server of one site window on 127.0.0.1 and wait until it answers.
    /// `secrets`: "<broker port> <token>" for this site's secrets (secrets.rs), if the broker runs.
    /// `mcp_key`: what `lou-desktop mcp` shows to pass assistants' calls to this window (mcp.rs).
    pub fn serve(&self, work: &Path, key: &str, view_key: &str, mcp_key: &str, secrets: Option<&str>) -> Result<(Child, u16, u128), String> {
        let started = Instant::now();
        let port = free_port()?;
        let docroot = work.join("var").join("desktop-docroot");
        std::fs::create_dir_all(&docroot).map_err(|e| e.to_string())?;
        // the server logs every request; it goes to a file, which also explains a failed start
        let log_path = work.join("var").join("desktop-server.log");
        // (the one of the last opening stays as .1: after a crash, that is the one to read)
        let _ = std::fs::rename(&log_path, log_path.with_extension("log.1"));
        let log = std::fs::File::create(&log_path).map_err(|e| e.to_string())?;
        let mut c = self.command();
        c.arg("-S")
            .arg(format!("127.0.0.1:{port}"))
            .arg("-t")
            .arg(&docroot)
            .arg(self.scripts.join("router.php"))
            .current_dir(work)
            .env("LOU_DESKTOP_SITE", work)
            .env("LOU_DESKTOP_KEY", key)
            .env("LOU_DESKTOP_VIEW_KEY", view_key)
            .env("LOU_DESKTOP_MCP_KEY", mcp_key)
            .env("LOU_DESKTOP_PORT", port.to_string())
            .stdout(Stdio::null())
            .stderr(Stdio::from(log));
        if let Some(s) = secrets {
            c.env("LOU_DESKTOP_SECRETS", s);
        }
        // macOS and Linux: a few workers, so a running publish doesn't block the editor (Windows has one)
        #[cfg(not(windows))]
        c.env("PHP_CLI_SERVER_WORKERS", "4");
        let mut child = c.spawn().map_err(|e| format!("Cannot start the local server: {e}"))?;
        let deadline = Instant::now() + Duration::from_secs(15);
        while Instant::now() < deadline {
            if TcpStream::connect_timeout(&format!("127.0.0.1:{port}").parse().unwrap(), Duration::from_millis(200)).is_ok() {
                return Ok((child, port, started.elapsed().as_millis()));
            }
            if let Ok(Some(status)) = child.try_wait() {
                let err = std::fs::read_to_string(&log_path).unwrap_or_default();
                return Err(format!("The local server stopped ({status}). {}", err.trim()));
            }
            std::thread::sleep(Duration::from_millis(25));
        }
        let _ = child.kill();
        Err("The local server did not start in 15 seconds.".into())
    }
}

/// A free port on 127.0.0.1, chosen by the OS.
fn free_port() -> Result<u16, String> {
    let l = TcpListener::bind("127.0.0.1:0").map_err(|e| e.to_string())?;
    Ok(l.local_addr().map_err(|e| e.to_string())?.port())
}

/// 32 random bytes as hex: the per-launch key of a site window.
pub fn new_key() -> String {
    let mut b = [0u8; 32];
    getrandom::getrandom(&mut b).expect("random bytes");
    b.iter().map(|x| format!("{x:02x}")).collect()
}

#[cfg(test)]
mod tests {
    use super::plain;
    use std::path::PathBuf;

    #[test]
    fn plain_drops_the_verbatim_prefix() {
        assert_eq!(plain(PathBuf::from(r"\\?\C:\Programs\Lou Desktop\lou")), PathBuf::from(r"C:\Programs\Lou Desktop\lou"));
        assert_eq!(plain(PathBuf::from(r"\\?\UNC\server\share\site.lou")), PathBuf::from(r"\\server\share\site.lou"));
        assert_eq!(plain(PathBuf::from(r"\\?\Volume{abc}\x")), PathBuf::from(r"\\?\Volume{abc}\x"));
        assert_eq!(plain(PathBuf::from("/home/me/site.lou")), PathBuf::from("/home/me/site.lou"));
    }
}
