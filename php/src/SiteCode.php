<?php

declare(strict_types=1);

namespace LouDesktop;

use Lou\Bridge\TemplateGuard;
use Lou\Support\Fs;

/**
 * A site's templates and site/config.php are PHP, and opening a site runs them. A .lou file or folder can come from
 * anyone, so its PHP is read first, with the check Lou uses for what assistants write (TemplateGuard: no files, no
 * programs, no network). Normal sites pass it without a word. For any other the person is asked before anything runs,
 * and what they allow is remembered for this working copy, file by file: a changed file is asked about again.
 */
final class SiteCode
{
    /** In var/, which never comes from the site's own file. */
    private const ALLOWED = 'var/desktop-allowed-code.json';

    /** Larger than any template: refused. */
    private const MAX_BYTES = 2 * 1024 * 1024;

    public function __construct(private readonly string $copy)
    {
    }

    /** Whether a path in the site's file or folder is code that could run. */
    public static function isCode(string $rel): bool
    {
        return str_starts_with($rel, 'site/') && preg_match('/\.(php\d?|phtml|phar|pht|inc)$/i', $rel) === 1;
    }

    /**
     * The code in a folder that holds site/ (a site folder, or the working copy).
     * @return array<string, string> path (site/…) → contents
     */
    public static function inFolder(string $dir): array
    {
        $out = [];
        foreach (Files::listFiles("$dir/site") as $rel) {
            if (self::isCode("site/$rel")) {
                $out["site/$rel"] = self::read("$dir/site/$rel");
            }
        }
        return $out;
    }

    private static function read(string $file): string
    {
        if (filesize($file) > self::MAX_BYTES) {
            throw new DesktopException('This site has a code file that is too large to check: ' . basename($file));
        }
        $code = file_get_contents($file);
        return $code !== false ? $code : throw new DesktopException("Cannot read $file");
    }

    /** @return array<string, string> like inFolder(), from a .lou file that isn't unpacked yet */
    public static function inFile(string $file): array
    {
        return SiteFile::read($file, self::isCode(...), self::MAX_BYTES);
    }

    /**
     * What to ask the person before the site may open, or null when it may.
     * @param array<string, string> $code
     * @param string $yes the 'token' of an earlier answer the person said yes to; it only counts for the same files
     * @return array{files: list<string>, token: string}|null
     */
    public function ask(array $code, string $yes = ''): ?array
    {
        $allowed = $this->allowed();
        $open = [];
        foreach ($code as $rel => $contents) {
            if (!self::harmless($rel, $contents) && !in_array(self::id($rel, $contents), $allowed, true)) {
                $open[$rel] = self::id($rel, $contents);
            }
        }
        if ($open === []) {
            return null;
        }
        ksort($open);
        $token = hash('sha256', implode("\n", $open));
        if ($yes !== '' && hash_equals($token, $yes)) {
            Files::ensureDir("$this->copy/var");
            Fs::write("$this->copy/" . self::ALLOWED, json_encode(array_values(array_unique([...$allowed, ...array_values($open)]))) . "\n");
            return null;
        }
        return ['files' => array_map(static fn (string $rel): string => substr($rel, 5), array_keys($open)), 'token' => $token];
    }

    /** Whether one file of a site folder may come into a site that is open. */
    public function allows(string $dir, string $rel): bool
    {
        if (!self::isCode($rel)) {
            return true;
        }
        $contents = self::read("$dir/$rel");
        return self::harmless($rel, $contents) || in_array(self::id($rel, $contents), $this->allowed(), true);
    }

    private static function harmless(string $rel, string $contents): bool
    {
        try {
            $tokens = \PhpToken::tokenize($contents, TOKEN_PARSE);
        } catch (\ParseError) {
            return true;   // PHP refuses to run any of it; opening the site then says where the mistake is
        }
        // config.php returns plain values; a variable in it could only be one of Lou's own (Windows ignores the case of the name)
        if (strcasecmp($rel, 'site/config.php') === 0 && array_any($tokens, static fn (\PhpToken $t): bool => $t->is(T_VARIABLE))) {
            return false;
        }
        return TemplateGuard::check($contents) === [];
    }

    private static function id(string $rel, string $contents): string
    {
        return hash('sha256', $rel . "\0" . $contents);
    }

    /** @return list<string> */
    private function allowed(): array
    {
        $file = "$this->copy/" . self::ALLOWED;
        $data = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        return is_array($data) ? array_values(array_filter($data, is_string(...))) : [];
    }
}
