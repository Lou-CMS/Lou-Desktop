<?php

declare(strict_types=1);

namespace LouDesktop\Deploy;

use Lou\App;

/**
 * A site on GitHub Pages without a domain of its own lives one folder down, at owner.github.io/repository/, while the
 * links in Lou's pages start at the top of the domain (/assets/…). This puts the folder in front of them in the built
 * files: in the pages, the styles, the search index and a web app manifest. A site's own scripts are left alone.
 * Lou's site address can't have a folder either, so the full addresses (canonical links, sitemap) get the real one too.
 */
final class SubFolder
{
    private const FILES = '/\.(html?|css|xml|txt|webmanifest|index\.json)$/i';
    private const ATTRIBUTES = 'href|src|action|formaction|poster|data-[\w-]+';

    /**
     * @param string $prefix with a slash in front, none at the end
     * @param string $from the site address the build has, '' to leave full addresses as they are
     */
    private function __construct(public readonly string $prefix, private readonly string $from, private readonly string $to)
    {
    }

    /** @param array<string, mixed> $target */
    public static function for(array $target, App $app): ?self
    {
        [$owner, $name] = explode('/', (string) ($target['settings']['repo'] ?? '')) + ['', ''];
        if (($target['type'] ?? '') !== 'github' || $name === '' || strcasecmp($name, "$owner.github.io") === 0) {
            return null;
        }
        $base = rtrim((string) $app->config['base_url'], '/');
        $host = strtolower((string) parse_url($base, PHP_URL_HOST));
        if ($app->baseUrlConfigured() && !str_ends_with($host, '.github.io')) {
            return null;   // its own domain: the site is at the top of it
        }
        $to = 'https://' . strtolower($owner) . '.github.io';
        return new self("/$name", $app->baseUrlConfigured() && $host !== strtolower("$owner.github.io") ? '' : $base, "$to/$name");
    }

    /** Where a GitHub Pages target's site can be seen: its own domain, or an address at github.io. Null for other targets. @param array<string, mixed> $target */
    public static function address(array $target, App $app): ?string
    {
        $owner = explode('/', (string) ($target['settings']['repo'] ?? ''))[0];
        if (($target['type'] ?? '') !== 'github' || $owner === '') {
            return null;
        }
        $base = rtrim((string) $app->config['base_url'], '/');
        $own = $app->baseUrlConfigured() && !str_ends_with(strtolower((string) parse_url($base, PHP_URL_HOST)), '.github.io');
        return $own ? "$base/" : (self::for($target, $app)?->to ?? 'https://' . strtolower($owner) . '.github.io') . '/';
    }

    /** What the result depends on besides the build. */
    public function key(): string
    {
        return substr(hash('sha256', "$this->prefix\n$this->from\n$this->to"), 0, 12);
    }

    public static function touches(string $rel): bool
    {
        return (bool) preg_match(self::FILES, $rel);
    }

    /** A built file as this target gets it. */
    public function contents(string $rel, string $text): string
    {
        $out = match (true) {
            (bool) preg_match('/\.html?$/i', $rel) => $this->html($text),
            (bool) preg_match('/\.css$/i', $rel) => preg_replace('#(\burl\(\s*["\']?|@import\s+["\'])/(?!/)#i', '$1' . $this->prefix . '/', $text),
            (bool) preg_match('/\.index\.json$/i', $rel) => $this->searchIndex($text),
            (bool) preg_match('/\.webmanifest$/i', $rel) => preg_replace('#("(?:src|start_url|scope|id|url)"\s*:\s*")/(?!/)#', '$1' . $this->prefix . '/', $text),
            default => $text,
        } ?? throw new DeployException("Cannot read $rel to put the repository's folder into its links.");
        return $this->from === '' ? $out
            : (string) preg_replace('#' . preg_quote($this->from, '#') . '(?=[/"\'<>\s?\#]|$)#', $this->to, $out);
    }

    private function html(string $html): ?string
    {
        // only inside tags: a text about HTML may well say href="/…" too
        return preg_replace_callback('/<[a-z](?:[^>"\']++|"[^"]*+"|\'[^\']*+\')*+>/i', function (array $m): string {
            $tag = (string) preg_replace('#(\s(?:' . self::ATTRIBUTES . ')\s*=\s*["\']?)/(?!/)#i', '$1' . $this->prefix . '/', $m[0]);
            $tag = (string) preg_replace_callback('#(\s(?:imagesrcset|srcset)\s*=\s*)("[^"]*"|\'[^\']*\')#i', fn (array $s): string => $s[1]
                . preg_replace('#(^["\']\s*|,\s+)/(?!/)#', '$1' . $this->prefix . '/', $s[2]), $tag);
            return (string) preg_replace('#(\scontent\s*=\s*["\']\d+;\s*url=)/(?!/)#i', '$1' . $this->prefix . '/', $tag);
        }, $html);
    }

    private function searchIndex(string $text): string
    {
        $index = json_decode($text, true);
        if (!is_array($index) || !is_array($index['pages'] ?? null)) {
            return $text;
        }
        foreach ($index['pages'] as $i => $page) {
            if (is_string($page[0] ?? null) && str_starts_with($page[0], '/')) {
                $index['pages'][$i][0] = $this->prefix . $page[0];
            }
        }
        if (is_string($index['base'] ?? null) && str_starts_with($index['base'], '/')) {
            $index['base'] = $this->prefix . $index['base'];
        }
        return json_encode($index, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }
}
