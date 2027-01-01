//! Lou Desktop: a thin shell around Lou's admin.
//!
//! The start window (ui/) lists recent sites. Each opened site gets its own window and its own PHP process:
//! the `.lou` file is unpacked into a working copy in the app's data folder, PHP serves the admin on
//! 127.0.0.1 with a per-launch key, and closing the window packs the working copy back into the file.
//! All CMS logic stays in PHP (php/ and Lou core in lou/).

mod log;
mod mcp;
mod php;
mod secrets;

use std::collections::HashMap;
use std::ffi::OsStr;
use std::path::{Path, PathBuf};
use std::process::Child;
use std::sync::atomic::{AtomicBool, Ordering};
use std::sync::{Arc, Mutex};
use std::time::Instant;

use serde_json::{json, Value};
use sha2::{Digest, Sha256};
use tauri::menu::{Menu, MenuItem, PredefinedMenuItem, Submenu};
use tauri::{AppHandle, DragDropEvent, Emitter, Manager, RunEvent, WebviewUrl, WebviewWindow, WebviewWindowBuilder, WindowEvent};
use tauri_plugin_dialog::{DialogExt, MessageDialogButtons, MessageDialogKind};
use tauri_plugin_updater::UpdaterExt;

use php::Php;

const START: &str = "start";
/// Window titles name the app's version, so a test build can't be mistaken for another.
fn app_title(app: &AppHandle) -> String {
    format!("Lou Desktop {}", app.package_info().version)
}

fn site_title(app: &AppHandle, name: &str) -> String {
    format!("{name} - {}", app_title(app))
}

/// Windows: while the admin page has the keyboard, WebView2 keeps keys from the window, so the menu's shortcuts never
/// fire. The page catches them instead and asks for a menu item by opening /_lou-desktop-menu/<id>, which the new-window
/// handler turns into the menu action (opening a window, unlike leaving the page, doesn't start "leave this page?").
const MENU_PATH: &str = "/_lou-desktop-menu/";
const MENU_KEYS: &[&str] = &["new", "open", "save", "save-as", "export", "close", "quit", "browser"];
#[cfg_attr(not(windows), allow(dead_code))]
const SHORTCUTS_JS: &str = r#"addEventListener('keydown', function (e) {
  if (!e.ctrlKey || e.altKey || e.metaKey || e.repeat) return;
  var k = e.key.toLowerCase();
  var id = e.shiftKey ? ({ b: 'browser', s: 'save-as' })[k] : ({ n: 'new', o: 'open', s: 'save', e: 'export', w: 'close', q: 'quit' })[k];
  if (!id) return;
  e.preventDefault();
  e.stopPropagation();
  window.open('/_lou-desktop-menu/' + id);
}, true);
// links that open a new tab (target=_blank, a middle click) go through window.open, which reaches the app's new-window
// handler on Windows; the webview's own handling of such clicks did nothing there
function newTab(e) {
  if (e.defaultPrevented || (e.type === 'click' && e.button !== 0) || (e.type === 'auxclick' && e.button !== 1)) return;
  var a = e.target.closest && e.target.closest('a[href]');
  if (!a || a.hasAttribute('download') || !/^https?:/.test(a.href)) return;
  if (e.type === 'click' && a.target !== '_blank' && !e.ctrlKey && !e.shiftKey) return;
  e.preventDefault();
  window.open(a.href);
}
addEventListener('click', newTab);
addEventListener('auxclick', newTab);"#;

/// "Are you sure?" in site windows. The dialog plugin replaces window.confirm with one that answers later (a promise,
/// which counts as yes), and without it macOS has none at all, so deleting, restoring and the like went ahead without
/// asking. This one says no at first and shows a dialog in the page; OK then repeats the click or the submit, which
/// gets a yes. The setter ignores the plugin's version, whichever script runs first.
const CONFIRM_JS: &str = include_str!("confirm.js");

/// Browse… buttons on Lou Desktop's own admin screens (the Publish targets' folder and zip fields) open the system's
/// file dialog: the page opens /_lou-desktop-pick/<folder|zip>/<field id>, the new-window handler shows the dialog and
/// writes the chosen path into that field. Site windows get no other way to reach the app.
const PICK_PATH: &str = "/_lou-desktop-pick/";
const PICK_JS: &str = r#"addEventListener('DOMContentLoaded', function () {
  document.querySelectorAll('button[data-desktop-pick][data-for]').forEach(function (b) {
    b.hidden = false;
    b.addEventListener('click', function () {
      window.open('/_lou-desktop-pick/' + b.dataset.desktopPick + '/' + encodeURIComponent(b.dataset.for));
    });
  });
});"#;

/// Forms that answer in a new window: the page sends them and goes to /_lou-desktop-open/<path>, which the navigation
/// handler stops and opens in the person's browser.
const OPEN_PATH: &str = "/_lou-desktop-open/";
const NEW_WINDOW_FORM_JS: &str = include_str!("new-window-form.js");

/// The address on the same local server that an OPEN_PATH request is for.
fn open_request(u: &tauri::Url) -> Option<tauri::Url> {
    let path = u.path().strip_prefix(OPEN_PATH)?;
    let mut to = u.clone();
    to.set_path(&format!("/{path}"));
    Some(to)
}

/// A Browse… request: the dialog's kind and the id of the field to fill (letters, digits, - and _ only).
fn pick_request(u: &tauri::Url) -> Option<(&str, &str)> {
    let (kind, field) = u.path().strip_prefix(PICK_PATH)?.split_once('/')?;
    let ok = !field.is_empty() && field.len() <= 64 && field.bytes().all(|b| b.is_ascii_alphanumeric() || b == b'-' || b == b'_');
    (matches!(kind, "folder" | "zip") && ok).then_some((kind, field))
}

/// Shows the dialog for a Browse… button (off the main thread) and puts the chosen path into the page's field.
fn pick_into(app: &AppHandle, label: &str, kind: &str, field: &str) {
    let Some(w) = app.get_webview_window(label) else { return };
    let (app, kind, field) = (app.clone(), kind.to_string(), field.to_string());
    std::thread::spawn(move || {
        let dialog = app.dialog().file().set_parent(&w);
        let picked = if kind == "zip" {
            dialog.set_title("Publish to this zip file").set_file_name("website.zip").add_filter("Zip file", &["zip"]).blocking_save_file()
        } else {
            dialog.set_title("Publish to this folder").blocking_pick_folder()
        };
        let Some(Ok(mut path)) = picked.map(|p| p.into_path()) else { return };
        if kind == "zip" && !path.extension().is_some_and(|e| e.eq_ignore_ascii_case("zip")) {
            path.set_extension("zip");
        }
        let path = php::plain(path);
        // both values as JSON strings: nothing from the path can become code
        let _ = w.eval(format!(
            "(function(){{var i=document.getElementById({});if(i){{i.value={};i.dispatchEvent(new Event('input',{{bubbles:true}}));i.focus();}}}})()",
            json!(field),
            json!(path.to_string_lossy())
        ));
    });
}

/// The menu item a page asked for with SHORTCUTS_JS, if this is such a request.
fn menu_request(u: &tauri::Url) -> Option<&'static str> {
    let id = u.path().strip_prefix(MENU_PATH)?;
    MENU_KEYS.iter().copied().find(|k| *k == id)
}

/// One open site window.
struct Site {
    file: PathBuf,
    work: PathBuf,
    server: Child,
    name: String,
    /// this window's token for the secrets broker
    secrets_token: Option<String>,
    /// the local site for the person's own browser (with the view key: the site, never the admin)
    browser_url: String,
    /// the admin's path on the window's server
    admin: String,
    /// for assistants (open-sites.json, mcp.rs): the site's id, its server's port and MCP key, when it was last in front
    id: String,
    port: u16,
    mcp_key: String,
    focused: u128,
}

/// The secrets broker (secrets.rs), when it could start.
struct Secrets(Option<Arc<secrets::Broker>>);

#[derive(Default)]
struct Sites {
    open: Mutex<HashMap<String, Site>>,
    next: Mutex<u32>,
    /// file or folder names of the sites being opened right now (the start window shows them)
    opening: Mutex<Vec<String>>,
    /// set while Quit saves every open site, so the final exit isn't stopped again
    quitting: AtomicBool,
}

fn php(app: &AppHandle) -> Result<Php, String> {
    php_at(php::plain(app.path().resource_dir().map_err(|e| e.to_string())?), data_dir(app))
}

