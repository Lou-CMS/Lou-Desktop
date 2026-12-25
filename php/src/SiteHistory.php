<?php

declare(strict_types=1);

namespace LouDesktop;

use Lou\Bridge\PathPolicy;

/**
 * "Keep history with the site": the change history (what each publish changed, for undo) normally stays in the
 * working copy (var/history), so the .lou file stays small. With this switch on (SiteState::keepHistory, so it travels
 * with the site) every save puts a copy into .lou/history, and opening the site brings it back, on any computer.
 */
final class SiteHistory
{
    private readonly string $local;
    private readonly string $kept;

    public function __construct(private readonly string $dir)
    {
        $this->local = "$dir/var/history";
        $this->kept = "$dir/.lou/history";
    }

    /** Before a save: .lou/history becomes what var/history holds, or goes away with the switch off. */
    public function gather(): void
    {
        if (!SiteState::load($this->dir)->keepHistory) {
            Files::removeDir($this->kept);
            return;
        }
        $this->bringIn();   // entries the folder got from another computer meanwhile
        $have = self::ids($this->local);
        foreach (array_diff(self::ids($this->kept), $have) as $id) {
            Files::removeDir("$this->kept/$id");   // Lou dropped it: over its limit
        }
        foreach ($have as $id) {
            self::copyEntry("$this->local/$id", "$this->kept/$id");
        }
    }

    /** After opening: entries in .lou/history that this copy doesn't have yet. */
    public function bringIn(): void
    {
        if (!SiteState::load($this->dir)->keepHistory) {
            return;
        }
        // older ones than the oldest here were dropped by Lou's limit, unless there is nothing here at all
        $have = self::ids($this->local);
        foreach (array_diff(self::ids($this->kept), $have) as $id) {
            if ($have === [] || $id > $have[0]) {
                self::copyEntry("$this->kept/$id", "$this->local/$id");
            }
        }
    }

    /** @return array{entries: int, bytes: int} what the switch adds to the site's file, before compression */
    public function size(): array
    {
        $bytes = 0;
        foreach (Files::listFiles($this->local) as $rel) {
            $bytes += (int) filesize("$this->local/$rel");
        }
        return ['entries' => count(self::ids($this->local)), 'bytes' => $bytes];
    }

    /** @return list<string> oldest first */
    private static function ids(string $dir): array
    {
        $out = [];
        foreach (is_dir($dir) ? (scandir($dir) ?: []) : [] as $id) {
            if (preg_match('/^[0-9]{8}-[0-9]{6}-[a-f0-9]{6}$/', $id) && is_file("$dir/$id/entry.json")) {
                $out[] = $id;
            }
        }
        sort($out);
        return $out;
    }

    /**
     * One entry, only what changed. The history may come from someone else's file, and undoing writes to the paths the
     * entry names: an entry naming anything but plain site paths is left out.
     */
    private static function copyEntry(string $from, string $to): void
    {
        $entry = json_decode((string) file_get_contents("$from/entry.json"), true);
        if (!is_array($entry) || ($entry['id'] ?? null) !== basename($from) || !is_array($entry['files'] ?? null)) {
            return;
        }
        try {
            foreach (array_keys($entry['files']) as $path) {
                if (PathPolicy::normalise((string) $path) !== (string) $path) {
                    return;
                }
            }
        } catch (\Throwable) {
            return;
        }
        foreach (array_keys($entry['files']) as $path) {
            foreach (['before', 'after'] as $side) {
                self::copyFile("$from/$side/$path", "$to/$side/$path");
            }
        }
        self::copyFile("$from/entry.json", "$to/entry.json");   // last: without it the entry doesn't count
    }

    private static function copyFile(string $from, string $to): void
    {
        if (!is_file($from) || is_link($from) || (is_file($to) && filesize($to) === filesize($from) && hash_file('sha256', $to) === hash_file('sha256', $from))) {
            return;
        }
        Files::ensureDir(dirname($to));
        if (!@copy($from, $to)) {
            throw new DesktopException("Cannot copy the history to $to");
        }
    }
}
