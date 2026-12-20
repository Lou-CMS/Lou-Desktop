// The start window: new site, open a site, recent sites, app and Lou updates. Everything else happens in the site windows.
'use strict';

const invoke = window.__TAURI__.core.invoke;

async function showRecent() {
  const list = await invoke('recent_sites');
  const ul = document.getElementById('recent');
  ul.replaceChildren();
  for (const site of list) {
    const li = document.createElement('li');
    const b = document.createElement('button');
    b.type = 'button';
    const name = document.createElement('span');
    name.className = 'name';
    name.textContent = site.name;
    const path = document.createElement('span');
    path.className = 'path';
    path.textContent = site.exists ? site.path : site.path + ' (not found)';
    b.append(name, path);
    if (site.exists) {
      b.addEventListener('click', () => invoke('open_recent', { path: site.path }));
    } else {
      li.className = 'missing';
      b.disabled = true;
    }
    li.append(b);
    ul.append(li);
  }
  document.getElementById('recent-box').hidden = list.length === 0;
}

// Lou updates: fixes of the bundled Lou's line come straight from Lou's signed GitHub releases.
async function showCore() {
  try {
    const core = await invoke('core_status');
    document.getElementById('core').textContent = 'Lou ' + core.version + (core.source === 'updated' ? ' (updated)' : '');
  } catch (e) {
    document.getElementById('core').textContent = 'Lou';
  }
}

// App updates: a new Lou Desktop (shell, PHP and a newer Lou line) from its signed GitHub releases.
async function showApp() {
  try {
    const app = await invoke('app_status');
    document.getElementById('app').textContent = 'Lou Desktop ' + app.version;
  } catch (e) {
    document.getElementById('app').textContent = 'Lou Desktop';
  }
}

function sayApp(text, action) {
  const out = document.getElementById('app-result');
  out.replaceChildren(text);
  if (action) {
    out.append(action);
  }
}

// quiet: at start, say something only when there is a new version
async function checkApp(quiet) {
  try {
    const a = await invoke('app_check');
    if (a.newer) {
      const b = document.createElement('button');
      b.type = 'button';
      b.textContent = 'Install and restart';
      b.addEventListener('click', updateApp);
      sayApp('Lou Desktop ' + a.latest + ' is available. ', b);
    } else if (!quiet) {
      sayApp(a.channel === 'portable' ? 'Lou Desktop ' + a.current + ': update it with Scoop (scoop update lou-desktop) or a new zip.'
        : a.channel === 'package' ? 'Lou Desktop ' + a.current + ': new versions come as a new package from the Lou Desktop download page.'
        : 'Lou Desktop ' + a.current + ' is up to date.');
    }
  } catch (e) {
    if (!quiet) {
      sayApp('Could not check for a new Lou Desktop: ' + e);
    }
  }
}

async function updateApp(ev) {
  ev.target.disabled = true;
  sayApp('Downloading and checking the signature… Lou Desktop restarts when it is done.');
  try {
    await invoke('app_update');
  } catch (e) {
    sayApp('The update did not go through: ' + e);
    ev.target.disabled = false;
  }
}

function say(text, action) {
  const out = document.getElementById('core-result');
  out.replaceChildren(text);
  if (action) {
    out.append(action);
  }
}

async function checkCore() {
  const button = document.getElementById('check');
  button.disabled = true;
  say('Checking…');
  checkApp(false);
  try {
    const c = await invoke('core_check');
    if (c.newer) {
      const b = document.createElement('button');
      b.type = 'button';
      b.textContent = 'Update';
      b.addEventListener('click', updateCore);
      say('Lou ' + c.latest + ' is available. ', b);
    } else {
      say('Lou ' + c.current + ' is up to date.' + (c.beyond ? ' Lou ' + c.beyond + ' comes with a new version of Lou Desktop.' : ''));
    }
  } catch (e) {
    say('Could not check for updates: ' + e);
  } finally {
    button.disabled = false;
  }
}

async function updateCore(ev) {
  ev.target.disabled = true;
  say('Downloading and checking the signature…');
  try {
    const u = await invoke('core_update');
    say('Updated to Lou ' + u.to + '. Your sites are rebuilt with it the next time you open them.');
    showCore();
  } catch (e) {
    say('The update did not go through: ' + e);
  }
}

document.getElementById('check').addEventListener('click', checkCore);
document.getElementById('new').addEventListener('click', () => invoke('new_dialog'));
document.getElementById('open').addEventListener('click', () => invoke('open_dialog'));
window.__TAURI__.event.listen('recent-changed', showRecent);
// the app tells the page while a site is dragged over the window, so it can show where to drop it
window.__TAURI__.event.listen('drop-hover', (e) => document.body.classList.toggle('dropping', e.payload === true));
showRecent();
showApp();
showCore();
checkApp(true);
