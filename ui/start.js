// The start window: new site, open a site, recent sites, app and Lou updates. Everything else happens in the site windows.
'use strict';

const invoke = window.__TAURI__.core.invoke;

function el(tag, props, ...children) {
  const node = Object.assign(document.createElement(tag), props || {});
  node.append(...children.filter((c) => c !== null && c !== undefined));
  return node;
}

// ------------------------------------------------------------------ recent sites

function when(secs) {
  if (!secs) return '';
  const d = new Date(secs * 1000);
  const day = (x) => new Date(x.getFullYear(), x.getMonth(), x.getDate()).getTime();
  const days = Math.round((day(new Date()) - day(d)) / 86400000);
  if (days === 0) return 'Today, ' + d.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
  if (days === 1) return 'Yesterday';
  return d.toLocaleDateString();
}

// the full path; when it doesn't fit, the middle goes: the drive and its first folder stay, then as much of the end as fits
function fitPath(node) {
  const path = node.dataset.path;
  const fits = (text) => { node.textContent = text; return node.scrollWidth <= node.clientWidth; };
  if (fits(path)) return;
  const head = (path.match(/^(?:[\\/]{2}[^\\/]+[\\/][^\\/]+[\\/]|[a-z]:[\\/](?:[^\\/]+[\\/])?|\/[^/]+\/)/i) || [''])[0];
  let from = head.length + 1;
  let to = path.length;
  while (from < to) {
    const mid = (from + to) >> 1;
    if (fits(head + '…' + path.slice(mid))) to = mid; else from = mid + 1;
  }
  // not half of an emoji or other character outside the basic plane
  if (/[\uDC00-\uDFFF]/.test(path[from] || '')) from++;
  node.textContent = head + '…' + path.slice(from);
}

function fitPaths() {
  document.querySelectorAll('#recent .path').forEach(fitPath);
}

function hue(name) {
  let h = 0;
  for (const ch of name) h = (h * 31 + ch.codePointAt(0)) % 360;
  return h;
}

async function showRecent() {
  const list = await invoke('recent_sites');
  const ul = document.getElementById('recent');
  ul.replaceChildren();
  for (const site of list) {
    const badge = el('span', { className: 'badge', ariaHidden: 'true' }, (site.name.trim()[0] || '?').toUpperCase());
    badge.style.setProperty('--hue', hue(site.name));
    const path = el('span', { className: 'path' });
    path.dataset.path = site.path;
    const b = el('button', { type: 'button', title: site.path },
      badge,
      el('span', { className: 'text' }, el('span', { className: 'name' }, site.name), path),
      el('span', { className: 'when' }, site.exists ? when(site.opened) : 'Not found'));
    const li = el('li', {}, b);
    if (site.exists) {
      b.addEventListener('click', () => invoke('open_recent', { path: site.path }));
    } else {
      // not `disabled`: a disabled button gets no right click, and a missing site is the one to remove
      li.className = 'missing';
      b.setAttribute('aria-disabled', 'true');
    }
    b.addEventListener('contextmenu', (e) => {
      e.preventDefault();
      siteMenu(site, b, e.clientX, e.clientY);
    });
    ul.append(li);
  }
  document.getElementById('recent-box').hidden = list.length === 0;
  fitPaths();
}

// right click (or the menu key) on a recent site: open, show in folder, remove from the list
let openMenu = null;

function closeMenu(focusBack) {
  if (!openMenu) return;
  const { menu, from } = openMenu;
  openMenu = null;
  menu.remove();
  if (focusBack) from.focus();
}

