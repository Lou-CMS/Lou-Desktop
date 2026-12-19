<?php

declare(strict_types=1);

namespace LouDesktop;

use Lou\Build\Builder;
use Lou\View;

/**
 * Build the site and write it as a zip of plain static files, ready to upload to any web host.
 *
 * Phase 1 spike: the build is server Lou's live build into a temporary folder, minus the endpoint folder (admin,
 * forms, MCP) and every .php file. The desktop profile in Lou core (phase 2) will build without them in the
 * first place and add 404.html / meta-refresh redirects for hosts without .htaccess.
 */
final class Export
{
    /** @return array{file: string, pages: int, files: int, bytes: int, build_ms: int, zip_ms: int, warnings: list<string>} */
    public static function zip(WorkingCopy $copy, string $file): array
    {
        $app = $copy->app();
        $tmp = $app->varDir . '/desktop-export-' . bin2hex(random_bytes(4));
        $t0 = hrtime(true);
        try {
            $r = (new Builder($app))->build(View::MODE_LIVE, $tmp);
            $t1 = hrtime(true);
            $endpoint = trim((string) ($app->config['endpoint_dir'] ?? '_lou'), '/');
            $part = dirname($file) . '/.' . basename($file) . '.' . bin2hex(random_bytes(4)) . '.tmp';
            $zip = new \ZipArchive();
            if ($zip->open($part, \ZipArchive::CREATE | \ZipArchive::EXCL) !== true) {
                throw new DesktopException("Cannot write $file");
            }
            $count = 0;
            foreach (Files::listFiles($tmp) as $rel) {
                if (self::serverOnly($rel, $endpoint)) {
                    continue;
                }
                $zip->addFile("$tmp/$rel", $rel);
                $count++;
            }
            if (!$zip->close()) {
                @unlink($part);
                throw new DesktopException("Cannot finish writing $file. Is the disk full?");
            }
            Files::replace($part, $file);
            $t2 = hrtime(true);
            return [
                'file' => $file, 'pages' => $r['pages'], 'files' => $count, 'bytes' => (int) filesize($file),
                'build_ms' => intdiv($t1 - $t0, 1_000_000), 'zip_ms' => intdiv($t2 - $t1, 1_000_000), 'warnings' => $r['warnings'],
            ];
        } finally {
            Files::removeDir($tmp);
        }
    }

    /** Files a static host can't use: Lou's endpoint folder and PHP files. */
    public static function serverOnly(string $rel, string $endpoint): bool
    {
        return ($endpoint !== '' && ($rel === $endpoint || str_starts_with($rel, "$endpoint/"))) || str_ends_with(strtolower($rel), '.php');
    }
}
