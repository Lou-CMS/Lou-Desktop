// Help → Connect an AI assistant: adds Lou Desktop to Claude Desktop, or shows the command for other apps (src-tauri/src/mcp.rs).
'use strict';

const invoke = window.__TAURI__.core.invoke;
const $ = (id) => document.getElementById(id);

// on Windows the path has spaces more often than not: quote it for a command line
function commandLine(info) {
  const exe = /\s/.test(info.command) ? '"' + info.command + '"' : info.command;
  return [exe, ...info.args].join(' ');
}

function copyButton(button, text) {
  button.onclick = async () => {
    await navigator.clipboard.writeText(text);
    button.textContent = 'Copied';
    setTimeout(() => { button.textContent = 'Copy'; }, 2000);
  };
}

function showClaude(claude, error) {
  const add = $('claude-add');
  const addon = $('claude-addon');
  add.hidden = true;
  addon.hidden = $('claude-addon-text').hidden = !(claude && claude.installed && !claude.connected);
  if (error) {
    $('claude-state').textContent = '';
    $('claude-text').textContent = error;
    add.hidden = false;
    add.textContent = 'Try again';
  } else if (claude.connected) {
    $('claude-state').textContent = 'Connected';
    $('claude-text').textContent = 'Claude Desktop starts Lou Desktop when it needs it. If Claude doesn’t see it yet, quit Claude Desktop (also from the system tray or menu bar) and start it again. In a chat, ask Claude to work on your site.';
  } else if (claude.installed) {
    $('claude-state').textContent = 'Not connected';
    $('claude-text').textContent = 'Adds Lou Desktop to Claude Desktop’s list of local MCP servers. Your other settings there stay as they are.';
    add.hidden = false;
    add.textContent = 'Add to Claude Desktop';
  } else {
    $('claude-state').textContent = 'Not installed';
    $('claude-text').textContent = 'Claude Desktop isn’t installed for this user. Once it is, come back here to connect it.';
  }
}

async function load() {
  const info = await invoke('assistant_info');
  showClaude(info.claude);
  const line = commandLine(info);
  $('command').textContent = line;
  $('snippet').textContent = info.snippet;
  copyButton($('copy-command'), line);
  copyButton($('copy-snippet'), info.snippet);
}

$('claude-add').addEventListener('click', async () => {
  const add = $('claude-add');
  add.disabled = true;
  try {
    await invoke('claude_connect');
    showClaude((await invoke('assistant_info')).claude);
  } catch (e) {
    showClaude(null, String(e));
  } finally {
    add.disabled = false;
  }
});

$('claude-addon').addEventListener('click', async () => {
  const addon = $('claude-addon');
  addon.disabled = true;
  try {
    await invoke('claude_addon');
    $('claude-text').textContent = 'Claude Desktop now asks whether to install Lou Desktop. Choose Install there, then ask Claude in a chat to work on your site.';
  } catch (e) {
    $('claude-text').textContent = String(e);
  } finally {
    addon.disabled = false;
  }
});

load().catch((e) => { $('claude-text').textContent = String(e); });
