<?php

declare(strict_types=1);

/*
 * The release job's helper (.github/workflows/build.yml):
 *
 *   php php/release.php version              the app's version (src-tauri/tauri.conf.json)
 *   php php/release.php notes <version>      its CHANGELOG.md section; exit 1 when there is none (no release)
 *   php php/release.php files <dir> <out>    latest.json, SHA256SUMS, lou-desktop.json and notes.md into <out>
 */

require __DIR__ . '/src/ReleaseFiles.php';

use LouDesktop\ReleaseFiles;

$root = dirname(__DIR__);
$version = (string) json_decode((string) file_get_contents("$root/src-tauri/tauri.conf.json"))->version;
$changelog = (string) file_get_contents("$root/CHANGELOG.md");

switch ($argv[1] ?? '') {
    case 'version':
        echo $version, "\n";
        exit(0);
    case 'notes':
        $notes = ReleaseFiles::notes($changelog, $argv[2] ?? $version);
        if ($notes === null) {
            exit(1);
        }
        echo $notes;
        exit(0);
    case 'files':
        [$dir, $out] = [$argv[2] ?? '', $argv[3] ?? ''];
        $notes = ReleaseFiles::notes($changelog, $version) ?? throw new RuntimeException("CHANGELOG.md has no ## $version section.");
        if ((string) (json_decode((string) file_get_contents("$root/src-tauri/tauri.conf.json"))->plugins->updater->pubkey ?? '') === '') {
            throw new RuntimeException('src-tauri/tauri.conf.json has no updater public key (plugins.updater.pubkey): make one with php php/UpdaterKey.php.');
        }
        $exe = is_file("$dir/windows-exe.txt") ? trim((string) file_get_contents("$dir/windows-exe.txt")) : 'lou-desktop.exe';
        if (!is_dir($out)) {
            mkdir($out, 0777, true);
        }
        foreach (ReleaseFiles::make($dir, $version, $notes, gmdate('Y-m-d\TH:i:s\Z'), $exe) as $name => $contents) {
            file_put_contents("$out/$name", $contents);
        }
        file_put_contents("$out/notes.md", $notes);
        echo "Release files for $version written to $out\n";
        exit(0);
    default:
        fwrite(STDERR, "Usage: php php/release.php version|notes [<version>]|files <dir> <out>\n");
        exit(2);
}
