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

// the last folders and the file, so the name of the site file shows even in a narrow window
function shortPath(path) {
  const parts = path.split(/[\\/]+/).filter(Boolean);
  return parts.slice(-3).join(' › ');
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
    const b = el('button', { type: 'button', title: site.path },
      badge,
      el('span', { className: 'text' }, el('span', { className: 'name' }, site.name), el('span', { className: 'path' }, shortPath(site.path))),
      el('span', { className: 'when' }, site.exists ? when(site.opened) : 'Not found'));
    const li = el('li', {}, b);
    if (site.exists) {
      b.addEventListener('click', () => invoke('open_recent', { path: site.path }));
    } else {
      li.className = 'missing';
      b.disabled = true;
    }
    ul.append(li);
  }
  document.getElementById('recent-box').hidden = list.length === 0;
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
    status('ok', 'Up to date · ' + versionsText());
  }
}

async function showVersions() {
  try { versions.app = (await invoke('app_status')).version; } catch (e) { /* shown after the check */ }
  try { versions.lou = (await invoke('core_status')).version; } catch (e) { /* shown after the check */ }
}

document.getElementById('check').addEventListener('click', check);
document.getElementById('new').addEventListener('click', () => invoke('new_dialog'));
document.getElementById('open').addEventListener('click', () => invoke('open_dialog'));
window.__TAURI__.event.listen('recent-changed', showRecent);
// the app tells the page while a site is dragged over the window, so it can show where to drop it
window.__TAURI__.event.listen('drop-hover', (e) => document.body.classList.toggle('dropping', e.payload === true));
showRecent();
showVersions().then(check);
