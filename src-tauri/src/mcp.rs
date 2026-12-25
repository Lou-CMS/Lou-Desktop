//! Assistants (MCP): `lou-desktop mcp` and connecting Claude Desktop.
//!
//! An assistant app (Claude Desktop, or any app that starts local MCP servers) runs `lou-desktop mcp`. That process
//! opens no window: it starts the bundled PHP with `desktop.php mcp` on the same stdin/stdout, which speaks MCP and
//! passes each tool call to the site window in front (php/src/Mcp/Stdio.php). It finds the open sites in
//! <app data>/open-sites.json, which the app keeps up to date (lib.rs, write_open_sites).

use std::path::{Path, PathBuf};
use std::process::Stdio;

use serde_json::{json, Value};

use crate::php::{self, Php};

/// The name Lou Desktop has in assistant apps' server lists.
pub const SERVER_NAME: &str = "lou-desktop";

/// The open sites, in the app's data folder (php/src/Mcp/OpenSites.php has the format).
pub const OPEN_SITES: &str = "open-sites.json";

/// `lou-desktop mcp`: runs until the assistant app closes stdin. Returns the exit code.
pub fn serve(info: &tauri::PackageInfo, identifier: &str) -> i32 {
    let started = (|| -> Result<i32, String> {
        let res = php::plain(tauri::utils::platform::resource_dir(info, &tauri::Env::default()).map_err(|e| e.to_string())?);
        let data = data_dir(identifier).ok_or("No data folder for this user.")?;
        let php = crate::php_at(res, data)?;
        let status = php.stdio_command(&["mcp"]).stdin(Stdio::inherit()).stdout(Stdio::inherit()).stderr(Stdio::inherit()).status();
        Ok(status.map_err(|e| format!("Cannot start PHP: {e}"))?.code().unwrap_or(1))
    })();
    match started {
        Ok(code) => code,
        Err(e) => {
            // assistant apps show a server's stderr in their logs
            eprintln!("lou-desktop mcp: {e}");
            1
        }
    }
}

/// The app's data folder, as Tauri's app_data_dir() has it, without a running app.
pub fn data_dir(identifier: &str) -> Option<PathBuf> {
    dirs::data_dir().map(|d| php::plain(d.join(identifier)))
}

impl Php {
    /// `php desktop.php <args>` with stdin/stdout left to the caller.
    pub fn stdio_command(&self, args: &[&str]) -> std::process::Command {
        let mut c = self.command();
        c.arg(self.scripts.join("desktop.php")).args(args);
        c
    }
}

// ---------------------------------------------------------------- Claude Desktop

/// Claude Desktop's settings file (claude_desktop_config.json) on this computer, if Claude Desktop is installed.
/// Windows: the Microsoft Store version keeps it in its own package folder.
pub fn claude_config() -> Option<PathBuf> {
    #[cfg(windows)]
    if let Some(local) = dirs::data_local_dir() {
        if let Ok(entries) = std::fs::read_dir(local.join("Packages")) {
            for e in entries.flatten() {
                let dir = e.path().join("LocalCache").join("Roaming").join("Claude");
                if e.file_name().to_string_lossy().starts_with("Claude_") && dir.is_dir() {
                    return Some(dir.join("claude_desktop_config.json"));
                }
            }
        }
    }
    let dir = dirs::config_dir()?.join("Claude");
    dir.is_dir().then(|| dir.join("claude_desktop_config.json"))
}

/// The server entry for Lou Desktop: this program with `mcp`.
pub fn server_entry(exe: &Path) -> Value {
    json!({ "command": exe.to_string_lossy(), "args": ["mcp"] })
}

/// Whether a settings file already starts this program as an MCP server.
pub fn connected(config: &str, exe: &Path) -> bool {
    serde_json::from_str::<Value>(config).is_ok_and(|v| v["mcpServers"][SERVER_NAME] == server_entry(exe))
}

/// The settings file with Lou Desktop added (or its old entry replaced). Everything else in it stays as it was.
/// A file that isn't valid JSON is refused rather than replaced: it holds the person's other servers.
pub fn with_server(config: Option<&str>, exe: &Path) -> Result<String, String> {
    let mut v: Value = match config.map(str::trim) {
        None | Some("") => json!({}),
        Some(text) => serde_json::from_str(text).map_err(|e| format!("Claude Desktop's settings file can't be read ({e}). Fix it or remove it, then try again."))?,
    };
    let root = v.as_object_mut().ok_or("Claude Desktop's settings file isn't a JSON object.")?;
    let servers = root.entry("mcpServers").or_insert_with(|| json!({}));
    servers.as_object_mut().ok_or("mcpServers in Claude Desktop's settings isn't a JSON object.")?.insert(SERVER_NAME.into(), server_entry(exe));
    Ok(serde_json::to_string_pretty(&v).map_err(|e| e.to_string())? + "\n")
}

/// Add Lou Desktop to Claude Desktop's settings file. The old file is kept next to it (….bak).
pub fn connect_claude(file: &Path, exe: &Path) -> Result<(), String> {
    let old = std::fs::read_to_string(file).ok();
    let new = with_server(old.as_deref(), exe)?;
    if let Some(old) = &old {
        std::fs::write(file.with_extension("json.bak"), old).map_err(|e| format!("Cannot keep a copy of Claude Desktop's settings: {e}"))?;
    }
    let tmp = file.with_extension("json.lou-desktop-tmp");
    std::fs::write(&tmp, new).map_err(|e| format!("Cannot write Claude Desktop's settings: {e}"))?;
    std::fs::rename(&tmp, file).map_err(|e| format!("Cannot write Claude Desktop's settings: {e}"))
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn claude_settings_keep_other_servers() {
        let exe = Path::new("/Applications/Lou Desktop.app/Contents/MacOS/lou-desktop");
        let old = r#"{"globalShortcut": "Ctrl+Space", "mcpServers": {"files": {"command": "npx", "args": ["x"]}, "lou-desktop": {"command": "/old/path", "args": ["mcp"]}}}"#;
        let new = with_server(Some(old), exe).unwrap();
        let v: Value = serde_json::from_str(&new).unwrap();
        assert_eq!(v["globalShortcut"], "Ctrl+Space");
        assert_eq!(v["mcpServers"]["files"]["command"], "npx");
        assert_eq!(v["mcpServers"]["lou-desktop"]["command"], exe.to_string_lossy().as_ref());
        assert_eq!(v["mcpServers"]["lou-desktop"]["args"][0], "mcp");
        // the person's own order stays
        assert!(new.find("globalShortcut").unwrap() < new.find("mcpServers").unwrap());
        assert!(connected(&new, exe) && !connected(old, exe));
        assert!(with_server(None, exe).unwrap().contains("lou-desktop"));
        assert!(with_server(Some("  "), exe).is_ok());
        assert!(with_server(Some("{ not json"), exe).is_err());
        assert!(with_server(Some(r#"{"mcpServers": []}"#), exe).is_err());
    }
}