/// The bundled PHP for the app's resource and data folders (also used by `lou-desktop mcp`, which has no app).
pub(crate) fn php_at(res: PathBuf, data: PathBuf) -> Result<Php, String> {
    let mut p = Php::locate(&res)?;
    // `cargo tauri dev`: resources aren't copied, use the repository's folders
    if !res.join("php-scripts").join("desktop.php").is_file() {
        let repo = Path::new(env!("CARGO_MANIFEST_DIR")).parent().unwrap().to_path_buf();
        p.scripts = repo.join("php");
        p.core = repo.join("lou");
    }
    // a newer Lou of the same line, downloaded and verified by "Check for updates", wins over the bundled one
    p.updates = data.join("lou-core");
    p.data = data;
    Ok(p)
}

fn data_dir(app: &AppHandle) -> PathBuf {
    php::plain(app.path().app_data_dir().expect("app data folder"))
}

/// The working copy of a site file: keyed by the file's full path, so the same file opens the same copy
/// (with its drafts, history and caches) next time.
fn work_dir(app: &AppHandle, file: &Path) -> PathBuf {
    let hash = Sha256::digest(file.to_string_lossy().as_bytes());
    let id: String = hash.iter().take(8).map(|b| format!("{b:02x}")).collect();
    data_dir(app).join("sites").join(id)
}

/// The last folder of a site's working copy, to find its own logs by (sites/<id>/var/logs/).
fn copy_name(work: &Path) -> String {
    format!("sites/{}", work.file_name().unwrap_or_default().to_string_lossy())
}

fn error(app: &AppHandle, title: &str, message: &str) {
    log::line("error", &format!("{title}: {message}"));
    app.dialog().message(message).title(title).kind(MessageDialogKind::Error).show(|_| {});
}

// ---------------------------------------------------------------- recent sites

fn recent_file(app: &AppHandle) -> PathBuf {
    data_dir(app).join("recent.json")
}

fn recent(app: &AppHandle) -> Vec<Value> {
    std::fs::read_to_string(recent_file(app))
        .ok()
        .and_then(|s| serde_json::from_str::<Vec<Value>>(&s).ok())
        .unwrap_or_default()
        .into_iter()
        .take(RECENT_MAX)
        .collect()
}

fn remember(app: &AppHandle, file: &Path, name: &str) {
    let path = file.to_string_lossy().to_string();
    let mut list: Vec<Value> = recent(app).into_iter().filter(|v| v["path"].as_str() != Some(&path)).collect();
    let opened = std::time::SystemTime::now().duration_since(std::time::UNIX_EPOCH).map(|d| d.as_secs()).unwrap_or(0);
    list.insert(0, json!({ "path": path, "name": name, "opened": opened }));
    list.truncate(RECENT_MAX);
    save_recent(app, &list);
}

/// How many sites the start window lists.
const RECENT_MAX: usize = 5;

fn save_recent(app: &AppHandle, list: &[Value]) {
    let _ = std::fs::create_dir_all(data_dir(app));
    let _ = std::fs::write(recent_file(app), serde_json::to_string_pretty(list).unwrap_or_default());
}

// ---------------------------------------------------------------- opening, saving, closing

fn is_site_file(p: &Path) -> bool {
    let n = p.to_string_lossy().to_lowercase();
    n.ends_with(".lou") || n.ends_with(".lou.zip")
}

/// A site as a plain folder (php/src/SiteFolder.php): it has a site/ with Lou's config.php in it (or the
/// config.json of newer Lou versions, which PHP answers with "update Lou Desktop").
fn is_site_folder(p: &Path) -> bool {
    ["config.php", "config.json"].iter().any(|f| p.join("site").join(f).is_file())
}

/// The site folder for a folder the person chose: itself, or the one above when they chose its site/ folder.
fn site_folder(p: &Path) -> Option<PathBuf> {
    if is_site_folder(p) {
        return Some(p.to_path_buf());
    }
    p.parent().filter(|up| p.file_name() == Some(OsStr::new("site")) && is_site_folder(up)).map(Path::to_path_buf)
}

/// A site file, a site folder, or any other zip (imported).
fn open_any(app: &AppHandle, p: &Path) -> Result<(), String> {
    if let Some(folder) = site_folder(p) {
        open_site(app, &folder)
    } else if p.is_dir() {
        Err(format!("There is no Lou site in {}.\n\nChoose the folder that has the site's \"site\" folder in it.", p.display()))
    } else if is_site_file(p) {
        open_site(app, p)
    } else {
        import_site(app, p)
    }
}

/// Open a site file or folder in its own window, or focus the window that already has it. The first time, Lou builds
/// the whole site, which takes a while for a big one: the start window says so meanwhile.
fn open_site(app: &AppHandle, file: &Path) -> Result<(), String> {
    let name = file.file_name().unwrap_or_default().to_string_lossy().to_string();
    app.state::<Sites>().opening.lock().unwrap().push(name.clone());
    let _ = app.emit("opening-changed", ());
    let result = open_window(app, file);
    let sites = app.state::<Sites>();
    let mut opening = sites.opening.lock().unwrap();
    if let Some(i) = opening.iter().position(|n| *n == name) {
        opening.remove(i);
    }
    drop(opening);
    let _ = app.emit("opening-changed", ());
    result
}