function siteMenu(site, from, x, y) {
  closeMenu(false);
  const item = (text, run, enabled = true) => {
    const b = el('button', { type: 'button', role: 'menuitem', disabled: !enabled }, text);
    b.addEventListener('click', () => { closeMenu(true); run(); });
    return b;
  };
  const menu = el('div', { className: 'menu', role: 'menu', ariaLabel: site.name },
    item('Open', () => invoke('open_recent', { path: site.path }), site.exists),
    item('Show in folder', () => invoke('show_recent', { path: site.path }).catch(() => {}), site.exists),
    el('hr'),
    item('Remove from list', () => invoke('forget_recent', { path: site.path })));
  document.body.append(menu);
  // the menu key opens it at the item, a click where the pointer is; either way inside the window
  if (!x && !y) { const r = from.getBoundingClientRect(); x = r.left + 24; y = r.bottom - 8; }
  menu.style.left = Math.min(x, innerWidth - menu.offsetWidth - 8) + 'px';
  menu.style.top = Math.min(y, innerHeight - menu.offsetHeight - 8) + 'px';
  openMenu = { menu, from };
  const items = [...menu.querySelectorAll('button:not(:disabled)')];
  items[0].focus();
  menu.addEventListener('keydown', (e) => {
    const i = items.indexOf(document.activeElement);
    if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
      e.preventDefault();
      items[(i + (e.key === 'ArrowDown' ? 1 : items.length - 1)) % items.length].focus();
    } else if (e.key === 'Escape' || e.key === 'Tab') {
      e.preventDefault();
      closeMenu(true);
    }
  });
}

addEventListener('mousedown', (e) => { if (openMenu && !openMenu.menu.contains(e.target)) closeMenu(false); });
addEventListener('blur', () => closeMenu(false));
addEventListener('resize', () => { closeMenu(false); fitPaths(); });
document.addEventListener('scroll', () => closeMenu(false), true);
// the webview's own menu (Back, Refresh, Save as, Print) means nothing here; text fields keep theirs
addEventListener('contextmenu', (e) => { if (!e.target.closest('input, textarea, code, pre')) e.preventDefault(); });

// ------------------------------------------------------------------ opening a site

async function showOpening() {
  const names = await invoke('opening_sites');
  document.body.classList.toggle('opening', names.length > 0);
  document.getElementById('opening').replaceChildren(...(names.length === 0 ? [] : [
    el('span', { className: 'icon', ariaHidden: 'true' }),
    el('div', {}, el('strong', {}, 'Opening ' + names.join(', ') + '…'),
      el('p', {}, 'The first time, Lou Desktop builds the whole site. With hundreds of pages that can take a while.')),
  ]));
}

// ------------------------------------------------------------------ updates
// One quiet line in the footer; a card above the recent sites only when there is something to do.
// App updates: a new Lou Desktop (shell, PHP and a newer Lou line). Lou updates: fixes of the bundled Lou's line.

const versions = { app: '', lou: '' };

function status(kind, text) {
  document.getElementById('status-icon').className = 'icon ' + kind;
  document.getElementById('status').textContent = text;
  document.getElementById('check').hidden = kind === 'checking';
}

function versionsText() {
  return ['Lou Desktop ' + versions.app, 'Lou ' + versions.lou].filter((v) => !v.endsWith(' ')).join(' · ');
}

function card(quiet, ...children) {
  const c = el('div', { className: quiet ? 'card quiet' : 'card' }, ...children);
  document.getElementById('cards').append(c);
  return c;
}

function cardTop(title, have) {
  return el('div', { className: 'top' }, el('strong', {}, title), have ? el('span', { className: 'have' }, 'You have ' + have) : null);
}

function button(text, onClick, secondary) {
  const b = el('button', { type: 'button', className: secondary ? 'secondary' : '' }, text);
  b.addEventListener('click', onClick);
  return b;
}

function appCard(a) {
  const notes = (a.notes || '').trim();
  const whatsNew = notes ? el('details', {}, el('summary', {}, 'What’s new'), el('p', { className: 'notes' }, notes)) : null;
  if (a.channel === 'app') {
    const msg = el('p', {}, 'Your open sites are saved and closed first. Lou Desktop restarts by itself.');
    const c = card(false, cardTop('Lou Desktop ' + a.latest + ' is ready', a.current), msg);
    const install = button('Install and restart', async () => {
      install.disabled = true;
      msg.textContent = 'Downloading and checking the signature…';
      try {
        await invoke('app_update');
      } catch (e) {
        msg.textContent = 'The update did not go through: ' + e;
        install.disabled = false;
      }
    });
    c.append(el('div', { className: 'row' }, install), whatsNew || '');
    return;
  }
  if (a.channel === 'portable') {
    const cmd = 'scoop update lou-desktop';
    const copy = button('Copy', async () => {
      try {
        await navigator.clipboard.writeText(cmd);
        copy.textContent = 'Copied';
      } catch (e) {
        window.getSelection().selectAllChildren(code);
      }
    }, true);
    const code = el('code', {}, cmd);
    card(false, cardTop('Lou Desktop ' + a.latest + ' is out', a.current),
      el('p', {}, 'This copy doesn’t update itself. Update it with Scoop, or download the new zip and unpack it over this folder.'),
      el('div', { className: 'row' }, code, copy, button('Download the zip', () => invoke('open_releases'), true)), whatsNew || '');
    return;
  }
  card(false, cardTop('Lou Desktop ' + a.latest + ' is out', a.current),
    el('p', {}, 'Install the new package to update.'),
    el('div', { className: 'row' }, button('Download the package', () => invoke('open_releases'), true)), whatsNew || '');
}

