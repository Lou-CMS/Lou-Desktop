<?php

declare(strict_types=1);

namespace LouDesktop\Deploy;

use Lou\App;

/**
 * The files that tell a host how to serve the site: security headers, real redirects and the not-found page. A server
 * Lou has them in .htaccess, which Lou's build writes on the desktop too, and everything here comes from that file:
 *
 * - .htaccess itself for Apache (and LiteSpeed) hosts, without the parts that are about PHP. Only when the target's
 *   "htaccess" setting is on: another host shows the file to nobody, but it could replace one that is there already.
 * - _headers and _redirects for Netlify and Cloudflare Pages.
 * - Nothing for the others: GitHub Pages and GitLab Pages have no such file, and Lou's redirect pages work anywhere.
 */
final class HostFiles
{
    /** Where the engine puts a file it found at the target under one of our names. */
    public const ASIDE = '.before-lou';

    /** Lines longer than this are ignored by Cloudflare. */
    private const MAX_LINE = 2000;

    /**
     * @param array<string, mixed> $target
     * @param string $buildDir a finished live build
     * @return array<string, string> relative path => contents
     */
    public static function for(array $target, App $app, string $buildDir): array
    {
        $type = (string) ($target['type'] ?? '');
        if ($type === 'netlify' || $type === 'cloudflare') {
            $root = self::read("$buildDir/.htaccess");
            return array_filter([
                '_headers' => self::headers($root),
                '_redirects' => self::redirects($root, $type === 'netlify') . ($type === 'netlify' ? self::notFound($buildDir) : ''),
            ], static fn (string $s, string $f): bool => $s !== '' && !is_file("$buildDir/$f"), ARRAY_FILTER_USE_BOTH);   // a site's own file wins
        }
        if (($target['settings']['htaccess'] ?? false) !== true) {
            return [];
        }
        $endpoint = trim((string) $app->config['endpoint_dir'], '/');
        $out = [];
        // the web root's, one per language folder (its own error pages), and the search index's caching rule
        foreach (['', ...array_map(static fn (string $d): string => basename($d) . '/', glob("$buildDir/*", GLOB_ONLYDIR) ?: []), "$endpoint/search/"] as $dir) {
            if ($dir !== "$endpoint/" && is_file("$buildDir/$dir.htaccess")) {
                $text = self::read("$buildDir/$dir.htaccess");
                $out["$dir.htaccess"] = $dir === '' ? self::withoutPhp($text) : $text;
            }
        }
        return $out;
    }

    /** With \n line ends: on Windows, Lou's own files may have come with \r\n (a Git checkout), and so has what it builds. */
    private static function read(string $file): string
    {
        return str_replace("\r\n", "\n", is_file($file) ? (string) file_get_contents($file) : '');
    }

    /** The web root's .htaccess for a site without PHP: other things on the host may still use it, so it isn't blocked. */
    public static function withoutPhp(string $htaccess): string
    {
        $out = (string) preg_replace('/^# --- No PHP anywhere[^\n]*\n<FilesMatch [^\n]*\n.*?^<\/FilesMatch>\n/ms', "# --- Hidden files\n", $htaccess);
        $out = (string) preg_replace('/^# --- OAuth discovery.*?(?=^# --- )/ms', '', $out);
        $out = (string) preg_replace('/^# \(\.well-known stays reachable[^\n]*\n/m', '', $out);
        // HTTPS only, but for this address alone: the person may have other subdomains that still use plain HTTP
        $out = str_replace('; includeSubDomains', '', $out);
        return (string) preg_replace('/^# Lou: generated into the web root[^\n]*\n/', "# Written by Lou Desktop with every publish.\n", $out);
    }

    /** Netlify's and Cloudflare's _headers: the security headers for every address. HTTPS is the host's own business. */
    private static function headers(string $htaccess): string
    {
        preg_match_all('/^\s*Header always set ([A-Za-z-]+) "([^"\n]*)"[ \t]*$/m', $htaccess, $m, PREG_SET_ORDER);
        $out = '';
        foreach ($m as [, $name, $value]) {
            if (strlen("  $name: $value") <= self::MAX_LINE) {
                $out .= "  $name: $value\n";
            }
        }
        return $out === '' ? '' : "/*\n$out";
    }

    /** _redirects from the RedirectMatch lines (Lou\Build\Redirects::htaccess). $force: go before the redirect page of the same address. */
    private static function redirects(string $htaccess, bool $force): string
    {
        preg_match_all('#^RedirectMatch (30[12378]) "\^(.*)/\?\$" "([^"\n]*)"$#m', $htaccess, $m, PREG_SET_ORDER);
        $out = '';
        foreach ($m as [, $status, $pattern, $to]) {
            $from = (string) preg_replace('/\\\\(.)/', '$1', $pattern);   // undo preg_quote()
            // * and :name are patterns there, # starts a comment: such an address keeps its redirect page
            if ($from === '' || preg_match('/[*#]|\/:/', $from)) {
                continue;
            }
            foreach ([$from, "$from/"] as $f) {
                $out .= "$f $to $status" . ($force ? '!' : '') . "\n";
            }
        }
        return $out;
    }

    /** Netlify shows /404.html everywhere; the other languages' own pages need a rule. Cloudflare finds them itself. */
    private static function notFound(string $buildDir): string
    {
        $out = '';
        foreach (glob("$buildDir/*/404.html") ?: [] as $file) {
            $dir = basename(dirname($file));
            $out .= "/$dir/* /$dir/404.html 404\n";
        }
        return $out;
    }
}