fn open_window(app: &AppHandle, file: &Path) -> Result<(), String> {
    let t = Instant::now();
    let file = php::plain(std::fs::canonicalize(file).map_err(|e| format!("Cannot open {}: {e}", file.display()))?);
    let sites = app.state::<Sites>();
    if let Some(label) = sites.open.lock().unwrap().iter().find(|(_, s)| s.file == file).map(|(l, _)| l.clone()) {
        if let Some(w) = app.get_webview_window(&label) {
            let _ = w.unminimize();
            let _ = w.set_focus();
        }
        return Ok(());
    }
    let php = php(app)?;
    let work = work_dir(app, &file);
    let mut opened = php.run(&[OsStr::new("open"), file.as_os_str(), work.as_os_str()])?;
    // code a normal Lou site doesn't have: nothing of it has run yet (php/src/SiteCode.php)
    while let Some(token) = opened["ask"]["token"].as_str().map(String::from) {
        let yes = allow_code(app, &file, &opened["ask"]["files"]);
        log::line("open", &format!("{} has code of its own ({}): {}", file.display(), file_list(&opened["ask"]["files"]), if yes { "opened anyway" } else { "not opened" }));
        if !yes {
            return Ok(());
        }
        opened = php.run(&[OsStr::new("open"), file.as_os_str(), work.as_os_str(), OsStr::new(&token)])?;
    }
    if file.is_dir() {
        kept_aside(app, &opened, "Some files were changed both in the site's folder and here, so the folder's version is used.");
    } else if let Some(dir) = opened["recovered"].as_str() {
        log::line("open", &format!("changed elsewhere, unsaved changes kept in {dir}"));
        app.dialog()
            .message(format!(
                "This site file was changed somewhere else since you last worked on it here, so it was opened as it is now.\n\nThe changes you had not saved yet are kept in:\n{dir}"
            ))
            .title("Unsaved changes kept aside")
            .kind(MessageDialogKind::Warning)
            .show(|_| {});
    }
    let name = opened["name"].as_str().unwrap_or("Untitled site").to_string();
    let admin = opened["admin"].as_str().unwrap_or("/_lou/admin.php").to_string();
    let key = php::new_key();
    let view_key = php::new_key();
    let mcp_key = php::new_key();
    // the site's own secrets only: the token is tied to the site id in its .lou/site.json
    let broker = app.state::<Secrets>().0.clone();
    let token = match (&broker, opened["id"].as_str()) {
        (Some(b), Some(id)) => Some(b.token_for(id)),
        _ => None,
    };
    let secrets_env = match (&broker, &token) {
        (Some(b), Some(t)) => Some(format!("{} {t}", b.port)),
        _ => None,
    };
    let (server, port, server_ms) = match php.serve(&work, &key, &view_key, &mcp_key, secrets_env.as_deref()) {
        Ok(v) => v,
        Err(e) => {
            forget_token(app, &token);
            return Err(e);
        }
    };

    let label = {
        let mut n = sites.next.lock().unwrap();
        *n += 1;
        format!("site-{n}")
    };
    let url = format!("http://127.0.0.1:{port}{admin}?lou-desktop-key={key}");
    let origin = format!("http://127.0.0.1:{port}");
    let (nav_app, nav_origin, new_app, new_origin) = (app.clone(), origin.clone(), app.clone(), origin.clone());
    let (nav_view_key, new_view_key) = (view_key.clone(), view_key.clone());
    let (new_admin, new_label) = (admin.clone(), label.clone());
    let window = WebviewWindowBuilder::new(app, &label, WebviewUrl::External(url.parse().map_err(|e| format!("{e}"))?))
        .title(site_title(app, &name))
        // dropped files go to the page (the admin's media uploads), not to the app: on Windows the app's own
        // drop handling would keep them from the page
        .disable_drag_drop_handler()
        // the window stays on its own local server; links to anywhere else open in the person's browser
        .on_navigation(move |u| {
            if same_origin(u, &nav_origin) {
                if let Some(to) = open_request(u) {
                    open_outside(&nav_app, &with_view_key(to, &nav_view_key));
                    return false;
                }
                return true;
            }
            open_outside(&nav_app, u);
            false
        })
        // new-tab links ("View the live site", previews) open in the person's browser; links to the local site get
        // the view key, so that browser sees the site (never the admin). The webview's own popups do nothing on
        // Windows, and a second window of ours didn't open there either.
        .on_new_window(move |u, _| {
            if let (true, Some(id)) = (same_origin(&u, &new_origin), menu_request(&u)) {
                on_menu_from(&new_app, id, Some(&new_label));
            } else if let (true, Some((kind, field))) = (same_origin(&u, &new_origin), pick_request(&u)) {
                pick_into(&new_app, &new_label, kind, field);
            } else if same_origin(&u, &new_origin) && u.path() == new_admin {
                // an admin page (middle click, "Open link in new window"): only this window may show the admin
                if let Some(w) = new_app.get_webview_window(&new_label) {
                    let _ = w.navigate(u);
                }
            } else if same_origin(&u, &new_origin) {
                open_outside(&new_app, &with_view_key(u, &new_view_key));
            } else {
                open_outside(&new_app, &u);
            }
            tauri::webview::NewWindowResponse::Deny
        })
        .inner_size(1280.0, 860.0)
        .min_inner_size(720.0, 480.0)
        .initialization_script(CONFIRM_JS)
        .initialization_script(PICK_JS)
        .initialization_script(NEW_WINDOW_FORM_JS);
    #[cfg(windows)]
    let window = window.initialization_script(SHORTCUTS_JS);
    let window = window.build();
    let window = match window {
        Ok(w) => {
            pin_theme(&w);
            w
        }
        Err(e) => {
            let mut server = server;
            let _ = server.kill();
            forget_token(app, &token);
            return Err(format!("Cannot open a window: {e}"));
        }
    };
    let copy = copy_name(&work);
    sites.open.lock().unwrap().insert(label.clone(), Site {
        file: file.clone(),
        work,
        server,
        name: name.clone(),
        secrets_token: token,
        admin: admin.clone(),
        browser_url: format!("http://127.0.0.1:{port}/?lou-desktop-view={view_key}"),
        id: opened["id"].as_str().unwrap_or_default().to_string(),
        port,
        mcp_key,
        focused: now_ms(),
    });
    write_open_sites(app);
    let focus_app = app.clone();
    let focus_label = label.clone();
    window.on_window_event(move |event| {
        if let WindowEvent::Focused(true) = event {
            if let Some(s) = focus_app.state::<Sites>().open.lock().unwrap().get_mut(&focus_label) {
                s.focused = now_ms();
            }
            write_open_sites(&focus_app);
        }
    });
    remember(app, &file, &name);
    let _ = app.emit("recent-changed", ());
    on_close(&window);
    log::line("open", &format!(
        "{} with Lou {} in {} ms (server {server_ms} ms{}), {copy}",
        file.display(),
        opened["lou"].as_str().unwrap_or("?"),
        t.elapsed().as_millis(),
        if opened["built"].as_bool() == Some(true) { ", rebuilt" } else { "" }
    ));
    // the start window has done its job once a site is open
    if let Some(start) = app.get_webview_window(START) {
        let _ = start.close();
    }
    Ok(())
}

/// Asks before a site with its own program code opens. Only a click on "Open anyway" is a yes. Blocks: off the main thread.
fn allow_code(app: &AppHandle, file: &Path, files: &Value) -> bool {
    let name = file.file_name().unwrap_or_default().to_string_lossy();
    app.dialog()
        .message(format!(
            "\u{201c}{name}\u{201d} contains code that a normal Lou site doesn't need. It could read or change files on this computer.\n\nOpen it only if you trust the person it came from.\n\nFiles: {}",
            file_list(files)
        ))
        .title("Do you trust this site?")
        .kind(MessageDialogKind::Warning)
        .buttons(MessageDialogButtons::OkCancelCustom("Open anyway".into(), "Don't open".into()))
        .blocking_show()
}

/// The first few names of a JSON list of files, for a message.
fn file_list(files: &Value) -> String {
    let all: Vec<&str> = files.as_array().map(|a| a.iter().filter_map(Value::as_str).collect()).unwrap_or_default();
    let more = if all.len() > 5 { format!(" and {} more", all.len() - 5) } else { String::new() };
    all.iter().take(5).copied().collect::<Vec<_>>().join(", ") + &more
}

/// Site folders: files changed in the folder and in the app at the same time. One version is used, the other kept.
fn kept_aside(app: &AppHandle, result: &Value, what: &str) {
    if let Some(dir) = result["recovered"].as_str() {
        log::line("files", &format!("{what} The other version is in {dir}"));
        app.dialog()
            .message(format!("{what}\n\nThe other version of those files is kept in:\n{dir}"))
            .title("Files changed in two places")
            .kind(MessageDialogKind::Warning)
            .show(|_| {});
    }
}

fn now_ms() -> u128 {
    std::time::SystemTime::now().duration_since(std::time::UNIX_EPOCH).map(|d| d.as_millis()).unwrap_or(0)
}

/// <app data>/open-sites.json: the open sites for `lou-desktop mcp` (php/src/Mcp/OpenSites.php reads it). Only the
/// person's own programs can read the app's data folder, and the keys in it change with every launch.
fn write_open_sites(app: &AppHandle) {
    let sites: Vec<Value> = app
        .state::<Sites>()
        .open
        .lock()
        .unwrap()
        .values()
        .filter(|s| !s.id.is_empty())
        .map(|s| json!({ "id": s.id, "name": s.name, "file": s.file, "port": s.port, "mcp_key": s.mcp_key, "focused": s.focused as u64 }))
        .collect();
    let dir = data_dir(app);
    let _ = std::fs::create_dir_all(&dir);
    let tmp = dir.join("open-sites.json.tmp");
    if std::fs::write(&tmp, json!({ "sites": sites }).to_string()).is_ok() {
        #[cfg(unix)]
        {
            use std::os::unix::fs::PermissionsExt;
            let _ = std::fs::set_permissions(&tmp, std::fs::Permissions::from_mode(0o600));
        }
        let _ = std::fs::rename(&tmp, dir.join(mcp::OPEN_SITES));
    }
}

fn forget_token(app: &AppHandle, token: &Option<String>) {
    if let (Some(b), Some(t)) = (&app.state::<Secrets>().0, token) {
        b.forget(t);
    }
}

/// The same local address with the view key, for the person's own browser (php/src/Gate.php turns it into a cookie).
fn with_view_key(mut u: tauri::Url, key: &str) -> tauri::Url {
    u.query_pairs_mut().append_pair("lou-desktop-view", key);
    u
}

fn same_origin(u: &tauri::Url, origin: &str) -> bool {
    u.origin().ascii_serialization() == origin
}

/// http(s) and mailto links go to the person's own browser or mail app; anything else is ignored.
fn open_outside(app: &AppHandle, u: &tauri::Url) {
    use tauri_plugin_opener::OpenerExt;
    if matches!(u.scheme(), "http" | "https" | "mailto") {
        let _ = app.opener().open_url(u.as_str(), None::<&str>);
    }
}

