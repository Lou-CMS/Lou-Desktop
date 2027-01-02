<?php

declare(strict_types=1);

namespace LouDesktop;

use Lou\SiteConfig;

/**
 * A site as one file: a zip with site/ (what server Lou uses) and .lou/ (the app's state for this site: id, later
 * deploy targets and manifests). ".lou" is the main extension; ".lou.zip" holds the same and opens the same way.
 *
 * A zip made elsewhere opens too when site/ is at its root or one folder down (GitHub's "Download ZIP" of a client
 * repository has everything inside "<repo>-main/"). Anything outside site/ and .lou/ is ignored.
 */
final class SiteFile
{
    /** For a site in a format this Lou doesn't know yet (SiteConfig::FORMAT). */
    public const NEWER = 'This site was saved by a newer Lou. Update Lou Desktop to open it.';

    /** The folders a .lou file holds. */
    public const PARTS = ['site', '.lou'];

    /** Unpacked size above which a file is refused (a zip bomb, or not a site). */
    private const MAX_BYTES = 4 * 1024 * 1024 * 1024;
    private const MAX_FILES = 200_000;

    /** Unpack $file into the working copy $dir (its site/ and .lou/ are replaced; var/ with caches stays). */
    public static function open(string $file, string $dir): void
    {
        $zip = new \ZipArchive();
        if (!is_file($file) || $zip->open($file, \ZipArchive::RDONLY) !== true) {
            throw new DesktopException('This file cannot be opened as a Lou site: it is not a zip file.');
        }
        try {
            $prefix = self::prefix($zip);
            if ($zip->numFiles > self::MAX_FILES) {
                throw new DesktopException('This file holds too many files to be a Lou site.');
            }
            Files::ensureDir($dir);
            $tmp = $dir . '/.unpack-' . bin2hex(random_bytes(4));
            Files::ensureDir($tmp);
            try {
                $total = 0;
                for ($i = 0; $i < $zip->numFiles; $i++) {
                    $stat = $zip->statIndex($i);
                    if ($stat === false) {
                        continue;
                    }
                    $name = (string) $stat['name'];
                    if (!str_starts_with($name, $prefix)) {
                        continue;
                    }
                    $rel = substr($name, strlen($prefix));
                    $part = explode('/', $rel, 2)[0];
                    if (!in_array($part, self::PARTS, true) || str_ends_with($rel, '/')) {
                        continue;
                    }
                    if ((int) ($stat['encryption_method'] ?? 0) !== 0) {
                        throw new DesktopException('This file is protected with a password. In Lou, make a backup without a password (Backups → Create backup) and open that one.');
                    }
                    if (!self::safePath($rel)) {
                        throw new DesktopException("This file contains an unsafe path: $rel");
                    }
                    $total += (int) $stat['size'];
                    if ($total > self::MAX_BYTES) {
                        throw new DesktopException('This file is too large to unpack.');
                    }
                    $target = $tmp . '/' . $rel;
                    Files::ensureDir(dirname($target));
                    $in = $zip->getStream($name);
                    $out = fopen($target, 'wb');
                    if ($in === false || $out === false) {
                        throw new DesktopException("Cannot unpack $rel");
                    }
                    $copied = stream_copy_to_stream($in, $out);
                    fclose($in);
                    fclose($out);
                    if ($copied !== (int) $stat['size']) {
                        throw new DesktopException("This file is damaged ($rel is incomplete).");
                    }
                }
                foreach (self::PARTS as $p) {
                    Files::removeDir("$dir/$p");
                    if (is_dir("$tmp/$p")) {
                        if (!rename("$tmp/$p", "$dir/$p")) {
                            throw new DesktopException("Cannot move $p into the working copy");
                        }
                    }
                }
            } finally {
                Files::removeDir($tmp);
            }
        } finally {
            $zip->close();
        }
    }

