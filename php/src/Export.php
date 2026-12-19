<?php

declare(strict_types=1);

namespace LouDesktop;

use Lou\Build\Builder;
use Lou\Build\StaticExport;
use Lou\View;

/**
 * Build the site and write it as a zip of plain static files, ready to upload to any web host.
 *
 * The working copy is in Lou's desktop profile, so the live build has no PHP in the first place; Lou's StaticExport
 * then keeps only what a static host can serve: no .htaccess, no previews or admin files, and from the endpoint
 * folder only what the pages link to (search index, scripts).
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
            $out = (new StaticExport($app))->write($tmp, $file);
            $t2 = hrtime(true);
            return [
                'file' => $file, 'pages' => $r['pages'], 'files' => $out['files'], 'bytes' => $out['bytes'],
                'build_ms' => intdiv($t1 - $t0, 1_000_000), 'zip_ms' => intdiv($t2 - $t1, 1_000_000), 'warnings' => $r['warnings'],
            ];
        } finally {
            Files::removeDir($tmp);
        }
    }
}
