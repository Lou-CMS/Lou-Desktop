<?php

declare(strict_types=1);

/*
 * Lou Desktop's PHP commands. The app (src-tauri) runs them with the bundled PHP; each prints one line of JSON:
 * {"ok": true, ...} or {"ok": false, "error": "message for the person"}.
 *
 *   php desktop.php open <site.lou> <working copy> [<yes>]
 *                                                     unpack (or resume the copy) and prepare; prints id, name, admin
 *                                                     path, or "ask" when the site has code to ask about first
 *                                                     (see SiteCode); <yes> is that question's token
 *   php desktop.php import <any.zip> <new.lou>        a new .lou from a server Lou backup or a site zip
 *   php desktop.php save <working copy> <site.lou>    pack site/ + .lou/ back into the file
 *                                                     (<site.lou> can also be a folder with site/ in it, see SiteFolder)
 *   php desktop.php save-as <working copy> <target>   write the site to another .lou file, or into a folder without a site
 *   php desktop.php copy <copy> <new copy> <target>   the working copy again, for the file or folder save-as wrote
 *   php desktop.php export <working copy> <out.zip>   build and write a static zip
 *   php desktop.php new <site.lou>                    a new site from Lou's starter
 *   php desktop.php info <working copy>               name and admin path
 *   php desktop.php deploy <working copy> <target id>… publish to targets, one after another (the Publish page starts it)
 *   php desktop.php core                              the Lou in use (bundled or updated) and its version
 *   php desktop.php core-check                        is there a newer Lou of the same line (GitHub)?
 *   php desktop.php core-update                       download, verify and switch to it (see CoreUpdates)
 *   php desktop.php check                             PHP version and extensions (for the CI smoke test)
 *   php desktop.php mcp                               MCP over stdio for assistant apps (`lou-desktop mcp`, see Mcp\Stdio)
 */

use Lou\Http\CurlHttpClient;
use LouDesktop\AppLog;
use LouDesktop\CoreUpdates;
use LouDesktop\Deploy\Deployer;
use LouDesktop\Secrets;
use LouDesktop\Export;
use LouDesktop\SiteCode;
use LouDesktop\SiteFile;
use LouDesktop\SiteFolder;
use LouDesktop\SiteHistory;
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

if (($args[0] ?? '') === 'mcp') {
    // not one JSON line: a conversation on stdin/stdout until the assistant app closes it
    $data = (string) getenv('LOU_DESKTOP_DATA');
    if ($data === '') {
        fwrite(STDERR, "LOU_DESKTOP_DATA is not set.\n");
        exit(1);
    }
    (new \LouDesktop\Mcp\Stdio(new \LouDesktop\Mcp\OpenSites($data)))->serve(STDIN, STDOUT);
    exit(0);
}

