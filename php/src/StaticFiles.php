<?php

declare(strict_types=1);

namespace LouDesktop;

/** Serves the local build (public/) to the site window, like a web host would. */
final class StaticFiles
{
    private const TYPES = [
        'html' => 'text/html; charset=utf-8', 'css' => 'text/css; charset=utf-8', 'js' => 'text/javascript; charset=utf-8',
        'mjs' => 'text/javascript; charset=utf-8', 'json' => 'application/json', 'xml' => 'application/xml', 'txt' => 'text/plain; charset=utf-8',
        'svg' => 'image/svg+xml', 'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'gif' => 'image/gif',
        'webp' => 'image/webp', 'avif' => 'image/avif', 'ico' => 'image/x-icon', 'woff' => 'font/woff', 'woff2' => 'font/woff2',
        'ttf' => 'font/ttf', 'otf' => 'font/otf', 'pdf' => 'application/pdf', 'mp4' => 'video/mp4', 'webm' => 'video/webm',
        'webmanifest' => 'application/manifest+json', 'map' => 'application/json',
    ];

    public function __construct(private readonly string $root)
    {
    }

    /**
     * The file for a URL path: the file itself, or index.html in a folder. Null when there is none, or when the
     * path leaves public/ or names a PHP file (only the router runs PHP).
     */
    public function resolve(string $urlPath): ?string
    {
        $path = rawurldecode($urlPath);
        if (str_contains($path, "\0") || str_contains($path, '\\')) {
            return null;
        }
        $base = realpath($this->root);
        if ($base === false) {
            return null;
        }
        $candidate = $base . '/' . ltrim($path, '/');
        if (is_dir($candidate)) {
            $candidate = rtrim($candidate, '/') . '/index.html';
        }
        $real = realpath($candidate);
        if ($real === false || !is_file($real) || str_ends_with(strtolower($real), '.php')) {
            return null;
        }
        $real = str_replace('\\', '/', $real);
        $baseFwd = str_replace('\\', '/', $base);
        return str_starts_with($real, $baseFwd . '/') ? $real : null;
    }

    public static function type(string $file): string
    {
        return self::TYPES[strtolower(pathinfo($file, PATHINFO_EXTENSION))] ?? 'application/octet-stream';
    }
}
