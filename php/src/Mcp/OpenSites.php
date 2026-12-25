<?php

declare(strict_types=1);

namespace LouDesktop\Mcp;

/**
 * The sites open in Lou Desktop right now, as the app writes them to <app data>/open-sites.json whenever a site
 * window opens, closes or comes to the front (src-tauri/src/lib.rs, write_open_sites):
 *
 *   {"sites": [{"id": "...", "name": "...", "file": "...", "port": 51234, "mcp_key": "...", "focused": <unix ms>}]}
 *
 * The file can be stale after a crash: a site whose server doesn't answer counts as closed (Stdio says so).
 */
final class OpenSites
{
    public const FILE = 'open-sites.json';

    public function __construct(private readonly string $dataDir)
    {
    }

    /** @return list<array{id: string, name: string, file: string, port: int, mcp_key: string, focused: int}> newest in front first */
    public function all(): array
    {
        $raw = is_file($f = $this->dataDir . '/' . self::FILE) ? json_decode((string) file_get_contents($f), true) : null;
        $out = [];
        foreach (is_array($raw['sites'] ?? null) ? $raw['sites'] : [] as $s) {
            if (is_array($s) && is_string($s['id'] ?? null) && $s['id'] !== '' && is_int($s['port'] ?? null) && is_string($s['mcp_key'] ?? null)) {
                $out[] = ['id' => $s['id'], 'name' => (string) ($s['name'] ?? 'Untitled site'), 'file' => (string) ($s['file'] ?? ''),
                    'port' => $s['port'], 'mcp_key' => $s['mcp_key'], 'focused' => (int) ($s['focused'] ?? 0)];
            }
        }
        usort($out, static fn (array $a, array $b): int => $b['focused'] <=> $a['focused']);
        return $out;
    }

    /** @return array{id: string, name: string, file: string, port: int, mcp_key: string, focused: int}|null */
    public function find(string $id): ?array
    {
        foreach ($this->all() as $s) {
            if ($s['id'] === $id) {
                return $s;
            }
        }
        return null;
    }
}