/// Write the working copy back to the site file or folder, and update the window title from the site's name.
fn save_site(app: &AppHandle, label: &str) -> Result<Value, String> {
    let (file, work) = {
        let sites = app.state::<Sites>();
        let open = sites.open.lock().unwrap();
        let s = open.get(label).ok_or("This window has no site.")?;
        (s.file.clone(), s.work.clone())
    };
    let t = Instant::now();
    let php = php(app)?;
    let saved = php.run(&[OsStr::new("save"), work.as_os_str(), file.as_os_str()])?;
    kept_aside(app, &saved, "Some files were changed both in the site's folder and here, so your version from Lou Desktop was saved.");
    if saved["held"].as_array().is_some_and(|h| !h.is_empty()) {
        log::line("save", &format!("files with code left out: {}", file_list(&saved["held"])));
        app.dialog()
            .message(format!(
                "Your changes were saved. These files in the site's folder now contain code that a normal Lou site doesn't need, so Lou Desktop didn't take them over:\n\n{}\n\nTo use them, close the site and open it again.",
                file_list(&saved["held"])
            ))
            .title("Some files were left out")
            .kind(MessageDialogKind::Warning)
            .show(|_| {});
    }
    if let Some(e) = saved["build_error"].as_str() {
        error(app, "The site was saved, but not rebuilt", &format!("Files changed in the site's folder stop the site from building:\n\n{e}"));
    }
    if let Ok(info) = php.run(&[OsStr::new("info"), work.as_os_str()]) {
        let name = info["name"].as_str().unwrap_or("Untitled site").to_string();
        if let Some(w) = app.get_webview_window(label) {
            let _ = w.set_title(&site_title(app, &name));
        }
        remember(app, &file, &name);
        if let Some(s) = app.state::<Sites>().open.lock().unwrap().get_mut(label) {
            s.name = name;
        }
    }
    log::line("save", &format!("{} in {} ms, {}", file.display(), t.elapsed().as_millis(), copy_name(&work)));
    Ok(saved)
}

/// Closing a site window saves the file first. If that fails, the window stays open and says why.
fn on_close(window: &WebviewWindow) {
    let app = window.app_handle().clone();
    let label = window.label().to_string();
    let w = window.clone();
    window.on_window_event(move |event| {
        if let WindowEvent::CloseRequested { api, .. } = event {
            api.prevent_close();
            let (app, label, w) = (app.clone(), label.clone(), w.clone());
            std::thread::spawn(move || match save_site(&app, &label) {
                Ok(_) => close_site(&app, &label, &w),
                Err(e) => error(&app, "The site was not saved", &format!("{e}\n\nThe window stays open, so nothing is lost.")),
            });
        }
    });
}

/// A server that ended before anyone stopped it: the window then shows errors nobody can explain.
fn note_stopped(s: &mut Site) {
    if let Ok(Some(status)) = s.server.try_wait() {
        log::line("error", &format!("the local server had stopped by itself ({status}), {}", copy_name(&s.work)));
    }
}

/// Stops the site's server and closes its window, without saving.
fn close_site(app: &AppHandle, label: &str, w: &WebviewWindow) {
    // taken out first, so the lock isn't held while the server stops
    let site = app.state::<Sites>().open.lock().unwrap().remove(label);
    if let Some(mut s) = site {
        note_stopped(&mut s);
        let _ = s.server.kill();
        let _ = s.server.wait();
        forget_token(app, &s.secrets_token);
        log::line("close", &s.file.to_string_lossy());
    }
    write_open_sites(app);
    release_menu(w);
    // closing the last site window quits the app (the start window doesn't come back)
    let _ = w.destroy();
}

/// Windows: all windows show the one app menu, and Windows destroys a window's menu together with the window, which
/// takes the menu bar from the windows still open. So a window gives its menu back before it closes.
fn release_menu(w: &WebviewWindow) {
    #[cfg(windows)]
    let _ = w.hide_menu();
    #[cfg(not(windows))]
    let _ = w;
}

fn show_start(app: &AppHandle) {
    show_start_at(app, "index.html");
}

/// New site: the start window with its choice of starter sites open.
fn choose_starter(app: &AppHandle) {
    if app.get_webview_window(START).is_some() {
        let _ = app.emit_to(START, "choose-starter", ());
    }
    show_start_at(app, "index.html#new-site");
}

fn show_start_at(app: &AppHandle, page: &str) {
    if let Some(w) = app.get_webview_window(START) {
        let _ = w.set_focus();
        return;
    }
    let Ok(window) = WebviewWindowBuilder::new(app, START, WebviewUrl::App(page.into()))
        .title(app_title(app))
        .inner_size(720.0, 560.0)
        .resizable(true)
        .build()
    else {
        return;
    };
    pin_theme(&window);
    // a .lou file or a site zip dropped on the start window opens it (site windows leave drops to the admin, which
    // takes pictures and files that way)
    let drop_app = app.clone();
    let me = window.clone();
    window.on_window_event(move |event| {
        if let WindowEvent::CloseRequested { .. } = event {
            release_menu(&me);
        }
        if let WindowEvent::DragDrop(drop) = event {
            match drop {
                DragDropEvent::Enter { paths, .. } => {
                    let _ = drop_app.emit_to(START, "drop-hover", paths.iter().any(|p| openable(p)));
                }
                DragDropEvent::Leave => {
                    let _ = drop_app.emit_to(START, "drop-hover", false);
                }
                DragDropEvent::Drop { paths, .. } => {
                    let _ = drop_app.emit_to(START, "drop-hover", false);
                    let files: Vec<PathBuf> = paths.iter().filter(|p| openable(p)).cloned().collect();
                    if files.is_empty() {
                        error(&drop_app, "Nothing to open", "Drop a Lou site (a .lou file, or a folder with a \"site\" folder in it) or a site zip (a Lou backup or a site download).");
                    } else {
                        open_all(&drop_app, files);
                    }
                }
                _ => {}
            }
        }
    });
}

const ASSISTANTS: &str = "assistants";

/// Help → Connect an AI assistant: how to give Claude Desktop (or another assistant app) the open sites (ui/assistants.html).
fn show_assistants(app: &AppHandle) {
    if let Some(w) = app.get_webview_window(ASSISTANTS) {
        let _ = w.set_focus();
        return;
    }
    if let Ok(w) = WebviewWindowBuilder::new(app, ASSISTANTS, WebviewUrl::App("assistants.html".into()))
        .title(format!("Connect an AI assistant - {}", app_title(app)))
        .inner_size(640.0, 600.0)
        .build()
    {
        pin_theme(&w);
    }
}

/// The program for others to start. An AppImage runs from a mount that is gone when the app closes: its own file then.
fn this_program() -> Result<PathBuf, String> {
    #[cfg(target_os = "linux")]
    if let Some(f) = std::env::var_os("APPIMAGE").map(PathBuf::from).filter(|f| f.is_file()) {
        return Ok(f);
    }
    std::env::current_exe().map(php::plain).map_err(|e| e.to_string())
}

#[tauri::command]
fn assistant_info() -> Result<Value, String> {
    let exe = this_program()?;
    let claude = mcp::claude_config();
    let connected = claude.as_ref().and_then(|f| std::fs::read_to_string(f).ok()).is_some_and(|c| mcp::connected(&c, &exe));
    let snippet = json!({ "mcpServers": { mcp::SERVER_NAME: mcp::server_entry(&exe) } });
    Ok(json!({
        "command": exe,
        "args": ["mcp"],
        "snippet": serde_json::to_string_pretty(&snippet).unwrap_or_default(),
        "claude": { "installed": claude.is_some(), "connected": connected },
    }))
}

#[tauri::command]
fn claude_connect() -> Result<(), String> {
    let file = mcp::claude_config().ok_or("Claude Desktop isn't installed for this user.")?;
    mcp::connect_claude(&file, &this_program()?)
}

/// The same connection as an add-on (.mcpb): made for this program's path, then opened, so Claude Desktop asks to install it.
#[tauri::command]
async fn claude_addon(app: AppHandle) -> Result<(), String> {
    use tauri_plugin_opener::OpenerExt;
    let file = app.path().app_data_dir().map_err(|e| e.to_string())?.join("Lou Desktop.mcpb");
    let version = app.package_info().version.to_string();
    php(&app)?.run(&[OsStr::new("addon"), this_program()?.as_os_str(), OsStr::new(&version), file.as_os_str()])?;
    app.opener().open_path(file.to_string_lossy(), None::<&str>)
        .map_err(|_| format!("The add-on is ready, but Claude Desktop did not open it. In Claude Desktop, open Settings → Extensions and drop this file there: {}", file.display()))
}

/// What can be dropped on the start window: a site file, a site folder, or a zip to import.
fn openable(p: &Path) -> bool {
    site_folder(p).is_some() || p.is_file() && (is_site_file(p) || p.extension().is_some_and(|e| e.eq_ignore_ascii_case("zip")))
}

/// The site window in front, if the window in front is one.
fn focused_site(app: &AppHandle) -> Option<String> {
    let open = app.state::<Sites>();
    let open = open.open.lock().unwrap();
    app.webview_windows()
        .into_iter()
        .find(|(l, w)| open.contains_key(l) && w.is_focused().unwrap_or(false))
        .map(|(l, _)| l)
}

