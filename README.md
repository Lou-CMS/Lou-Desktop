# Lou Desktop

Edit a [Lou](https://github.com/Lou-CMS/Lou) site on your own computer and export it as plain static files for any
web host. No PHP hosting, no install of PHP: the app ships its own.

> **Pre-alpha, work in progress.** Expect bugs and changes between versions. Keep a copy of your `.lou` files, and don't
> rely on it for a website you can't afford to break yet. Please report what goes wrong in the
> [issues](https://github.com/Lou-CMS/Lou-Desktop/issues).

It opens a site (a `.lou` file or a folder) in its own window with Lou's admin, saves it back, and exports a
static zip. The working copy runs in Lou core's desktop profile (`'profile' => 'desktop'` in its `.env.php`): builds
have no PHP, the admin has no login screen and leaves out what needs a server, and the export is Lou's own static
export. Lou updates come from Lou's signed releases. Secrets go to the OS keychain. Publishing works to a folder, a zip, FTP/FTPS, SFTP, GitHub Pages, GitLab Pages, Netlify and Cloudflare Pages; S3 and code signing come later. The app updates itself from its signed GitHub releases.

## How it works

```
Tauri window (system webview)  ──http──▶  bundled static PHP, php -S 127.0.0.1:<random port>
                                           php/router.php → Lou's admin (Lou core in lou/)
```

- **One window per site, one PHP server per window.** The window title is `<Site name> - Lou Desktop`.
- **`.lou` file** = a zip of `site/` (exactly what server Lou uses) and `.lou/` (the app's state for the site: its id
  for now). `.lou.zip` holds the same and opens the same way; a zip with `site/` one folder down (GitHub's
  "Download ZIP" of a client repository) opens too.
- **Site folders**, for sites kept as plain files, e.g. in Git (File → Open folder, or drop the folder on the start
  window). The folder is the one with `site/` in it; `.lou/` is written next to `site/`, nothing else in the folder
  is touched. The admin works on a working copy here too. Opening brings in what changed in the folder, Save and
  closing the window write what changed in Lou Desktop, and only files that differ. A file changed in both places
  takes the version of what you just did (opening: the folder's, saving: Lou Desktop's), and the other one goes to
  `var/recovered/<time>/` in the working copy, with a message. Commit `.lou/` too: it has the site's id, publish
  targets and what was last published, but no passwords.
- **Save as** (Ctrl/Cmd+Shift+S) writes the site to another `.lou` file, **Save as folder** into a folder that has no
  site yet. The window goes on with the new one, drafts and history included; the old one stays as last saved, and
  its working copy keeps what wasn't saved.
- **Other zips are imported, never written to.** Opening a server Lou backup or any other zip with a `site/` in it
  asks where to save a new `.lou` file and opens that. Only `site/` is taken (no database, `.env.php` or history).
  Backups protected with a password get a message saying to make one without.
- **Nothing is lost when the app stops.** The working copy remembers which version of the file it came from. If the
  file hasn't changed since, the next open carries on with the working copy, including changes made after the last
  save. If the file was changed elsewhere, the file wins and the unsaved changes are moved to
  `var/recovered/<time>/` in the working copy, with a message saying where.
- **Working copy.** Opening unpacks `site/` and `.lou/` into the app's data folder (`sites/<hash of the path>/`),
  laid out like a server install (`var/` for drafts, history and caches, `public/` for the local build). Save
  (Ctrl/Cmd+S) and closing the window pack it back: written next to the file first, then swapped in. If saving
  fails, the window stays open.
- **Local server security.** Only `Host: 127.0.0.1:<port>` is accepted (DNS rebinding), and every request needs a
  per-launch key, which the window's first address turns into an HttpOnly, SameSite=Strict cookie. Lou's own CSRF
  checks stay. The site windows get no access to the app's commands (Tauri capabilities); links to other sites open
  in your browser.
- **Export** (Ctrl/Cmd+E) builds the site into a temporary folder and zips it without Lou's endpoint folder and
  without any `.php` file.
- **Lou updates without a new app.** "Check for updates" in the start window asks GitHub for a newer release of the
  bundled Lou's own line (an app with Lou 0.12.0 takes 0.12.x fixes; 0.13 comes with an app update). The zip is
  checked the way Lou checks its own updates (Ed25519 signature with Lou's release key, every file against
  `release.json`) and unpacked into the app's data folder (`lou-core/<version>/`); `lou-core/current.json` names
  it. The newer of the downloaded and the bundled Lou is used, so an app update with a newer Lou takes over by
  itself. Sites opened afterwards get the plugins that came with that Lou and are rebuilt once.

- **Sites from other people**: a site's templates (and `site/config.php`, before Lou 0.19) are PHP, and opening a site runs them. So
  Lou Desktop first reads them with the check Lou uses for what assistants write (`php/src/SiteCode.php`). Normal
  sites pass and open right away; for any other it asks whether you trust the site before anything runs, and again
  when such a file changes. A saved password belongs to the server it was typed for: when a site's file comes back
  naming another server, it is not sent there.
- **Publish** is one page in the admin's menu, with the changes and the places they go to. The places are Lou Desktop's own plugin (`php/plugins/publish/`),
  installed into every working copy's `local-plugins/` and kept on. Each site has its own list of places to
  publish to (targets, in `.lou/targets.json`, so they travel with the file; passwords go to the keychain). A
  publish runs in its own PHP process (`desktop.php deploy`), so the editor stays free. It builds the site into
  a temporary folder, hashes every file and compares them with the last publish to that target
  (`.lou/deploys/<target>.json`). Then it sends only new and changed files, with pages last, and removes only
  files an earlier publish put there. If sending stops halfway, the next publish carries on. Targets:
  - **a folder** or **a zip file** on this computer;
  - **FTP / FTPS** (curl). With FTPS the server's certificate must be valid for its name; if it isn't (common on
    shared hosts), the person is asked before the password is sent, and again when the certificate changes;
  - **SFTP** with a password or a private key (bundled [phpseclib](php/vendor/README.md)). The first publish
    asks about the server's host key fingerprint before the password is sent, and a changed one stops later
    publishes, like ssh does;
  - **GitHub Pages** through the REST API (no Git needed): one commit per publish on `gh-pages` (or another
    branch) with only the changed files, plus `.nojekyll` and a `CNAME` for the site address. Needs a
    fine-grained token with Contents read and write. If a publish stops before the commit, the next one sends
    the same files again;
  - **GitLab Pages** (gitlab.com or a GitLab of your own) through the REST API: the files go into `public/` on
    the default branch (or another one), with a `.gitlab-ci.yml` that publishes that folder. Files already there
    with the same contents (Git blob ids) are skipped. Big publishes are split into commits of up to 30 MB;
    only the last one starts the Pages job. A `.gitlab-ci.yml` without Lou Desktop's first line is left alone.
    Needs a project access token with the api scope and the Maintainer role;
  - **Netlify** with file digest deploys (as the Netlify CLI does): every publish is a new deploy listing all
    files with their SHA-1, and only the ones Netlify lacks are uploaded. Earlier deploys stay for rollback.
    Needs a personal access token and an existing site;
  - **Cloudflare Pages** with Direct Upload (as Wrangler does): files are hashed the way Cloudflare does it
    (BLAKE3 of the base64 contents plus the extension, `php/src/Deploy/Blake3.php`), only missing ones are
    uploaded in bundles, then a deployment is made from the full list. The project is created if missing.
    Files up to 25 MB. Needs the account ID and an API token with Cloudflare Pages: Edit.

  Netlify and Cloudflare compare files themselves (`WholeSite` transports): the engine hands them every file
  and they name what to upload. S3 and R2 come later.
- **Secrets** (deploy passwords, API tokens) never go into the site or its `.lou` file. They live in the OS
  keychain (Windows Credential Manager, macOS Keychain, Linux Secret Service). PHP can't reach the keychain
  itself, so the app runs a small broker on 127.0.0.1 (`src-tauri/src/secrets.rs`) and gives each site
  window's PHP server its own token, tied to that site's id. A site can only reach its own secrets, and the
  site windows can't reach the broker at all. Where there is no keychain (a Linux desktop without Secret
  Service), secrets go to an encrypted file in the app's data folder instead (`secrets/<site id>.json`, sealed
  with a key in `secrets/key`). PHP side: `LouDesktop\Secrets::forSite($workDir)`. A copy of a `.lou` file
  keeps the site id, so it shares the secrets.
