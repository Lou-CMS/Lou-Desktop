<?php

declare(strict_types=1);

namespace LouDesktop;

/**
 * The files of a Lou Desktop release, made by the release job from what the build jobs left (php/release.php):
 *
 *  - latest.json: what installed apps read to find a new version (Tauri's updater format: version, notes, date
 *    and per platform the update file's address and its signature),
 *  - SHA256SUMS for everything,
 *  - lou-desktop.json: the Scoop manifest for the portable zip,
 *  - the release notes: the version's section of CHANGELOG.md.
 */
final class ReleaseFiles
{
    public const REPO = 'Lou-CMS/Lou-Desktop';

    /** updater platform => the file name ending that updates it */
    public const UPDATES = [
        'windows-x86_64' => '_windows-x64-setup.exe',
        'darwin-aarch64' => '_macos-arm64.app.tar.gz',
        'darwin-x86_64'  => '_macos-x64.app.tar.gz',
        'linux-x86_64'   => '_linux-x64.AppImage',
    ];

    /** The version's section of the changelog ("## 0.1.0" up to the next "## "), or null when there is none. */
    public static function notes(string $changelog, string $version): ?string
    {
        if (!preg_match('/^## ' . preg_quote($version, '/') . '[ \t]*\r?\n(.*?)(?=^## |\z)/ms', $changelog, $m)) {
            return null;
        }
        return trim($m[1]) . "\n";
    }

    public static function url(string $version, string $file): string
    {
        return 'https://github.com/' . self::REPO . "/releases/download/v$version/" . rawurlencode($file);
    }

    /**
     * Everything the release publishes, from the build jobs' files in $dir. Throws when a platform is missing.
     * @return array<string, string> file name => contents of the new files
     */
    public static function make(string $dir, string $version, string $notes, string $date, string $exe): array
    {
        $prefix = "Lou-Desktop_$version";
        $platforms = [];
        foreach (self::UPDATES as $platform => $ending) {
            $file = $prefix . $ending;
            if (!is_file("$dir/$file") || !is_file("$dir/$file.sig")) {
                throw new \RuntimeException("$file or its signature is missing: was the TAURI_SIGNING_PRIVATE_KEY secret set?");
            }
            $platforms[$platform] = ['signature' => trim((string) file_get_contents("$dir/$file.sig")), 'url' => self::url($version, $file)];
        }
        $portable = "{$prefix}_windows-x64-portable.zip";
        if (!is_file("$dir/$portable")) {
            throw new \RuntimeException("$portable is missing.");
        }
        $out = [];
        $out['latest.json'] = json_encode(['version' => $version, 'notes' => trim($notes), 'pub_date' => $date, 'platforms' => $platforms],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
        $out['lou-desktop.json'] = self::scoop($version, (string) hash_file('sha256', "$dir/$portable"), $exe);

        $sums = '';
        $names = array_values(array_filter((array) scandir($dir), static fn ($f): bool => is_string($f) && str_starts_with($f, 'Lou-Desktop_') && is_file("$dir/$f")));
        $names = array_merge($names, ['latest.json', 'lou-desktop.json']);
        sort($names);
        foreach ($names as $f) {
            $hash = isset($out[$f]) ? hash('sha256', $out[$f]) : (string) hash_file('sha256', "$dir/$f");
            $sums .= "$hash  $f\n";
        }
        $out['SHA256SUMS'] = $sums;
        return $out;
    }

    /** The Scoop manifest (bucket/lou-desktop.json): the portable zip, a Start menu shortcut, autoupdate rules. */
    public static function scoop(string $version, string $sha256, string $exe): string
    {
        $zip = static fn (string $v): string => "Lou-Desktop_{$v}_windows-x64-portable.zip";
        return json_encode([
            'version' => $version,
            'description' => 'Edit a Lou website on your computer and publish it as static files.',
            'homepage' => 'https://lou.fodi.be',
            'license' => 'MIT',
            'notes' => 'Lou Desktop needs Microsoft Edge WebView2, which Windows 10 and 11 normally have. Update it with: scoop update lou-desktop',
            'architecture' => ['64bit' => ['url' => self::url($version, $zip($version)), 'hash' => $sha256]],
            'shortcuts' => [[$exe, 'Lou Desktop']],
            'checkver' => ['github' => 'https://github.com/' . self::REPO],
            'autoupdate' => ['architecture' => ['64bit' => ['url' => 'https://github.com/' . self::REPO . '/releases/download/v$version/' . $zip('$version')]]],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
    }
}