// ---------------------------------------------------------------- dialogs (never on the main thread)

fn pick_and_open(app: AppHandle) {
    std::thread::spawn(move || {
        let picked = app
            .dialog()
            .file()
            .set_title("Open a site")
            .add_filter("Lou site or site backup", &["lou", "zip"])
            .blocking_pick_file();
        if let Some(Ok(path)) = picked.map(|p| p.into_path()) {
            if let Err(e) = open_any(&app, &path) {
                error(&app, "The site could not be opened", &e);
            }
        }
    });
}

fn pick_and_open_folder(app: AppHandle) {
    std::thread::spawn(move || {
        let picked = app.dialog().file().set_title("Open a site folder").blocking_pick_folder();
        if let Some(Ok(path)) = picked.map(|p| p.into_path()) {
            if let Err(e) = open_any(&app, &path) {
                error(&app, "The site could not be opened", &e);
            }
        }
    });
}

/// File → Save as… (a .lou file) and Save as folder…: writes the site there and goes on with it in a new window. The
/// file or folder it came from stays as it was last saved.
fn save_site_as(app: AppHandle, label: String, folder: bool) {
    std::thread::spawn(move || {
        let Some(w) = app.get_webview_window(&label) else { return };
        let (file, name) = match app.state::<Sites>().open.lock().unwrap().get(&label) {
            Some(s) => (s.file.clone(), s.name.clone()),
            None => return,
        };
        let mut dialog = app.dialog().file().set_parent(&w);
        if let Some(dir) = file.parent() {
            dialog = dialog.set_directory(dir);
        }
        let picked = if folder {
            dialog.set_title("Save the site into this folder").blocking_pick_folder()
        } else {
            dialog
                .set_title("Save the site as")
                .set_file_name(format!("{}.lou", file_name(&name)))
                .add_filter("Lou site", &["lou"])
                .blocking_save_file()
        };
        let Some(Ok(mut to)) = picked.map(|p| p.into_path()) else { return };
        if !folder && !is_site_file(&to) {
            to.set_extension("lou");
        }
        if let Err(e) = move_site(&app, &label, &w, &to) {
            error(&app, "The site was not saved there", &e);
        }
    });
}

fn move_site(app: &AppHandle, label: &str, w: &WebviewWindow, to: &Path) -> Result<(), String> {
    // the same file again is a plain Save; one open in another window would be saved over by that window
    let same = std::fs::canonicalize(to).map(php::plain).ok();
    let holder = app.state::<Sites>().open.lock().unwrap().iter().find(|(_, s)| Some(&s.file) == same.as_ref()).map(|(l, _)| l.clone());
    match holder {
        Some(l) if l == label => return save_site(app, label).map(|_| ()),
        Some(_) => return Err("That site is open in another window. Close it first, or choose another name.".into()),
        None => {}
    }
    let work = app.state::<Sites>().open.lock().unwrap().get(label).map(|s| s.work.clone()).ok_or("This window has no site.")?;
    let php = php(app)?;
    php.run(&[OsStr::new("save-as"), work.as_os_str(), to.as_os_str()])?;
    let to = php::plain(std::fs::canonicalize(to).map_err(|e| e.to_string())?);
    // drafts and history come along
    php.run(&[OsStr::new("copy"), work.as_os_str(), work_dir(app, &to).as_os_str(), to.as_os_str()])?;
    open_site(app, &to)?;
    close_site(app, label, w);
    Ok(())
}

/// A site's name as a file name: without the characters Windows refuses.
fn file_name(name: &str) -> String {
    let n: String = name.chars().map(|c| if c.is_control() || r#"<>:"/\|?*"#.contains(c) { ' ' } else { c }).collect();
    let n = n.trim().trim_end_matches('.');
    if n.is_empty() { "My site".into() } else { n.into() }
}

/// Any other zip (a server Lou backup, GitHub's "Download ZIP" of a site): saved as a new .lou file first, so the
/// zip itself is never written to. Blocks: run it off the main thread.
fn import_site(app: &AppHandle, zip: &Path) -> Result<(), String> {
    let stem = zip.file_stem().map(|s| s.to_string_lossy().to_string()).unwrap_or_else(|| "My site".into());
    let mut dialog = app.dialog().file().set_title("Save the site as").set_file_name(format!("{stem}.lou")).add_filter("Lou site", &["lou"]);
    if let Some(dir) = zip.parent() {
        dialog = dialog.set_directory(dir);
    }
    let Some(Ok(mut path)) = dialog.blocking_save_file().map(|p| p.into_path()) else {
        return Ok(());
    };
    if !is_site_file(&path) {
        path.set_extension("lou");
    }
    php(app)?.run(&[OsStr::new("import"), zip.as_os_str(), path.as_os_str()])?;
    open_site(app, &path)
}

/// `starter`: which site Lou comes with to start from (desktop.php new checks it).
fn new_site(app: AppHandle, starter: String) {
    std::thread::spawn(move || {
        let picked = app
            .dialog()
            .file()
            .set_title("Save the new site as")
            .set_file_name("My site.lou")
            .add_filter("Lou site", &["lou"])
            .blocking_save_file();
        if let Some(Ok(mut path)) = picked.map(|p| p.into_path()) {
            if !is_site_file(&path) {
                path.set_extension("lou");
            }
            let result = php(&app)
                .and_then(|p| p.run(&[OsStr::new("new"), path.as_os_str(), OsStr::new(&starter)]))
                .and_then(|_| open_site(&app, &path));
            if let Err(e) = result {
                error(&app, "The site could not be created", &e);
            }
        }
    });
}

fn export_site(app: AppHandle, label: String) {
    std::thread::spawn(move || {
        let (work, name) = match app.state::<Sites>().open.lock().unwrap().get(&label) {
            Some(s) => (s.work.clone(), s.name.clone()),
            None => return,
        };
        let picked = app
            .dialog()
            .file()
            .set_title("Export the website as a zip")
            .set_file_name(format!("{name} website.zip"))
            .add_filter("Zip file", &["zip"])
            .blocking_save_file();
        let Some(Ok(path)) = picked.map(|p| p.into_path()) else { return };
        let result = php(&app).and_then(|p| p.run(&[OsStr::new("export"), work.as_os_str(), path.as_os_str()]));
        match result {
            Ok(r) => {
                log::line("export", &format!("{} in {} files, {} + {} ms", path.display(), r["files"], r["build_ms"], r["zip_ms"]));
                let bytes = r["bytes"].as_f64().unwrap_or(0.0);
                let size = if bytes < 1_048_576.0 { format!("{:.0} KB", bytes / 1024.0) } else { format!("{:.1} MB", bytes / 1_048_576.0) };
                app.dialog()
                    .message(format!(
                        "{} pages, {} files, {}.\nBuilt in {} ms, zipped in {} ms.\n\nUpload the contents of the zip to any web host.",
                        r["pages"], r["files"], size, r["build_ms"], r["zip_ms"]
                    ))
                    .title("Website exported")
                    .show(|_| {});
            }
            Err(e) => error(&app, "The website was not exported", &e),
        }
    });
}

// ---------------------------------------------------------------- the start window's commands

#[tauri::command]
fn recent_sites(app: AppHandle) -> Vec<Value> {
    recent(&app)
        .into_iter()
        .map(|mut v| {
            let exists = v["path"].as_str().map(|p| Path::new(p).is_file() || is_site_folder(Path::new(p))).unwrap_or(false);
            v["exists"] = json!(exists);
            v
        })
        .collect()
}

#[tauri::command]
fn opening_sites(app: AppHandle) -> Vec<String> {
    app.state::<Sites>().opening.lock().unwrap().clone()
}

/// Right click → Remove from list (the site file itself stays where it is).
#[tauri::command]
fn forget_recent(app: AppHandle, path: String) {
    let list: Vec<Value> = recent(&app).into_iter().filter(|v| v["path"].as_str() != Some(&path)).collect();
    save_recent(&app, &list);
    let _ = app.emit("recent-changed", ());
}

/// Right click → Show in folder: the system's file manager with the site file selected.
#[tauri::command]
fn show_recent(app: AppHandle, path: String) -> Result<(), String> {
    use tauri_plugin_opener::OpenerExt;
    // only paths from the list, so the start window can't point the file manager anywhere else
    if !recent(&app).iter().any(|v| v["path"].as_str() == Some(&path)) {
        return Err("Not a recent site.".into());
    }
    app.opener().reveal_item_in_dir(&path).map_err(|e| e.to_string())
}

#[tauri::command]
fn open_dialog(app: AppHandle) {
    pick_and_open(app);
}

#[tauri::command]
fn new_dialog(app: AppHandle, starter: String) {
    new_site(app, starter);
}

#[tauri::command]
fn open_recent(app: AppHandle, path: String) -> Result<(), String> {
    let app2 = app.clone();
    std::thread::spawn(move || {
        if let Err(e) = open_site(&app2, Path::new(&path)) {
            error(&app2, "The site could not be opened", &e);
        }
    });
    Ok(())
}

// ---------------------------------------------------------------- Lou updates (php/src/CoreUpdates.php)

/// Runs a `core*` PHP command off the main thread.
async fn core_command(app: AppHandle, cmd: &'static str) -> Result<Value, String> {
    tauri::async_runtime::spawn_blocking(move || php(&app)?.run(&[OsStr::new(cmd)]))
        .await
        .map_err(|e| e.to_string())?
        .inspect_err(|e| log::line("error", &format!("{cmd}: {e}")))
}

/// The Lou in use: its version and whether it came with the app ("bundled") or was downloaded ("updated").
#[tauri::command]
async fn core_status(app: AppHandle) -> Result<Value, String> {
    core_command(app, "core").await
}

/// Asks GitHub for a newer Lou of the same line (fixes); also names a newer line that needs an app update.
#[tauri::command]
async fn core_check(app: AppHandle) -> Result<Value, String> {
    core_command(app, "core-check").await
}

/// Downloads, verifies (signature + every file) and switches to the newer Lou. Open sites keep running on the
/// Lou they started with, so they are closed first; the next open rebuilds them with the new one.
#[tauri::command]
async fn core_update(app: AppHandle) -> Result<Value, String> {
    if !app.state::<Sites>().open.lock().unwrap().is_empty() {
        return Err("Close your open sites first, then update.".into());
    }
    let updated = core_command(app, "core-update").await?;
    log::line("update", &format!("Lou updated: {}", updated["version"].as_str().unwrap_or("?")));
    Ok(updated)
}

// ---------------------------------------------------------------- app updates (the shell, PHP and the bundled Lou)

/// How this copy of the app gets new versions: "app" (it updates itself from Lou Desktop's signed GitHub
/// releases), "portable" (a zip or Scoop install: a `.portable` file next to the program; Scoop or a new zip
/// updates it), or "package" (Linux .deb: a new package, since only the AppImage can replace itself).
fn update_channel() -> &'static str {
    let portable = std::env::current_exe()
        .ok()
        .and_then(|exe| exe.parent().map(|d| d.join(".portable").is_file()))
        .unwrap_or(false);
    if portable {
        "portable"
    } else if cfg!(target_os = "linux") && std::env::var_os("APPIMAGE").is_none() {
        "package"
    } else {
        "app"
    }
}