function coreCard(c) {
  const msg = el('p', {}, 'A fix for Lou ' + c.current + '. Your sites rebuild with it the next time you open them.');
  const update = button('Update Lou', async () => {
    update.disabled = true;
    msg.textContent = 'Downloading and checking the signature…';
    try {
      const u = await invoke('core_update');
      versions.lou = u.to;
      box.remove();
      status('ok', 'Up to date · ' + versionsText());
    } catch (e) {
      msg.textContent = 'The update did not go through: ' + e;
      update.disabled = false;
    }
  });
  const box = card(true, el('div', { className: 'top' }, el('div', {}, el('strong', {}, 'Lou ' + c.latest + ' is ready'), msg), update));
}

async function check() {
  status('checking', 'Checking for updates…');
  document.getElementById('cards').replaceChildren();
  const [app, core] = await Promise.allSettled([invoke('app_check'), invoke('core_check')]);
  if (app.status === 'fulfilled') versions.app = app.value.current;
  if (core.status === 'fulfilled') versions.lou = core.value.current;
  if (app.status === 'fulfilled' && app.value.newer) appCard(app.value);
  // a Lou fix is offered only when no new app is (the new app brings its own Lou)
  else if (core.status === 'fulfilled' && core.value.newer) coreCard(core.value);
  if (app.status === 'rejected' || core.status === 'rejected') {
    status('warn', 'Couldn’t check for updates. Are you online? · ' + versionsText());
  } else if (document.getElementById('cards').childElementCount > 0) {
    status('ok', versionsText());
  } else {
    // only fixes of the bundled Lou line are downloaded; a bigger Lou version needs a new app
    const next = core.value.beyond;
    status('ok', next ? versionsText() + ' · Lou ' + next + ' comes with the next Lou Desktop' : 'Up to date · ' + versionsText());
  }
}

async function showVersions() {
  try { versions.app = (await invoke('app_status')).version; } catch (e) { /* shown after the check */ }
  try { versions.lou = (await invoke('core_status')).version; } catch (e) { /* shown after the check */ }
}

document.getElementById('check').addEventListener('click', check);
// New site (the button, or File → New site): which starter site first, then where to save it
function chooseStarter(show) {
  document.getElementById('starters').hidden = !show;
  document.getElementById('new').setAttribute('aria-expanded', String(show));
  if (show) document.querySelector('#starters button').focus();
}
document.getElementById('new').addEventListener('click', () => chooseStarter(document.getElementById('starters').hidden));
document.getElementById('starters').addEventListener('click', (e) => {
  const b = e.target.closest('button');
  if (!b) return;
  chooseStarter(false);
  invoke('new_dialog', { starter: b.dataset.starter });
});
document.getElementById('starters').addEventListener('keydown', (e) => {
  if (e.key !== 'Escape') return;
  chooseStarter(false);
  document.getElementById('new').focus();
});
window.__TAURI__.event.listen('choose-starter', () => chooseStarter(true));
if (location.hash === '#new-site') chooseStarter(true);
document.getElementById('open').addEventListener('click', () => invoke('open_dialog'));
window.__TAURI__.event.listen('recent-changed', showRecent);
window.__TAURI__.event.listen('opening-changed', showOpening);
showOpening();
// the app tells the page while a site is dragged over the window, so it can show where to drop it
window.__TAURI__.event.listen('drop-hover', (e) => document.body.classList.toggle('dropping', e.payload === true));
showRecent();
showVersions().then(check);