    /**
     * Some files of a site file, without unpacking it.
     * @param callable(string): bool $want by path (site/…)
     * @return array<string, string> path → contents
     */
    public static function read(string $file, callable $want, int $maxBytes): array
    {
        $zip = new \ZipArchive();
        if (!is_file($file) || $zip->open($file, \ZipArchive::RDONLY) !== true) {
            throw new DesktopException('This file cannot be opened as a Lou site: it is not a zip file.');
        }
        try {
            $prefix = self::prefix($zip);
            if ($zip->numFiles > self::MAX_FILES) {
                throw new DesktopException('This file holds too many files to be a Lou site.');
            }
            $out = [];
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = (string) $zip->getNameIndex($i);
                $rel = str_starts_with($name, $prefix) ? substr($name, strlen($prefix)) : '';
                if (!$want($rel)) {
                    continue;
                }
                $contents = $zip->getFromIndex($i, $maxBytes + 1);
                if ($contents !== false && strlen($contents) > $maxBytes) {
                    throw new DesktopException("This site has a code file that is too large to check: $rel");
                }
                if ($contents !== false) {   // what can't be read (a password, damage) is open()'s to explain
                    $out[$rel] = $contents;
                }
            }
            return $out;
        } finally {
            $zip->close();
        }
    }

    /** Pack the working copy's site/ and .lou/ into $file: written next to it first, then swapped in. */
    public static function save(string $dir, string $file): int
    {
        if (SiteConfig::nameIn("$dir/site") === null) {
            throw new DesktopException('There is no site to save in this working copy.');
        }
        $tmp = dirname($file) . '/.' . basename($file) . '.' . bin2hex(random_bytes(4)) . '.tmp';
        $zip = new \ZipArchive();
        if ($zip->open($tmp, \ZipArchive::CREATE | \ZipArchive::EXCL) !== true) {
            throw new DesktopException('Cannot write next to ' . $file . '. Is the folder read-only?');
        }
        $count = 0;
        foreach (self::PARTS as $p) {
            foreach (Files::listFiles("$dir/$p") as $rel) {
                $zip->addFile("$dir/$p/$rel", "$p/$rel");
                // images and fonts are compressed already: storing them saves time on every save
                if (preg_match('/\.(jpe?g|png|webp|avif|gif|woff2?|zip|mp4|webm|pdf)$/i', $rel)) {
                    $zip->setCompressionName("$p/$rel", \ZipArchive::CM_STORE);
                }
                $count++;
            }
        }
        if (!$zip->close()) {
            @unlink($tmp);
            throw new DesktopException('Cannot finish writing ' . $file . '. Is the disk full?');
        }
        Files::replace($tmp, $file);
        return $count;
    }

    /**
     * A new .lou file from any zip with a site in it (a server Lou backup, GitHub's "Download ZIP" of a site's
     * repository). Only site/ is taken: a backup's database, .env.php and history stay behind. The new file gets
     * its own site id, so the zip itself is never written to.
     */
    public static function import(string $zip, string $file): void
    {
        if (is_file($file)) {
            throw new DesktopException("$file already exists.");
        }
        $work = sys_get_temp_dir() . '/lou-desktop-import-' . bin2hex(random_bytes(4));
        try {
            self::open($zip, $work);
            Files::removeDir("$work/.lou");
            SiteState::load($work);
            self::save($work, $file);
        } finally {
            Files::removeDir($work);
        }
    }

    /** Write a new .lou file from a site/ folder (a starter, or an existing site folder). */
    public static function create(string $siteDir, string $file): void
    {
        if (is_file($file)) {
            throw new DesktopException("$file already exists.");
        }
        $work = sys_get_temp_dir() . '/lou-desktop-new-' . bin2hex(random_bytes(4));
        try {
            Files::ensureDir("$work/site");
            foreach (Files::listFiles($siteDir) as $rel) {
                Files::ensureDir(dirname("$work/site/$rel"));
                copy("$siteDir/$rel", "$work/site/$rel");
            }
            Files::ensureDir("$work/.lou");
            SiteState::load($work);
            self::save($work, $file);
        } finally {
            Files::removeDir($work);
        }
    }

    /** Where site/ starts inside the zip: '' or 'one-folder/'. */
    private static function prefix(\ZipArchive $zip): string
    {
        if (self::hasSettings($zip, '')) {
            return '';
        }
        $top = null;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);
            $first = explode('/', $name, 2)[0];
            if ($top !== null && $first !== $top) {
                $top = null;
                break;
            }
            $top = $first;
        }
        if ($top !== null && $top !== '' && self::hasSettings($zip, "$top/")) {
            return "$top/";
        }
        throw new DesktopException('This file is not a Lou site: it has no site/config.json or site/config.php.');
    }

    private static function hasSettings(\ZipArchive $zip, string $prefix): bool
    {
        foreach (SiteConfig::NAMES as $name) {
            if ($zip->locateName("{$prefix}site/$name") !== false) {
                return true;
            }
        }
        return false;
    }

    /** A relative path with no "..", no drive letter, no backslash and no control characters. */
    public static function safePath(string $rel): bool
    {
        if ($rel === '' || str_starts_with($rel, '/') || str_contains($rel, '\\') || preg_match('/[\x00-\x1f:]/', $rel)) {
            return false;
        }
        foreach (explode('/', $rel) as $seg) {
            if ($seg === '' || $seg === '.' || $seg === '..') {
                return false;
            }
        }
        return true;
    }
}