#[tauri::command]
fn app_status(app: AppHandle) -> Value {
    json!({"version": app.package_info().version.to_string(), "channel": update_channel()})
}

/// Asks GitHub for a newer Lou Desktop (latest.json of the newest release, checked against the app's public key).
#[tauri::command]
async fn app_check(app: AppHandle) -> Result<Value, String> {
    let current = app.package_info().version.to_string();
    let channel = update_channel();
    // portable and package copies are told about a new version too; only "app" installs it here
    let update = match app.updater().map_err(|e| e.to_string())?.check().await {
        Ok(u) => u,
        // GitHub answered, but with no latest.json (404): no release is published yet, so there is nothing newer
        Err(tauri_plugin_updater::Error::ReleaseNotFound) => None,
        Err(e) => {
            log::line("error", &format!("checking for a new Lou Desktop: {e}"));
            return Err(e.to_string());
        }
    };
    Ok(match update {
        Some(u) => json!({"newer": true, "current": current, "latest": u.version, "notes": u.body.unwrap_or_default(), "channel": channel}),
        None => json!({"newer": false, "current": current, "channel": channel}),
    })
}

/// Lou Desktop's newest release on GitHub, in the person's browser (portable zip and .deb updates).
#[tauri::command]
fn open_releases(app: AppHandle) {
    use tauri_plugin_opener::OpenerExt;
    let _ = app.opener().open_url("https://github.com/Lou-CMS/Lou-Desktop/releases/latest", None::<&str>);
}

/// Downloads the new version, checks its signature, installs it and restarts. Sites are closed first (each
/// window saves its site), so nothing is lost; on Windows the installer closes the app itself.
#[tauri::command]
async fn app_update(app: AppHandle) -> Result<(), String> {
    if !app.state::<Sites>().open.lock().unwrap().is_empty() {
        return Err("Close your open sites first, then update.".into());
    }
    if update_channel() != "app" {
        return Err("This copy of Lou Desktop is updated by Scoop, a new zip or a new package.".into());
    }
    let update = app
        .updater()
        .map_err(|e| e.to_string())?
        .check()
        .await
        .map_err(|e| e.to_string())?
        .ok_or("Lou Desktop is up to date.")?;
    log::line("update", &format!("installing Lou Desktop {}", update.version));
    update.download_and_install(|_, _| {}, || {}).await.map_err(|e| {
        log::line("error", &format!("installing the update: {e}"));
        e.to_string()
    })?;
    app.restart();
}

// ---------------------------------------------------------------- menu

fn menu(app: &AppHandle) -> tauri::Result<Menu<tauri::Wry>> {
    let file = Submenu::with_items(
        app,
        "File",
        true,
        &[
            &MenuItem::with_id(app, "new", "New site…", true, Some("CmdOrCtrl+N"))?,
            &MenuItem::with_id(app, "open", "Open…", true, Some("CmdOrCtrl+O"))?,
            &MenuItem::with_id(app, "open-folder", "Open folder…", true, None::<&str>)?,
            &PredefinedMenuItem::separator(app)?,
            &MenuItem::with_id(app, "save", "Save", true, Some("CmdOrCtrl+S"))?,
            &MenuItem::with_id(app, "save-as", "Save as…", true, Some("CmdOrCtrl+Shift+S"))?,
            &MenuItem::with_id(app, "save-folder", "Save as folder…", true, None::<&str>)?,
            &MenuItem::with_id(app, "export", "Export website as zip…", true, Some("CmdOrCtrl+E"))?,
            &MenuItem::with_id(app, "keep-history", "Keep history with the site…", true, None::<&str>)?,
            &PredefinedMenuItem::separator(app)?,
            // own items, not the predefined ones: those are not available on Linux
            &MenuItem::with_id(app, "close", "Close window", true, Some("CmdOrCtrl+W"))?,
            #[cfg(not(target_os = "macos"))]
            &MenuItem::with_id(app, "quit", "Quit", true, Some("CmdOrCtrl+Q"))?,
        ],
    )?;
    // macOS: without an Edit menu, Cmd+C / Cmd+V / Cmd+Z don't reach the editor
    let edit = Submenu::with_items(
        app,
        "Edit",
        true,
        &[
            &PredefinedMenuItem::undo(app, None)?,
            &PredefinedMenuItem::redo(app, None)?,
            &PredefinedMenuItem::separator(app)?,
            &PredefinedMenuItem::cut(app, None)?,
            &PredefinedMenuItem::copy(app, None)?,
            &PredefinedMenuItem::paste(app, None)?,
            &PredefinedMenuItem::select_all(app, None)?,
        ],
    )?;
    let view = Submenu::with_items(
        app,
        "View",
        true,
        &[
            &MenuItem::with_id(app, "reload", "Reload", true, Some("CmdOrCtrl+R"))?,
            &MenuItem::with_id(app, "browser", "Open the site in your browser", true, Some("CmdOrCtrl+Shift+B"))?,
        ],
    )?;
    #[cfg(target_os = "macos")]
    {
        let about = Submenu::with_items(
            app,
            "Lou Desktop",
            true,
            &[
                &MenuItem::with_id(app, "about", "About Lou Desktop", true, None::<&str>)?,
                &MenuItem::with_id(app, "assistants", "Connect an AI assistant…", true, None::<&str>)?,
                &MenuItem::with_id(app, "log", "Show log file", true, None::<&str>)?,
                &PredefinedMenuItem::separator(app)?,
                &PredefinedMenuItem::hide(app, None)?,
                &PredefinedMenuItem::quit(app, None)?,
            ],
        )?;
        return Menu::with_items(app, &[&about, &file, &edit, &view]);
    }
    #[allow(unreachable_code)]
    {
        let help = Submenu::with_items(
            app,
            "Help",
            true,
            &[
                &MenuItem::with_id(app, "assistants", "Connect an AI assistant…", true, None::<&str>)?,
                &MenuItem::with_id(app, "log", "Show log file", true, None::<&str>)?,
                &PredefinedMenuItem::separator(app)?,
                &MenuItem::with_id(app, "about", "About Lou Desktop", true, None::<&str>)?,
            ],
        )?;
        Menu::with_items(app, &[&file, &edit, &view, &help])
    }
}