try {
    switch ($args[0] ?? '') {
        case 'open':
            $copy = new WorkingCopy($arg(2));
            $code = new SiteCode($arg(2));
            $yes = $args[3] ?? '';
            // before the copy is touched, and again on what is about to run: names in a zip can differ from the
            // files they become, and a copy may be older than this check
            $resumed = !is_dir($arg(1)) && $copy->canResume($arg(1));
            $ask = $resumed ? null : $code->ask(is_dir($arg(1)) ? SiteCode::inFolder($arg(1)) : SiteCode::inFile($arg(1)), $yes);
            if ($ask !== null) {
                out(['ok' => true, 'ask' => $ask]);
            }
            $check = static function () use ($code, $arg, $yes): void {
                $ask = $code->ask(SiteCode::inFolder($arg(2)), $yes);
                if ($ask !== null) {
                    out(['ok' => true, 'ask' => $ask]);
                }
            };
            if (is_dir($arg(1))) {
                $r = (new SiteFolder($arg(1), $arg(2)))->open();
                $check();
                out(['ok' => true, 'resumed' => $r['changed'] === 0, 'recovered' => $r['aside']] + $copy->prepare());
            }
            $recovered = null;
            if (!$resumed) {
                // the file changed since this copy last saw it: it wins, but unsaved changes in the copy are kept aside
                if (\Lou\SiteConfig::nameIn($arg(2) . '/site') !== null && $copy->unsaved()) {
                    $recovered = $copy->keepUnsaved();
                }
                SiteFile::open($arg(1), $arg(2));
                $copy->siteChanged();
            }
            $check();
            $prepared = $copy->prepare();
            if (!$resumed) {
                $copy->markSaved($arg(1));
            }
            out(['ok' => true, 'resumed' => $resumed, 'recovered' => $recovered] + $prepared);
        case 'import':
            SiteFile::import($arg(1), $arg(2));
            out(['ok' => true, 'file' => $arg(2)]);
        case 'save':
            $t = hrtime(true);
            (new SiteHistory($arg(1)))->gather();
            if (is_file($arg(1) . '/var/desktop-folder.json')) {
                $r = (new SiteFolder($arg(2), $arg(1)))->save();
                $build = null;
                if ($r['changed'] > 0) {
                    // the site is saved either way; a template broken by hand in the folder only stops the local build
                    try {
                        (new WorkingCopy($arg(1)))->prepare();
                    } catch (\Throwable $e) {
                        $build = $e->getMessage();
                    }
                }
                out(['ok' => true, 'build_error' => $build, 'files' => $r['written'], 'changed' => $r['changed'], 'recovered' => $r['aside'], 'held' => $r['held'], 'ms' => intdiv(hrtime(true) - $t, 1_000_000)]);
            }
            $n = SiteFile::save($arg(1), $arg(2));
            (new WorkingCopy($arg(1)))->markSaved($arg(2));
            out(['ok' => true, 'files' => $n, 'bytes' => (int) filesize($arg(2)), 'ms' => intdiv(hrtime(true) - $t, 1_000_000)]);
        case 'save-as':
            (new SiteHistory($arg(1)))->gather();
            is_dir($arg(2)) ? (new SiteFolder($arg(2), $arg(1)))->create() : SiteFile::save($arg(1), $arg(2));
            out(['ok' => true]);
        case 'copy':
            $copy = new WorkingCopy($arg(2));
            (new WorkingCopy($arg(1)))->copyTo($arg(2));
            is_dir($arg(3)) ? (new SiteFolder($arg(3), $arg(2)))->open() : $copy->markSaved($arg(3));
            out(['ok' => true]);
        case 'export':
            out(['ok' => true] + Export::zip(new WorkingCopy($arg(1)), $arg(2)));
        case 'new':
            // the same starter sites as Lou's web installer; the start window's cards send these ids
            $starter = $args[2] ?? 'example';
            $starters = \Lou\Setup\Starters::all(LOU_DESKTOP_CORE);
            SiteFile::create($starters[$starter]['dir'] ?? throw new \LouDesktop\DesktopException("There is no starter site called $starter."), $arg(1));
            out(['ok' => true, 'file' => $arg(1)]);
        case 'deploy':
            AppLog::fatalErrors('publish');
            $copy = new WorkingCopy($arg(1));
            $deployer = new Deployer($copy, Secrets::forSite($copy->dir));
            $ids = array_slice($args, 2);
            out(['ok' => true] + (count($ids) > 1 ? ['places' => $deployer->runAll(array_values($ids))] : $deployer->run($arg(2))));
        case 'info':
            $c = new WorkingCopy($arg(1));
            out(['ok' => true, 'name' => $c->name(), 'admin' => $c->app()->adminPath()]);
        case 'core':
        case 'core-check':
        case 'core-update':
            $dir = (string) getenv('LOU_DESKTOP_UPDATES');
            if ($dir === '') {
                throw new \LouDesktop\DesktopException('LOU_DESKTOP_UPDATES is not set.');
            }
            $updates = new CoreUpdates(LOU_DESKTOP_BUNDLED, $dir, new CurlHttpClient(60, true));
            out(['ok' => true] + match ($args[0]) {
                'core'        => $updates->active(),
                'core-check'  => $updates->check(),
                'core-update' => $updates->update(),
            });
        case 'addon':
            \LouDesktop\Mcp\Addon::write($arg(1), $arg(2), $arg(3));
            out(['ok' => true, 'file' => $arg(3)]);
        case 'check':
            $want = ['pdo_sqlite', 'gd', 'curl', 'mbstring', 'zip', 'dom', 'openssl', 'sodium', 'ftp', 'exif', 'iconv', 'fileinfo'];
            $missing = array_values(array_filter($want, static fn (string $e): bool => !extension_loaded($e)));
            // the FTP target sends with curl, and curl can be built without FTP
            $curl = function_exists('curl_version') ? (array) curl_version() : [];
            if (!in_array('ftp', $curl['protocols'] ?? [], true) || (($curl['features'] ?? 0) & CURL_VERSION_SSL) === 0) {
                $missing[] = 'curl with FTP and TLS';
            }
            out(['ok' => $missing === [] && function_exists('imagewebp'), 'php' => PHP_VERSION, 'os' => PHP_OS_FAMILY,
                'missing' => $missing, 'webp' => function_exists('imagewebp'), 'extensions' => get_loaded_extensions()]);
        default:
            out(['ok' => false, 'error' => 'Usage: php desktop.php open|import|save|save-as|copy|export|new|info|deploy|core|core-check|core-update|addon|check|mcp …']);
    }
} catch (\Throwable $e) {
    out(['ok' => false, 'error' => $e->getMessage()]);
}
