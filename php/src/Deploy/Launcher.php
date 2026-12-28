<?php

declare(strict_types=1);

namespace LouDesktop\Deploy;

/**
 * Starts a deploy in its own PHP process (`desktop.php deploy <working copy> <target id>…`), so the site window's
 * server stays free for the editor while files go out (on Windows it has a single worker). The process inherits this
 * one's environment: the Lou core, the data folder, and the window's secrets token.
 */
final class Launcher
{
    public static function start(string $work, string ...$ids): void
    {
        foreach ($ids as $id) {
            if (!Targets::validId($id)) {
                throw new DeployException('Not a target id.');
            }
        }
        if ($ids === []) {
            throw new DeployException('Choose where to publish.');
        }
        $ids = array_values($ids);
        if ((new Status($work))->running()) {
            throw new DeployException('This site is being published already.');
        }
        (new Status($work))->forgetCancel();
        (new Status($work))->write(['state' => 'running', 'step' => 'start', 'target' => $ids[0], 'name' => (new Targets($work))->get($ids[0])['name'] ?? '']);
        $args = array_merge(
            [PHP_BINARY],
            php_ini_loaded_file() === false ? ['-n'] : [],
            ['-d', 'memory_limit=512M', '-d', 'max_execution_time=0', '-d', 'display_errors=0', dirname(__DIR__, 2) . '/desktop.php', 'deploy', $work, ...$ids],
        );
        $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
        if (PHP_OS_FAMILY === 'Windows') {
            // "start /B" returns at once and leaves the deploy running without a console window
            $cmd = 'start "" /B ' . implode(' ', array_map(self::winArg(...), $args));
            $p = proc_open($cmd, [0 => ['file', $null, 'r'], 1 => ['file', $null, 'w'], 2 => ['file', $null, 'w']], $pipes, $work, null, ['bypass_shell' => false]);
        } else {
            // sh backgrounds it and exits, so nothing here waits for the deploy
            $p = proc_open(['/bin/sh', '-c', 'exec "$@" </dev/null >/dev/null 2>&1 &', 'sh', ...$args],
                [0 => ['file', $null, 'r'], 1 => ['file', $null, 'w'], 2 => ['file', $null, 'w']], $pipes, $work);
        }
        if ($p === false) {
            throw new DeployException('Cannot start publishing.');
        }
        proc_close($p);
    }

    private static function winArg(string $a): string
    {
        return '"' . str_replace('"', '\\"', $a) . '"';
    }
}