fn on_menu(app: &AppHandle, id: &str) {
    on_menu_from(app, id, None);
}

/// A menu item, for the site window `from` when a page asked for it (its own keyboard shortcut): while the page has
/// the keyboard, Windows doesn't count the window itself as focused, so the focused window can't be asked.
fn on_menu_from(app: &AppHandle, id: &str, from: Option<&str>) {
    let site = || from.map(String::from).or_else(|| focused_site(app));
    match id {
        "new" => choose_starter(app),
        "open" => pick_and_open(app.clone()),
        "open-folder" => pick_and_open_folder(app.clone()),
        "save" | "save-as" | "save-folder" | "export" => {
            let Some(label) = site() else {
                error(app, "No site in front", "Open a site first, then use this from its window.");
                return;
            };
            if id == "export" {
                export_site(app.clone(), label);
            } else if id != "save" {
                save_site_as(app.clone(), label, id == "save-folder");
            } else {
                let app = app.clone();
                std::thread::spawn(move || {
                    if let Err(e) = save_site(&app, &label) {
                        error(&app, "The site was not saved", &e);
                    }
                });
            }
        }
        "close" => {
            let w = match from {
                Some(l) => app.get_webview_window(l),
                None => app.webview_windows().into_values().find(|w| w.is_focused().unwrap_or(false)),
            };
            if let Some(w) = w {
                let _ = w.close();
            }
        }
        "browser" => {
            let url = site().and_then(|l| app.state::<Sites>().open.lock().unwrap().get(&l).map(|s| s.browser_url.clone()));
            match url {
                Some(u) => {
                    use tauri_plugin_opener::OpenerExt;
                    let _ = app.opener().open_url(u, None::<&str>);
                }
                None => error(app, "No site in front", "Open a site first, then use this from its window."),
            }
        }
        "keep-history" => {
            let label = site();
            let admin = label.as_ref().and_then(|l| app.state::<Sites>().open.lock().unwrap().get(l).map(|s| s.admin.clone()));
            match (label.and_then(|l| app.get_webview_window(&l)), admin) {
                (Some(w), Some(a)) => {
                    // from the page, not navigate(): a form with unsaved text still asks first
                    let _ = w.eval(format!("location.href={}", serde_json::json!(format!("{a}?r=keep-history"))));
                }
                _ => error(app, "No site in front", "Open a site first, then use this from its window."),
            }
        }
        "quit" => app.exit(0),
        "assistants" => show_assistants(app),
        "log" => {
            use tauri_plugin_opener::OpenerExt;
            let shown = log::file().ok_or("There is no log.".to_string()).and_then(|f| app.opener().reveal_item_in_dir(f).map_err(|e| e.to_string()));
            if let Err(e) = shown {
                error(app, "The log file could not be shown", &e);
            }
        }
        "about" => {
            let app = app.clone();
            std::thread::spawn(move || {
                let core = php(&app).and_then(|p| p.run(&[OsStr::new("core")])).unwrap_or(Value::Null);
                let text = about_text(&app.package_info().version.to_string(), &core, update_channel());
                app.dialog().message(text).title("About Lou Desktop").kind(MessageDialogKind::Info).show(|_| {});
            });
        }
        "reload" => {
            if let Some(label) = site() {
                if let Some(w) = app.get_webview_window(&label) {
                    let _ = w.eval("location.reload()");
                }
            }
        }
        _ => {}
    }
}

/// The versions in use, for Help → About: the app, the Lou that sites open with, and how updates come.
fn about_text(app_version: &str, core: &Value, channel: &str) -> String {
    let lou = match core["version"].as_str() {
        Some(v) if core["source"] == "updated" => format!("Lou {v} (a fix downloaded after the app came out)"),
        Some(v) => format!("Lou {v}"),
        None => "Lou: the version could not be read".to_string(),
    };
    let updates = match channel {
        "portable" => "Updates: with Scoop (scoop update lou-desktop) or a new zip.",
        "package" => "Updates: install the new .deb package.",
        _ => "Updates: Lou Desktop updates itself (Check for updates in the start window).",
    };
    format!("Lou Desktop {app_version} (pre-alpha, work in progress)\n{lou}\n\n{updates}")
}

/// Windows: the menu bar is drawn dark by muda, in the paint messages Windows sends for it. After a resize, maximize or
/// move to another screen, Windows 10 can repaint the bar without them, and it turns light under a dark title bar.
/// Each window names its theme explicitly (so muda doesn't second-guess it) and asks for a fresh menu bar paint after
/// those changes, which goes through muda again. A system theme switch reaches windows opened after it.
fn pin_theme(w: &tauri::WebviewWindow) {
    #[cfg(windows)]
    {
        if let Ok(theme) = w.theme() {
            let _ = w.set_theme(Some(theme));
        }
        let me = w.clone();
        w.on_window_event(move |event| {
            if matches!(
                event,
                WindowEvent::Resized(_) | WindowEvent::ScaleFactorChanged { .. } | WindowEvent::Focused(_) | WindowEvent::ThemeChanged(_)
            ) {
                if let Ok(hwnd) = me.hwnd() {
                    // SAFETY: the window's own handle, on the main thread (window events arrive there)
                    unsafe { windows_sys::Win32::UI::WindowsAndMessaging::DrawMenuBar(hwnd.0 as _) };
                }
            }
        });
    }
    #[cfg(not(windows))]
    let _ = w;
}

/// Site files and folders named on the command line (Windows and Linux "Open with", and a second launch).
fn files_in(args: &[String], cwd: &Path) -> Vec<PathBuf> {
    args.iter()
        .skip(1)
        .map(|a| cwd.join(a)) // an absolute path stays as it is
        .filter(|p| is_site_file(p) || is_site_folder(p))
        .collect()
}

fn open_all(app: &AppHandle, files: Vec<PathBuf>) {
    for f in files {
        let app = app.clone();
        std::thread::spawn(move || {
            if let Err(e) = open_any(&app, &f) {
                error(&app, "The site could not be opened", &e);
            }
        });
    }
}

/// The program: `lou-desktop mcp` serves an assistant app (mcp.rs, no window); anything else is the app.
pub fn main() {
    let context = tauri::generate_context!();
    if std::env::args().nth(1).as_deref() == Some("mcp") {
        std::process::exit(mcp::serve(context.package_info(), &context.config().identifier));
    }
    run(context);
}

