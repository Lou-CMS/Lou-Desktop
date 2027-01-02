# Changelog

Each release of Lou Desktop has a section here. The release job publishes a version when this file has a
`## <version>` section for the version in `src-tauri/tauri.conf.json` and that version has no tag yet. Until then
changes collect under `## Unreleased`.

## 0.1.18

Still **pre-alpha, work in progress**: keep a copy of your `.lou` files.

### New

- A log file for finding out what went wrong: Help → Show log file (on a Mac, in the Lou Desktop menu). It notes
  errors, and when the app started, opened, saved and published, with the versions in use. Passwords, keys and page
  contents never go into it, and it is never sent anywhere. It takes
  about 4 MB at most (a new file at 1 MB, three old ones kept). Attach it when you report a problem.

### Changed

- Comes with [Lou 0.19.0](https://github.com/Lou-CMS/Lou/releases/tag/v0.19.0). A site's settings are data now:
  opening an older `.lou` file moves them from `site/config.php` to `site/config.json`, and the file has it from the
  next save. The pages stay the same. After that, Lou Desktop 0.1.16 and earlier can't open the file any more, and a
  server needs Lou 0.19 for it. Site folders (Git) stay as they are until you run `php lou migrate` there.
- Mistyped keys in the settings and in page files are reported when the site is built.
- A site in a format this version doesn't know says that Lou Desktop needs an update to open it.

## 0.1.16

Still **pre-alpha, work in progress**: keep a copy of your `.lou` files.

### Changed

- Comes with [Lou 0.17.0](https://github.com/Lou-CMS/Lou/releases/tag/v0.17.0). Templates get simpler helpers for list
  items (`$post->title()`), and sites made with an earlier Lou Desktop open as before.

### Fixed

- The check of sites from other people is stricter: more kinds of code in a template bring up the question
  "Do you trust this site?" before anything runs. Updating is recommended.

## 0.1.15

**Pre-alpha, work in progress.** Expect bugs and changes, keep a copy of your `.lou` files, and don't rely on it for a
website you can't afford to break yet. Please report what goes wrong in the [issues](https://github.com/Lou-CMS/Lou-Desktop/issues).

The first public release of Lou Desktop: edit a Lou website on your computer, without a server, and publish it as plain
files to any web host.

### New

- Sites are single `.lou` files (double-click to open), or plain folders for sites kept in Git
  (File → Open folder, Save as folder). One window per site.
- New site starts from a company site or a text-only blog.
- Import a site zip or a backup from a Lou server; export the website as a zip for any host. A .lou file holds the
  same site/ folder a Lou server uses, so it can be uploaded as the site zip when installing Lou on a server.
- The official plugins a site uses (Lightbox, Forms, Newsletter, Form uploads) are switched on when it opens.
- The same Lou admin as on a server, without logging in. Lou fixes of the bundled line come from Lou's signed
  releases (Check for updates).
- Publish to a folder, a zip file, FTP/FTPS, SFTP, GitHub Pages, GitLab Pages, Netlify or Cloudflare Pages. Only
  changed files are sent. Passwords and tokens are kept in the system's keychain, never in the site.
  A progress bar shows building and sending from the start, and Cancel stops it; the next try sends the rest.
- One Publish page: your changes with a preview of the whole site on the left, the places it goes to on the right. One
  button publishes to every ticked place, one after another. A place that missed something gets it with the next publish;
  "Publish everything" in its menu is there for when files on the server were changed or deleted by other means.
- Safe to open sites from other people: when a site's templates hold code a normal Lou site doesn't need, Lou Desktop
  asks before any of it runs. A saved password only ever goes to the server it was typed for, also when a site's file
  comes back with another server in it.
- FTPS checks the server's certificate, and SFTP asks about a server it doesn't know yet, before the password is sent.
- GitHub Pages: works at owner.github.io/repository/ too, starts with a new and empty repository, and is quick: pages
  and styles travel a hundred at a time, pictures several at once. The Publish page says which address the site has there.
  A domain of your own is a setting of that place: a site address in Settings alone never redirects GitHub's one.
- The top bar links to the copy on this computer and to the published site.
- The host gets its settings too: on Netlify and Cloudflare Pages the security headers and real redirects (_headers,
  _redirects); on Apache web hosts, with a tick box, the same in .htaccess plus the site's own not-found page.
- File → Keep history with the site…: the change history can travel in the .lou file (or the site's folder), so earlier
  versions can be undone on another computer too. Off by default.
- Lou Desktop updates itself from its signed GitHub releases (installer and AppImage); the portable zip and Scoop
  update the Scoop way.
- Windows x64 (installer or portable zip, Scoop), macOS Apple silicon and Intel, Linux x64 (AppImage or .deb).
  Not code-signed yet: Windows and macOS warn on the first start.
- Help → About Lou Desktop names the app's version and the Lou version sites open with.
- Links that open a new tab (the site name in the admin, previews) open in your browser, which sees the site but
  never the admin. Admin links opened that way stay in the site's window.
- Closing the last site window quits Lou Desktop.
- A tidier start window: recent sites show when they were opened; updates are one quiet line, with a card only
  when there is something to install (portable copies get the Scoop command and a download link).
- Connect Claude Desktop or another assistant app (Help → Connect an AI assistant): it works on the site open in
  Lou Desktop through Lou's MCP tools, and its changes wait on the Publish page. For Claude Desktop also as an add-on (.mcpb).
- Publish targets for a folder or a zip file have a Browse… button with the system's folder picker or save dialog.
- Recent sites: the 5 last opened. Right click one to open it, show it in its folder or remove it from the list.
- Comes with Lou 0.16.2.
