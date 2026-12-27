<?php

declare(strict_types=1);

namespace LouDesktop\Mcp;

use Lou\App;
use Lou\Bridge\McpServer;
use Lou\Bridge\Tools;
use LouDesktop\Gate;

/**
 * Lou Desktop's local MCP server: `lou-desktop mcp` (the app starts `php desktop.php mcp`) speaks MCP over stdio,
 * one JSON-RPC message per line, the way Claude Desktop and other assistant apps start local servers.
 *
 * It lists Lou's own MCP tools (Lou\Bridge\Tools) and passes each call to the site open in Lou Desktop, whose local
 * server runs it (SiteCall): the assistant works on what the person sees, and its changes wait on the Publish page there.
 * Nothing listens on the network for this: the assistant app starts this process, and it reaches a site window's
 * server with that window's MCP key (OpenSites, Gate::mcpAllowed).
 *
 * Which site: the one chosen with use_site, else the only open one, else the one in front. Once a call has gone to
 * a site, later calls stay with it (another window coming to the front doesn't move the assistant's work).
 */
final class Stdio
{
    private ?string $site = null;
    private string $client = '';

    public function __construct(private readonly OpenSites $sites, private readonly int $timeout = 600)
    {
    }

    /** @param resource $in @param resource $out */
    public function serve($in, $out): void
    {
        while (($line = fgets($in)) !== false) {
            if (trim($line) === '') {
                continue;
            }
            $msg = json_decode($line, true);
            if (!is_array($msg)) {
                $reply = self::error(null, -32700, 'Parse error: each line must be one JSON-RPC 2.0 message');
            } elseif (array_is_list($msg) && $msg !== []) {
                $reply = array_values(array_filter(array_map($this->message(...), $msg)));
                $reply = $reply === [] ? null : $reply;
            } else {
                $reply = $this->message($msg);
            }
            if ($reply !== null) {
                fwrite($out, json_encode($reply, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) . "\n");
                fflush($out);
            }
        }
    }

    /** @return array<string, mixed>|null */
    public function message(mixed $msg): ?array
    {
        if (!is_array($msg) || ($msg['jsonrpc'] ?? null) !== '2.0') {
            return self::error(null, -32600, 'Invalid request');
        }
        if (!isset($msg['method']) || !array_key_exists('id', $msg)) {
            return null; // notifications and responses need no answer
        }
        $id = $msg['id'];
        $params = is_array($msg['params'] ?? null) ? $msg['params'] : [];
        return match ((string) $msg['method']) {
            'initialize' => $this->initialize($id, $params),
            'ping' => self::result($id, (object) []),
            'tools/list' => self::result($id, ['tools' => self::tools()]),
            'tools/call' => $this->call($id, $params),
            default => self::error($id, -32601, 'Method not found: ' . substr((string) $msg['method'], 0, 80)),
        };
    }

    /** @param array<string, mixed> $params */
    private function initialize(mixed $id, array $params): array
    {
        $this->client = SiteCall::who($params['clientInfo']['title'] ?? $params['clientInfo']['name'] ?? null);
        return self::result($id, [
            'protocolVersion' => in_array($params['protocolVersion'] ?? '', McpServer::PROTOCOL_VERSIONS, true) ? $params['protocolVersion'] : McpServer::PROTOCOL_VERSIONS[0],
            'capabilities' => ['tools' => ['listChanged' => false]],
            'serverInfo' => ['name' => 'lou-desktop', 'title' => 'Lou Desktop', 'version' => App::VERSION],
            'instructions' => 'Lou Desktop: edit the Lou sites the person has open in the Lou Desktop app on this computer. '
                . 'You work on the open site (list_open_sites shows them, use_site picks one when several are open). Call describe_site first. '
                . 'All changes are staged: the person reviews them in Lou Desktop, on the Publish page, and publishes the site from there.',
        ]);
    }

    /** Lou's tools plus the two that pick a site. @return list<array<string, mixed>> */
    public static function tools(): array
    {
        $none = ['type' => 'object', 'properties' => new \stdClass(), 'required' => [], 'additionalProperties' => false];
        return array_merge([
            ['name' => 'list_open_sites', 'description' => 'The sites open in Lou Desktop right now, and which one you are working on. The other tools work on that one.', 'inputSchema' => $none],
            ['name' => 'use_site', 'description' => 'Work on another site that is open in Lou Desktop (its name from list_open_sites).',
                'inputSchema' => ['type' => 'object', 'properties' => ['name' => ['type' => 'string', 'description' => 'The site\'s name']], 'required' => ['name'], 'additionalProperties' => false]],
        ], Tools::definitions());
    }

