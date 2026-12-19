<?php

declare(strict_types=1);

namespace LouDesktop;

/** Small file helpers that work the same on Windows, macOS and Linux. */
final class Files
{
    public static function ensureDir(string $dir): void
    {
        if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new DesktopException("Cannot create the folder $dir");
        }
    }

    public static function removeDir(string $dir): void
    {
        if (!is_dir($dir) || is_link($dir)) {
            if (is_link($dir) || is_file($dir)) {
                @unlink($dir);
            }
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($it as $f) {
            /** @var \SplFileInfo $f */
            $f->isDir() && !$f->isLink() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($dir);
    }

    /**
     * Every regular file below $dir, as paths relative to it with forward slashes. Links are skipped, so a site
     * can't pull in files from elsewhere on the computer.
     * @return list<string>
     */
    public static function listFiles(string $dir): array
    {
        if (!is_dir($dir)) {
            return [];
        }
        $out = [];
        $base = strlen(rtrim($dir, '/\\')) + 1;
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            /** @var \SplFileInfo $f */
            if ($f->isLink() || !$f->isFile()) {
                continue;
            }
            $out[] = str_replace('\\', '/', substr($f->getPathname(), $base));
        }
        sort($out);
        return $out;
    }

    /**
     * Replace $target with $tmp. PHP's rename() replaces an existing file on every OS, but on Windows a virus
     * scanner or sync tool can hold the target for a moment, so it tries a few times.
     */
    public static function replace(string $tmp, string $target): void
    {
        for ($try = 0; ; $try++) {
            if (@rename($tmp, $target)) {
                return;
            }
            if ($try >= 9) {
                @unlink($tmp);
                throw new DesktopException("Cannot write $target. Is it open in another program?");
            }
            usleep(100_000 * ($try + 1));
        }
    }
}
