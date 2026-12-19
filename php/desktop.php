<?php

declare(strict_types=1);

/*
 * Lou Desktop's PHP commands. The app (src-tauri) runs them with the bundled PHP; each prints one line of JSON:
 * {"ok": true, ...} or {"ok": false, "error": "message for the person"}.
 *
 *   php desktop.php open <site.lou> <working copy>    unpack and prepare; prints id, name, admin path
 *   php desktop.php save <working copy> <site.lou>    pack site/ + .lou/ back into the file
 *   php desktop.php export <working copy> <out.zip>   build and write a static zip
 *   php desktop.php new <site.lou>                    a new site from Lou's starter
 *   php desktop.php info <working copy>               name and admin path
 *   php desktop.php check                             PHP version and extensions (for the CI smoke test)
 */

use LouDesktop\Export;
use LouDesktop\SiteFile;
use LouDesktop\WorkingCopy;

if (PHP_SAPI !== 'cli') {
    exit(1);
}
require __DIR__ . '/autoload.php';

/** @param array<string, mixed> $data */
function out(array $data): never
{
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
    exit(($data['ok'] ?? false) ? 0 : 1);
}

$args = array_slice($argv, 1);
$arg = static fn (int $i): string => $args[$i] ?? throw new \LouDesktop\DesktopException('Missing argument ' . $i . ' for ' . ($args[0] ?? 'the command'));

try {
    switch ($args[0] ?? '') {
        case 'open':
            SiteFile::open($arg(1), $arg(2));
            out(['ok' => true] + (new WorkingCopy($arg(2)))->prepare());
        case 'save':
            $t = hrtime(true);
            $n = SiteFile::save($arg(1), $arg(2));
            out(['ok' => true, 'files' => $n, 'bytes' => (int) filesize($arg(2)), 'ms' => intdiv(hrtime(true) - $t, 1_000_000)]);
        case 'export':
            out(['ok' => true] + Export::zip(new WorkingCopy($arg(1)), $arg(2)));
        case 'new':
            SiteFile::create(LOU_DESKTOP_CORE . '/site', $arg(1));
            out(['ok' => true, 'file' => $arg(1)]);
        case 'info':
            $c = new WorkingCopy($arg(1));
            out(['ok' => true, 'name' => $c->name(), 'admin' => $c->app()->adminPath()]);
        case 'check':
            $want = ['pdo_sqlite', 'gd', 'curl', 'mbstring', 'zip', 'dom', 'openssl', 'sodium', 'ftp', 'exif', 'iconv', 'fileinfo'];
            $missing = array_values(array_filter($want, static fn (string $e): bool => !extension_loaded($e)));
            out(['ok' => $missing === [] && function_exists('imagewebp'), 'php' => PHP_VERSION, 'os' => PHP_OS_FAMILY,
                'missing' => $missing, 'webp' => function_exists('imagewebp'), 'extensions' => get_loaded_extensions()]);
        default:
            out(['ok' => false, 'error' => 'Usage: php desktop.php open|save|export|new|info|check …']);
    }
} catch (\Throwable $e) {
    out(['ok' => false, 'error' => $e->getMessage()]);
}
