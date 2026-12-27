<?php

declare(strict_types=1);

namespace LouDesktop\Mcp;

use Lou\App;
use Lou\Bridge\Tools;
use Lou\Db\Database;
use Lou\LouException;
use Lou\Problems\ProblemLog;

/**
 * One assistant tool call, run by a site window's local server (router.php, Gate::MCP_PATH).
 *
 * Lou's own MCP tools do the work, as on a server: every change goes to the assistant's draft, then to the Publish page, and
 * the person publishes it. The request is {"tool": "...", "arguments": {...}, "client": "<assistant's name>"}; the
 * answer {"ok": true, "result": ...} or {"ok": false, "error": "..."}, which Stdio turns into an MCP result.
 */
final class SiteCall
{
    /** @return array{ok: bool, result?: string|array<mixed>, error?: string} */
    public static function run(App $app, string $body, string $siteUrl): array
    {
        $in = json_decode($body, true);
        if (!is_array($in) || !is_string($in['tool'] ?? null)) {
            return ['ok' => false, 'error' => 'The request must be JSON with a tool name.'];
        }
        $who = self::who($in['client'] ?? null);
        $name = Tools::resolve($in['tool']);
        if ($name === null) {
            return ['ok' => false, 'error' => 'Unknown tool: ' . substr($in['tool'], 0, 80)];
        }
        try {
            return ['ok' => true, 'result' => (new Tools($app, new Database($app->databaseFile()), 'llm:' . $who, $siteUrl))->call($name, $in['arguments'] ?? [])];
        } catch (LouException $e) {
            // what assistants tried and could not do shows on the Site health page, as on a server
            if (!($name === 'read_site_file' && str_starts_with($e->getMessage(), 'No such file'))) {
                ProblemLog::for($app)->record(str_contains($e->getMessage(), 'Received: ') ? 'mcp-bad-arguments' : 'mcp-refused', 'mcp', $e->getMessage(),
                    ['tool' => $name, 'who' => $who], str_contains($e->getMessage(), 'Received: ') ? 'Arguments ' . Tools::shape($in['arguments'] ?? []) : '');
            }
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    /** The assistant's name as Lou shows it (Publish, history): what the client calls itself, tidied up. */
    public static function who(mixed $client): string
    {
        $name = trim((string) preg_replace('/[^A-Za-z0-9 ._-]+/', '', is_string($client) ? $client : ''));
        return $name === '' ? 'assistant' : substr($name, 0, 40);
    }
}
