<?php

declare(strict_types=1);

namespace LouDesktop;

use Lou\Http\HttpClient;
use Lou\Setup\Release;

/**
 * Lou core updates inside the app, without a new app download.
 *
 * The app ships a copy of Lou (the "bundled" core). Newer signed Lou releases are downloaded from GitHub, checked with
 * Lou's own Release::extract() (Ed25519 signature, every file against release.json) and unpacked into the app's data
 * folder: <dir>/<version>/lou/. <dir>/current.json names the one to use. The newer of the two wins, so an app update
 * that brings a newer Lou takes over by itself.
 *
 * Only releases of the bundled Lou's own minor line are taken (0.12.x for an app that ships 0.12.y): those are fixes.
 * A new minor can change what the app relies on, so it comes with an app update, tested with it.
 */
final class CoreUpdates
{
    public const REPO = 'Lou-CMS/Lou';
    private const MAX_DOWNLOAD = 64 * 1024 * 1024;

    /** @param string|false|null $publicKey as in Release::extract(): null = the key that came with Lou */
    public function __construct(
        private readonly string $bundled,
        private readonly string $dir,
        private readonly HttpClient $http,
        private readonly string|false|null $publicKey = null,
    ) {
    }

    /** The Lou version of a core folder (from its src/App.php), or null when it isn't one. */
    public static function versionOf(string $core): ?string
    {
        $src = is_file("$core/src/App.php") ? (string) file_get_contents("$core/src/App.php") : '';
        return preg_match("/public const VERSION = '([0-9]+\\.[0-9]+\\.[0-9]+[^']*)';/", $src, $m) ? $m[1] : null;
    }

    /**
     * The core to run: the downloaded one when it is valid, of the bundled minor line and newer, else the bundled one.
     * Used by autoload.php before anything of Lou is loaded, so it reads files only.
     * @return array{path: string, version: string, source: string}
     */
    public static function pick(string $bundled, string $dir): array
    {
        $bundledVersion = self::versionOf($bundled) ?? '0.0.0';
        $current = is_file("$dir/current.json") ? json_decode((string) file_get_contents("$dir/current.json"), true) : null;
        $version = is_array($current) ? (string) ($current['version'] ?? '') : '';
        $path = "$dir/$version/lou";
        if (preg_match('/^\d+\.\d+\.\d+$/', $version) && self::versionOf($path) === $version
            && self::sameLine($version, $bundledVersion) && version_compare($version, $bundledVersion, '>')) {
            return ['path' => $path, 'version' => $version, 'source' => 'updated'];
        }
        return ['path' => $bundled, 'version' => $bundledVersion, 'source' => 'bundled'];
    }

    /** @return array{path: string, version: string, source: string} */
    public function active(): array
    {
        return self::pick($this->bundled, $this->dir);
    }

    /**
     * Asks GitHub for the newest release of the bundled minor line.
     * @return array{current: string, latest: string, newer: bool, url: string, page: string, beyond: ?string}
     *         beyond: a newer minor that needs an app update, if there is one
     */
    public function check(): array
    {
        $res = $this->http->request('GET', 'https://api.github.com/repos/' . self::REPO . '/releases?per_page=30', [
            'Accept' => 'application/vnd.github+json', 'X-GitHub-Api-Version' => '2022-11-28',
        ]);
        $list = json_decode($res['body'], true);
        if ($res['status'] !== 200 || !is_array($list)) {
            throw new DesktopException("GitHub did not answer as expected (HTTP {$res['status']}). Try again later.");
        }
        $bundled = self::versionOf($this->bundled) ?? '0.0.0';
        $current = $this->active()['version'];
        $best = ['version' => $current, 'url' => '', 'page' => ''];
        $beyond = null;
        foreach ($list as $r) {
            if (!is_array($r) || !empty($r['prerelease']) || !empty($r['draft']) || !is_string($r['tag_name'] ?? null)) {
                continue;
            }
            $v = ltrim($r['tag_name'], 'v');
            if (!preg_match('/^\d+\.\d+\.\d+$/', $v)) {
                continue;
            }
            if (!self::sameLine($v, $bundled)) {
                if (version_compare($v, $bundled, '>') && ($beyond === null || version_compare($v, $beyond, '>'))) {
                    $beyond = $v;
                }
                continue;
            }
            $url = '';
            foreach ((array) ($r['assets'] ?? []) as $a) {
                if (is_array($a) && ($a['name'] ?? '') === "lou-$v.zip" && is_string($a['browser_download_url'] ?? null)) {
                    $url = $a['browser_download_url'];
                }
            }
            if ($url !== '' && self::trustedUrl($url) && version_compare($v, $best['version'], '>')) {
                $best = ['version' => $v, 'url' => $url, 'page' => is_string($r['html_url'] ?? null) ? $r['html_url'] : ''];
            }
        }
        return ['current' => $current, 'latest' => $best['version'], 'newer' => $best['url'] !== '', 'url' => $best['url'],
            'page' => $best['page'], 'beyond' => $beyond];
    }

    /**
     * Downloads, verifies and switches to the newest release of the line. The previous download stays (one step back
     * by editing current.json); older ones are removed.
     * @return array{from: string, to: string}
     */
    public function update(): array
    {
        $check = $this->check();
        if (!$check['newer']) {
            throw new DesktopException("Lou {$check['current']} is the newest version this app can use.");
        }
        $res = $this->http->request('GET', $check['url'], ['Accept' => 'application/octet-stream']);
        if ($res['status'] !== 200 || $res['body'] === '' || strlen($res['body']) > self::MAX_DOWNLOAD) {
            throw new DesktopException("Downloading Lou {$check['latest']} failed (HTTP {$res['status']}).");
        }
        Files::ensureDir($this->dir);
        $zip = "$this->dir/lou-{$check['latest']}.zip";
        file_put_contents($zip, $res['body']);
        $target = "$this->dir/{$check['latest']}";
        $tmp = "$target.tmp-" . bin2hex(random_bytes(4));
        try {
            $release = Release::extract($zip, $tmp, $this->publicKey);
            if ($release['version'] !== $check['latest'] || self::versionOf("$tmp/lou") !== $check['latest']) {
                throw new DesktopException('The download is not the release GitHub named.');
            }
            Files::removeDir($target);
            if (!rename($tmp, $target)) {
                throw new DesktopException("Cannot move Lou {$check['latest']} into place.");
            }
        } finally {
            Files::removeDir($tmp);
            @unlink($zip);
        }
        $from = $this->active();
        file_put_contents("$this->dir/current.json.tmp", json_encode(['version' => $check['latest'], 'previous' => $from['version'], 'at' => gmdate('c')]) . "\n");
        rename("$this->dir/current.json.tmp", "$this->dir/current.json");
        // keep the new one and the one before it; anything older goes
        foreach (glob("$this->dir/*", GLOB_ONLYDIR) ?: [] as $d) {
            if (!in_array(basename($d), [$check['latest'], $from['version']], true)) {
                Files::removeDir($d);
            }
        }
        return ['from' => $from['version'], 'to' => $check['latest']];
    }

    /** Same major and minor (0.12.1 and 0.12.4), where only fixes are expected. */
    public static function sameLine(string $a, string $b): bool
    {
        return implode('.', array_slice(explode('.', $a), 0, 2)) === implode('.', array_slice(explode('.', $b), 0, 2));
    }

    private static function trustedUrl(string $url): bool
    {
        return str_starts_with($url, 'https://github.com/' . self::REPO . '/releases/download/');
    }
}
