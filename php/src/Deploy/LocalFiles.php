<?php

declare(strict_types=1);

namespace LouDesktop\Deploy;

use Lou\App;
use Lou\Build\StaticExport;
use Lou\Support\Fs;

/**
 * The files the next deploy would send, for "Publish changes (12)". The working copy's own live build (public/) holds
 * exactly what a deploy builds, so its files are compared with what each target got last. Their hashes are kept in
 * var/deploy-files.json until the next build: reading a thousand files for every look at the Publish page is slow.
 */
final class LocalFiles
{
    public function __construct(private readonly App $app)
    {
    }

    /**
     * @param ?SubFolder $sub as a target with its site one folder down gets them
     * @return array<string, string>|null relative path => sha256; null while there is no finished build
     */
    public function hashes(?SubFolder $sub = null): ?array
    {
        $live = $this->app->varDir . '/live.json';
        $build = is_file($live) ? (string) (json_decode((string) file_get_contents($live), true)['build'] ?? '') : '';
        $dir = $this->app->outputDir();
        if ($build === '' || !is_file("$dir/index.html")) {
            return null;
        }
        $file = $this->app->varDir . '/deploy-files' . ($sub === null ? '' : '-' . $sub->key()) . '.json';
        $saved = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        if (is_array($saved) && ($saved['build'] ?? null) === $build && is_array($saved['files'] ?? null)) {
            return $saved['files'];
        }
        $files = [];
        foreach ((new StaticExport($this->app))->files($dir) as $rel) {
            $files[$rel] = $sub !== null && SubFolder::touches($rel)
                ? hash('sha256', $sub->contents($rel, (string) file_get_contents("$dir/$rel")))
                : (string) hash_file('sha256', "$dir/$rel");
        }
        Fs::writeJson($file, ['build' => $build, 'files' => $files]);
        return $files;
    }

    /**
     * The files one target gets: hashes() plus what its kind of host needs (HostFiles).
     * @param array<string, string> $files from hashes()
     * @param array<string, mixed> $target
     * @return array<string, string>
     */
    public function forTarget(array $files, array $target): array
    {
        $sub = SubFolder::for($target, $this->app);
        if ($sub !== null) {
            $files = $this->hashes($sub) ?? $files;
        }
        return array_map(static fn (string $s): string => hash('sha256', $s), HostFiles::for($target, $this->app, $this->app->outputDir())) + $files;
    }

    /**
     * What a deploy would change at a target that got $sent the last time.
     * @param array<string, string> $files from hashes()
     * @param array<string, string> $sent the target's manifest
     * @return array{send: int, remove: int}
     */
    public static function changes(array $files, array $sent): array
    {
        return ['send' => count(array_diff_assoc($files, $sent)), 'remove' => count(array_diff_key($sent, $files))];
    }
}