- **Assistants (MCP).** `lou-desktop mcp` is a local MCP server over stdio for Claude Desktop and other
  assistant apps; Help → Connect an AI assistant adds it to Claude Desktop's `claude_desktop_config.json` (a copy
  of the old file stays next to it as `.json.bak`) or shows the command for other apps. That process opens no
  window: it runs the bundled PHP with `desktop.php mcp` (`php/src/Mcp/Stdio.php`), which lists Lou's own MCP
  tools plus `list_open_sites` and `use_site`, and passes each call to a site window's PHP server
  (`POST /_lou-desktop/mcp`, run by `Mcp/SiteCall.php`). The app keeps the open sites in
  `<app data>/open-sites.json` (site id, name, port, and a per-launch MCP key for each window's server). That
  endpoint wants the key in a header and refuses anything with an `Origin` header, so no web page gets in. As
  on a server, the assistant works in its own draft and its changes wait on the Publish page. It works on the only open
  site, or the one in front, and stays with it; a closed site is reported, not swapped for another.

## Install

From the [latest release](https://github.com/Lou-CMS/Lou-Desktop/releases/latest):

| System | File |
|---|---|
| Windows 10/11 x64 | `…_windows-x64-setup.exe` (installer), or `…_windows-x64-portable.zip` (unzip and run) |
| macOS 11+ Apple silicon | `…_macos-arm64.dmg` |
| macOS 11+ Intel | `…_macos-x64.dmg` |
| Linux x64 | `…_linux-x64.AppImage`, or `…_linux-x64.deb` (needs `libwebkit2gtk-4.1-0`) |

On Windows, Lou Desktop runs in Microsoft Edge WebView2. Windows 10 and 11 normally have it; LTSC and N editions
don't. The installer adds it when it's missing, but the portable zip and Scoop can't: there, install the Evergreen
WebView2 Runtime from Microsoft first, as administrator so it works for every account (the app says so if it's
missing).

With [Scoop](https://scoop.sh) on Windows:

```sh
scoop bucket add lou https://github.com/Lou-CMS/Lou-Desktop
scoop install lou/lou-desktop
```

`SHA256SUMS` in each release lists every file's checksum.

**Updates.** The start window checks for a new Lou Desktop when it opens (and on Check for updates): the installer
and the AppImage download it, check its signature (Tauri's updater, ed25519 key; public half in
`tauri.conf.json`) and restart. The portable zip and Scoop installs (a `.portable` file next to the program) and the
`.deb` don't update themselves: Scoop, a new zip or a new package does. Lou fixes of the bundled line still come in
between, from Lou's own signed releases.

**Logs.** `lou-desktop.log` in the app's data folder (Help → Show log file) has one line per event, from the app
(`src-tauri/src/log.rs`) and from publishing (`php/src/AppLog.php`): starts, opens, saves, publishes, and every error a
person saw. The home folder is written as `~`, and logins in addresses and anything that looks like a key are left out;
names of sites and files are in it. At 1 MB it moves to `lou-desktop.log.1`, and three old
ones are kept (about 4 MB in all). Lou's own errors for a site are in that
site's working copy, `sites/<id>/var/logs/`; the log names the id.

## Known issues

- **Windows 10: the menu bar can turn light in dark mode** after the window is resized. It starts dark, and stays
  dark on some machines (a Windows 10 LTSC VM) but not others with the same Windows. The app names each window's
  theme and repaints the bar after a resize, which wasn't enough everywhere. The menus still work.

## Releases

A release is a version bump merged to main, like Lou's: set the version in `src-tauri/tauri.conf.json` and
`src-tauri/Cargo.toml` (a test checks they match) and rename `## Unreleased` in `CHANGELOG.md` to `## <version>`.
On that push the workflow's release job tags `v<version>` and publishes a GitHub release with the installers, the
portable zip, the update files with their signatures, `latest.json` (what installed apps read),
`SHA256SUMS` and the Scoop manifest, which it also commits to `bucket/lou-desktop.json` on main. Nobody pushes
tags. The release notes are the version's changelog section (`php php/release.php notes`).

Test builds handed out before a release bump the patch version too (0.1.1, 0.1.2, …), so the version in the
window title always names one build. While the changelog says `## Unreleased`, nothing is released.

The update files are signed with the `TAURI_SIGNING_PRIVATE_KEY` and `TAURI_SIGNING_PRIVATE_KEY_PASSWORD`
secrets; the matching public key is `plugins.updater.pubkey` in `src-tauri/tauri.conf.json`. Make the pair on your
own computer with `php php/UpdaterKey.php` (plain PHP with sodium, the same format as `cargo tauri signer
generate`; it prints the keys and writes nothing). The release job refuses while the public key is empty. Without it the builds still work but make no update files, and the release job
refuses. Losing the key means installed apps can't take updates any more: keep a copy somewhere safe.

## Repository

| Folder | What |
|---|---|
| `src-tauri/` | The shell (Rust, Tauri 2): windows, menu, dialogs, file association, starting PHP |
| `ui/` | The start window (new site, open, recent sites): plain HTML/CSS/JS |
| `php/` | Lou Desktop's PHP: `desktop.php` (open, save, export, new, deploy), `router.php` (local server), `src/Deploy/` (publishing), `plugins/publish/` (the Publish screen), `vendor/` (phpseclib), tests |
| `php-build/craft.yml` | The static PHP recipe for [static-php-cli](https://static-php.dev) |
| `lou/` | Lou core, pinned as a submodule (a release tag) |

## Develop

Needs Rust (stable), the Tauri CLI (`cargo install tauri-cli --version "^2" --locked`), PHP 8.3+ on your PATH for
development, and on Linux the WebKitGTK packages (`libwebkit2gtk-4.1-dev` and friends, see the workflow).

```sh
git submodule update --init
php php/tests/run.php                       # PHP tests (add --json --bench=500 for timings)
mkdir -p src-tauri/binaries
cp "$(command -v php)" src-tauri/binaries/lou-php-$(rustc -vV | sed -n 's/host: //p')   # dev stand-in for the static PHP
cd src-tauri && cargo tauri dev -- -- "/path/to/My site.lou"
```

Debug builds use your system PHP with its `php.ini`; release builds run the bundled static PHP with `-n`.
The CI workflow builds the static PHP, runs the tests with it on every platform, and builds the installers
(Windows NSIS, macOS `.app`/`.dmg` for Apple Silicon and Intel, Linux AppImage and `.deb`). Timings and sizes are
in each run's summary, and every run's files (named like the release files) are its artifacts.
Pull requests build Windows only; a release, or starting the workflow by hand, builds them all.

## Unsigned builds

macOS: the first time, System Settings → Privacy & Security → Open Anyway (or
`xattr -dr com.apple.quarantine "/Applications/Lou Desktop.app"`). Windows: SmartScreen → More info → Run anyway.

## License

MIT, see [LICENSE](LICENSE). Lou core is MIT; PHPMailer in Lou's `vendor-bundled/` is LGPL-2.1.
