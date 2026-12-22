// Lou Desktop's add-on for Claude Desktop: starts the installed Lou Desktop as an MCP server on the same stdin and
// stdout. Its path comes from manifest.json, written when the add-on was made (LouDesktop\Mcp\Addon).
'use strict';

const { spawn } = require('child_process');
const { existsSync } = require('fs');

const program = process.argv[2] || '';
if (!existsSync(program)) {
  console.error('Lou Desktop is no longer at ' + program + '. Open it and install the add-on again: Help → Connect an AI assistant.');
  process.exit(1);
}
const child = spawn(program, ['mcp'], { stdio: 'inherit', windowsHide: true });
child.on('error', (e) => { console.error('Lou Desktop did not start: ' + e.message); process.exit(1); });
child.on('exit', (code) => process.exit(code === null ? 1 : code));
for (const signal of ['SIGINT', 'SIGTERM']) {
  process.on(signal, () => child.kill());
}