fn run(context: tauri::Context<tauri::Wry>) {
    if let Some(data) = mcp::data_dir(&context.config().identifier) {
        log::init(data);
    }
    let app = tauri::Builder::default()
        // a second launch (double-clicking another .lou file) hands its files to this one and quits
        .plugin(tauri_plugin_single_instance::init(|app, args, cwd| {
            let files = files_in(&args, Path::new(&cwd));
            if files.is_empty() {
                show_start(app);
            } else {
                open_all(app, files);
            }
        }))
        .plugin(tauri_plugin_dialog::init())
        // its own page script would catch target=_blank clicks and ask over IPC, which the local site may not do
        // (they then did nothing); site windows send such links through their new-window handler instead
        .plugin(tauri_plugin_opener::Builder::new().open_js_links_on_click(false).build())
        .plugin(tauri_plugin_updater::Builder::new().build())
        .manage(Sites::default())
        // without it (no loopback port?) sites still open; PHP then keeps secrets in its encrypted fallback file
        .manage(Secrets(secrets::Broker::start(Box::new(secrets::Keychain)).ok()))
        .invoke_handler(tauri::generate_handler![
            recent_sites, opening_sites, open_dialog, new_dialog, open_recent, core_status, core_check, core_update, app_status, app_check, app_update, open_releases,
            assistant_info, claude_connect, claude_addon, forget_recent, show_recent
        ])
        .setup(|app| {
            let handle = app.handle().clone();
            // here, not earlier: a second launch hands its files over and quits before this
            log::start(&handle.package_info().version.to_string(), update_channel());
            app.set_menu(menu(&handle)?)?;
            app.on_menu_event(|app, e| on_menu(app, e.id().as_ref()));
            // no site is open yet: an open-sites.json left by a crash would send assistants to dead servers
            write_open_sites(&handle);
            let cwd = std::env::current_dir().unwrap_or_default();
            let files = files_in(&std::env::args().collect::<Vec<_>>(), &cwd);
            if files.is_empty() {
                show_start(&handle);
            } else {
                open_all(&handle, files);
                // a big site's first opening takes a while (or it failed): not a program without any window until then
                std::thread::spawn(move || {
                    std::thread::sleep(std::time::Duration::from_millis(1500));
                    let none_open = |app: &AppHandle| app.state::<Sites>().open.lock().unwrap().is_empty();
                    if none_open(&handle) {
                        show_start(&handle);
                        if !none_open(&handle) {
                            // it opened just now
                            if let Some(start) = handle.get_webview_window(START) {
                                let _ = start.close();
                            }
                        }
                    }
                });
            }
            Ok(())
        })
        .build(context)
        .expect("error while building Lou Desktop");

    app.run(|app, event| match event {
        // macOS hands double-clicked files to the running app as an event, not as arguments
        #[cfg(any(target_os = "macos", target_os = "ios"))]
        RunEvent::Opened { urls } => {
            let files = urls.into_iter().filter_map(|u| u.to_file_path().ok()).filter(|p| is_site_file(p)).collect();
            open_all(app, files);
        }
        // Quit (Cmd+Q, File → Quit) saves every open site first, like closing each window would
        RunEvent::ExitRequested { api, .. } => {
            let sites = app.state::<Sites>();
            if sites.quitting.load(Ordering::SeqCst) || sites.open.lock().unwrap().is_empty() {
                return;
            }
            api.prevent_exit();
            sites.quitting.store(true, Ordering::SeqCst);
            let app = app.clone();
            std::thread::spawn(move || {
                let labels: Vec<String> = app.state::<Sites>().open.lock().unwrap().keys().cloned().collect();
                let mut failed = Vec::new();
                for label in labels {
                    if let Err(e) = save_site(&app, &label) {
                        failed.push(e);
                    }
                }
                if failed.is_empty() {
                    app.exit(0);
                } else {
                    app.state::<Sites>().quitting.store(false, Ordering::SeqCst);
                    error(&app, "Not every site was saved", &format!("{}\n\nLou Desktop stays open, so nothing is lost.", failed.join("\n")));
                }
            });
        }
        RunEvent::Exit => {
            // windows save themselves on close; this only stops PHP servers left over (e.g. after Quit)
            for (_, mut s) in app.state::<Sites>().open.lock().unwrap().drain() {
                note_stopped(&mut s);
                let _ = s.server.kill();
            }
            write_open_sites(app);
            log::line("quit", "Lou Desktop closed");
        }
        _ => {}
    });
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn site_folders_are_recognised() {
        let dir = std::env::temp_dir().join(format!("lou-desktop-folder-{}", std::process::id()));
        std::fs::create_dir_all(dir.join("site")).unwrap();
        assert!(site_folder(&dir).is_none(), "an empty site/ is no site");
        std::fs::write(dir.join("site/config.php"), "<?php").unwrap();
        assert_eq!(site_folder(&dir), Some(dir.clone()));
        assert_eq!(site_folder(&dir.join("site")), Some(dir.clone()), "its site/ folder means the same site");
        assert!(openable(&dir));
        let args = ["lou-desktop", ".", "--flag", "a.lou"].map(String::from);
        assert_eq!(files_in(&args, &dir), vec![dir.clone(), dir.join("a.lou")]);
        std::fs::remove_dir_all(&dir).unwrap();
    }

    #[test]
    fn forms_for_a_new_window_open_on_the_same_server() {
        let to = |u: &str| open_request(&u.parse().unwrap()).map(|u| u.to_string());
        assert_eq!(to("http://127.0.0.1:9/_lou-desktop-open/_lou/p/abc/about/?a=1").as_deref(), Some("http://127.0.0.1:9/_lou/p/abc/about/?a=1"));
        assert_eq!(to("http://127.0.0.1:9/_lou-desktop-open//example.com/").as_deref(), Some("http://127.0.0.1:9//example.com/"), "never another host");
        assert_eq!(to("http://127.0.0.1:9/_lou/admin.php"), None);
    }

    #[test]
    fn long_file_lists_are_cut() {
        assert_eq!(file_list(&json!(["config.php", "templates/a.php"])), "config.php, templates/a.php");
        assert_eq!(file_list(&json!(["1", "2", "3", "4", "5", "6", "7"])), "1, 2, 3, 4, 5 and 2 more");
        assert_eq!(file_list(&Value::Null), "");
    }

    #[test]
    fn site_names_make_file_names() {
        assert_eq!(file_name("Example: A/B Ltd."), "Example  A B Ltd");
        assert_eq!(file_name("..."), "My site");
    }

    /// What release_menu() is for: a menu two windows share dies with the first, unless that one gives it back first.
    #[cfg(windows)]
    #[test]
    fn a_closing_window_takes_its_menu_along() {
        use windows_sys::Win32::UI::WindowsAndMessaging::*;
        // SAFETY: plain hidden windows and a menu made here, all on this thread
        unsafe {
            let class: Vec<u16> = "STATIC\0".encode_utf16().collect();
            let window = |menu| {
                CreateWindowExW(0, class.as_ptr(), class.as_ptr(), WS_OVERLAPPEDWINDOW, 0, 0, 300, 200, std::ptr::null_mut(), menu, std::ptr::null_mut(), std::ptr::null())
            };
            for give_back in [true, false] {
                let menu = CreateMenu();
                AppendMenuW(menu, MF_STRING, 1, class.as_ptr());
                let (first, second) = (window(menu), window(menu));
                assert!(!first.is_null() && !second.is_null());
                if give_back {
                    SetMenu(first, std::ptr::null_mut());
                }
                DestroyWindow(first);
                assert_eq!(IsMenu(menu) != 0, give_back);
                DestroyWindow(second);
            }
        }
    }

    #[test]
    fn view_key_is_added_to_local_links() {
        let u = with_view_key("http://127.0.0.1:5000/en/?x=1".parse().unwrap(), "k");
        assert_eq!(u.as_str(), "http://127.0.0.1:5000/en/?x=1&lou-desktop-view=k");
    }

    #[test]
    fn browse_requests_name_a_kind_and_a_plain_field_id() {
        let u = |p: &str| tauri::Url::parse(&format!("http://127.0.0.1:5000{p}")).unwrap();
        assert_eq!(pick_request(&u("/_lou-desktop-pick/folder/s_path")), Some(("folder", "s_path")));
        assert_eq!(pick_request(&u("/_lou-desktop-pick/zip/s_path")), Some(("zip", "s_path")));
        assert_eq!(pick_request(&u("/_lou-desktop-pick/exe/s_path")), None);
        assert_eq!(pick_request(&u("/_lou-desktop-pick/folder/a%22b")), None);
        assert_eq!(pick_request(&u("/_lou-desktop-pick/folder/")), None);
        assert_eq!(pick_request(&u("/_lou-desktop-menu/save")), None);
    }

    #[test]
    fn only_known_menu_items_can_be_asked_for() {
        assert_eq!(menu_request(&"http://127.0.0.1:5000/_lou-desktop-menu/browser".parse().unwrap()), Some("browser"));
        assert_eq!(menu_request(&"http://127.0.0.1:5000/_lou-desktop-menu/reload".parse().unwrap()), None);
        assert_eq!(menu_request(&"http://127.0.0.1:5000/en/".parse().unwrap()), None);
        for id in MENU_KEYS {
            assert!(SHORTCUTS_JS.contains(&format!("'{id}'")), "{id} has a key");
        }
    }

    #[test]
    fn about_names_both_versions() {
        let t = about_text("0.1.0", &json!({"ok": true, "version": "0.13.0", "source": "bundled"}), "portable");
        assert!(t.starts_with("Lou Desktop 0.1.0 (pre-alpha, work in progress)\nLou 0.13.0\n"), "{t}");
        assert!(t.contains("Scoop"), "{t}");
        let t = about_text("0.1.0", &json!({"ok": true, "version": "0.13.1", "source": "updated"}), "app");
        assert!(t.contains("Lou 0.13.1 (a fix downloaded"), "{t}");
        assert!(about_text("0.1.0", &Value::Null, "app").contains("could not be read"));
    }
}
