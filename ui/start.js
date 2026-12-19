// The start window: new site, open a site, recent sites. Everything else happens in the site windows.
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

document.getElementById('new').addEventListener('click', () => invoke('new_dialog'));
document.getElementById('open').addEventListener('click', () => invoke('open_dialog'));
window.__TAURI__.event.listen('recent-changed', showRecent);
showRecent();
