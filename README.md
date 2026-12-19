# Lou Desktop

Edit a [Lou](https://github.com/Lou-CMS/Lou) site on your own computer and export it as plain static files for any
web host. No PHP hosting, no install of PHP: the app ships its own.

**Status: phase 4 (publishing).** It opens a `.lou` file in its own window with Lou's admin, saves it back, and exports a
static zip. The working copy runs in Lou core's desktop profile (`'profile' => 'desktop'` in its `.env.php`): builds
have no PHP, the admin has no login screen and leaves out what needs a server, and the export is Lou's own static
export. Lou updates come from Lou's signed releases. Secrets go to the OS keychain. Publishing works to a folder, a zip, FTP/FTPS, SFTP, GitHub Pages, GitLab Pages, Netlify and Cloudflare Pages; S3 and app signing come later.

## How it works

```
Tauri window (system webview)  ──http──▶  bundled static PHP, php -S 127.0.0.1:<random port>
                                           php/router.php → Lou's admin (Lou core in lou/)
```

- **One window per site, one PHP server per window.** The window title is `<Site name> - Lou Desktop`.
- **`.lou` file** = a zip of `site/` (exactly what server Lou uses) and `.lou/` (the app's state for the site: its id
  for now). `.lou.zip` holds the same and opens the same way; a zip with `site/` one folder down (GitHub's
  "Download ZIP" of a client repository) opens too.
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

- **Publish to the web** is a screen in the admin's menu: Lou Desktop's own plugin (`php/plugins/publish/`),
  installed into every working copy's `local-plugins/` and kept on. Each site has its own list of places to
  publish to (targets, in `.lou/targets.json`, so they travel with the file; passwords go to the keychain). A
  publish runs in its own PHP process (`desktop.php deploy`), so the editor stays free. It builds the site into
  a temporary folder, hashes every file and compares them with the last publish to that target
  (`.lou/deploys/<target>.json`). Then it sends only new and changed files, with pages last, and removes only
  files an earlier publish put there. If sending stops halfway, the next publish carries on. Targets:
  - **a folder** or **a zip file** on this computer;
  - **FTP / FTPS** (PHP's ftp extension; FTPS encrypts but PHP does not check the server's certificate);
  - **SFTP** with a password or a private key (bundled [phpseclib](php/vendor/README.md)). The first publish
    remembers the server's host key fingerprint, and a changed one stops later publishes, like ssh does;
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
in each run's summary.

## Unsigned builds

macOS: the first time, System Settings → Privacy & Security → Open Anyway (or
`xattr -dr com.apple.quarantine "/Applications/Lou Desktop.app"`). Windows: SmartScreen → More info → Run anyway.

## License

MIT, see [LICENSE](LICENSE). Lou core is MIT; PHPMailer in Lou's `vendor-bundled/` is LGPL-2.1.