    /** @param array<string, mixed> $params */
    private function call(mixed $id, array $params): array
    {
        $name = $params['name'] ?? null;
        $args = $params['arguments'] ?? $params['input'] ?? $params['args'] ?? array_diff_key($params, ['name' => 1, '_meta' => 1]);
        try {
            $text = match ($name) {
                'list_open_sites' => $this->listSites(),
                'use_site' => $this->useSite(is_array($args) && is_string($args['name'] ?? null) ? $args['name'] : ''),
                default => $this->forward(is_string($name) ? $name : '', $args),
            };
            return self::result($id, ['content' => [['type' => 'text', 'text' => $text]], 'isError' => false]);
        } catch (\RuntimeException $e) {
            // tool errors are results the model can read and act on, not protocol errors
            return self::result($id, ['content' => [['type' => 'text', 'text' => $e->getMessage()]], 'isError' => true]);
        }
    }

    private function listSites(): string
    {
        $open = $this->sites->all();
        if ($open === []) {
            return self::NONE_OPEN;
        }
        $lines = [];
        foreach ($open as $i => $s) {
            $lines[] = '- ' . $s['name'] . ($s['id'] === $this->site ? ' (you are working on this one)' : ($this->site === null && $i === 0 ? ' (in front; used unless you pick another)' : ''));
        }
        return "Open in Lou Desktop:\n" . implode("\n", $lines);
    }

    private function useSite(string $name): string
    {
        $match = array_values(array_filter($this->sites->all(), static fn (array $s): bool => mb_strtolower(trim($s['name'])) === mb_strtolower(trim($name))));
        if (count($match) !== 1) {
            throw new \RuntimeException(($match === [] ? "No open site is called \"$name\". " : "More than one open site is called \"$name\": ask the person to close the other one. ") . $this->listSites());
        }
        $this->site = $match[0]['id'];
        return 'Working on "' . $match[0]['name'] . '" now.';
    }

    private const NONE_OPEN = 'No site is open in Lou Desktop. Ask the person to open the site in Lou Desktop, then try again.';

    private function forward(string $tool, mixed $args): string
    {
        $note = '';
        if ($this->site !== null) {
            $site = $this->sites->find($this->site) ?? throw new \RuntimeException('The site you were working on was closed in Lou Desktop. Ask the person to open it again, or pick another with use_site. '
                . ($this->sites->all() === [] ? '' : $this->listSites()));
        } else {
            $open = $this->sites->all();
            $site = $open[0] ?? throw new \RuntimeException(self::NONE_OPEN);
            $this->site = $site['id'];
            if (count($open) > 1) {
                $note = 'Note: several sites are open in Lou Desktop; this is "' . $site['name'] . '" (the one in front). use_site picks another.' . "\n\n";
            }
        }
        $answer = $this->post($site, (string) json_encode(['tool' => $tool, 'arguments' => $args, 'client' => $this->client], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        if (!($answer['ok'] ?? false)) {
            throw new \RuntimeException((string) ($answer['error'] ?? 'Lou Desktop gave no answer.'));
        }
        $r = $answer['result'] ?? '';
        return $note . (is_string($r) ? $r : (string) json_encode($r, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /**
     * POST to the site window's local server. Plain HTTP/1.0 on 127.0.0.1: nothing to configure, no proxy.
     * @param array{name: string, port: int, mcp_key: string} $site
     * @return array<string, mixed>
     */
    private function post(array $site, string $body): array
    {
        $s = @stream_socket_client('tcp://127.0.0.1:' . $site['port'], $errno, $errstr, 5);
        if ($s === false) {
            throw new \RuntimeException('"' . $site['name'] . '" does not answer: is Lou Desktop still running? Ask the person to open the site again.');
        }
        stream_set_timeout($s, $this->timeout);
        fwrite($s, 'POST ' . Gate::MCP_PATH . " HTTP/1.0\r\nHost: 127.0.0.1:{$site['port']}\r\n" . Gate::MCP_HEADER . ": {$site['mcp_key']}\r\n"
            . "Content-Type: application/json\r\nContent-Length: " . strlen($body) . "\r\nConnection: close\r\n\r\n" . $body);
        $raw = (string) stream_get_contents($s);
        $timedOut = stream_get_meta_data($s)['timed_out'];
        fclose($s);
        [$head, $content] = explode("\r\n\r\n", $raw, 2) + [1 => ''];
        $status = (int) (explode(' ', $head)[1] ?? 0);
        $json = json_decode($content, true);
        if ($status !== 200 || !is_array($json)) {
            throw new \RuntimeException($timedOut ? 'Lou Desktop took too long to answer.' : 'Lou Desktop refused the call (HTTP ' . $status . '). Ask the person to open the site again.');
        }
        return $json;
    }

    private static function result(mixed $id, array|object $result): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
    }

    private static function error(mixed $id, int $code, string $message): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]];
    }
}
