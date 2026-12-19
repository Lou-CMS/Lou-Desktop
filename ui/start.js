// The start window: new site, open a site, recent sites, Lou updates. Everything else happens in the site windows.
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
showRecent();
showCore();
