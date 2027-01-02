<?php

declare(strict_types=1);

namespace LouDesktop;

/**
 * Lou Desktop's own log, <app data>/lou-desktop.log, which the app writes (src-tauri/src/log.rs) and PHP adds to for
 * what runs in the background: publishing. The same rules as there: one line per event, the person's folder as ~, and
 * nothing that looks like a password or a key. The app keeps it small.
 */
final class AppLog
{
    private const FILE = 'lou-desktop.log';
    private const MAX_LINE = 2000;

    public static function line(string $kind, string $text): void
    {
        $data = (string) getenv('LOU_DESKTOP_DATA');
        if ($data === '' || !is_dir($data)) {
            return;
        }
        // a log that can't be written never stops what it is about
        @file_put_contents("$data/" . self::FILE, gmdate('Y-m-d\TH:i:s\Z') . " $kind: " . self::clean($text) . "\n", FILE_APPEND);
    }

    /** A background process has nobody to tell about a fatal error, so the log is told. */
    public static function fatalErrors(string $kind): void
    {
        register_shutdown_function(static function () use ($kind): void {
            $e = error_get_last();
            if ($e !== null && ($e['type'] & (E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR)) !== 0) {
                self::line($kind, "stopped by an error: {$e['message']} in {$e['file']}:{$e['line']}");
            }
        });
    }

    public static function clean(string $text, ?string $home = null): string
    {
        $home ??= (string) (getenv('USERPROFILE') ?: getenv('HOME'));
        $text = mb_scrub($text, 'UTF-8');
        $text = implode(' | ', array_filter(array_map(trim(...), preg_split('/[\r\n]+/', $text) ?: []), static fn (string $l): bool => $l !== ''));
        if (strlen($home) > 3) {
            $text = str_replace([$home, str_replace('\\', '/', $home)], '~', $text);
        }
        $text = (string) preg_replace('~://[^\s/?#"\']*@~', '://[hidden]@', $text);
        $text = (string) preg_replace('/(?=[A-Za-z_-]*\d)[A-Za-z0-9_-]{32,}/', '[hidden]', $text);
        return mb_strlen($text, 'UTF-8') > self::MAX_LINE ? mb_substr($text, 0, self::MAX_LINE, 'UTF-8') . '…' : $text;
    }
}
