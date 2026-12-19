<?php

declare(strict_types=1);

namespace LouDesktop;

use Lou\Admin\Desktop;
use Lou\App;
use Lou\Build\Builder;
use Lou\Support\Fs;
use Lou\View;

/**
 * The unpacked copy of a site in the app's data folder, laid out like a server install: site/ and .lou/ come from
 * the .lou file; var/ (drafts, history, caches, the admin's database), public/ (the local build) and .env.php stay
 * here. .env.php puts Lou in its desktop profile: no PHP in builds, an admin without login, no server-only screens.
 */
final class WorkingCopy
{
    /** The one admin account of a desktop working copy (Lou creates it and signs it in; Gate is the real sign-in). */
    public const USER = Desktop::USER;

    public function __construct(public readonly string $dir)
    {
    }

    public function app(): App
    {
        return new App($this->dir);
    }

    /** Make the copy ready for the admin: the folders, the desktop profile, a first local build. */
    public function prepare(): array
    {
        if (!is_file("$this->dir/site/config.php")) {
            throw new DesktopException('This working copy has no site.');
        }
        Files::ensureDir("$this->dir/var");
        $state = SiteState::load($this->dir);
        $this->writeEnv();
        $built = null;
        if (!is_file($this->app()->outputDir() . '/index.html')) {
            $built = (new Builder($this->app()))->build(View::MODE_LIVE);
        }
        return ['id' => $state->id, 'name' => $this->name(), 'admin' => $this->app()->adminPath(), 'built' => $built !== null];
    }

    /**
     * True when the working copy can be used as it is instead of unpacking $file again: it has a site, and $file
     * hasn't changed since this copy last opened or saved it. That keeps changes made after the last save, for
     * example when the app or the computer stopped before the window was closed.
     */
    public function canResume(string $file): bool
    {
        $stamp = $this->stamp();
        return is_file("$this->dir/site/config.php") && $stamp !== null && $stamp['file'] === self::fileId($file);
    }

    /** Changes in site/ or .lou/ since the copy last opened or saved its file (the file doesn't have them). */
    public function unsaved(): bool
    {
        $at = $this->stamp()['at'] ?? 0;
        foreach (['site', '.lou'] as $part) {
            foreach (Files::listFiles("$this->dir/$part") as $rel) {
                if ((int) filemtime("$this->dir/$part/$rel") > $at) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Before the file replaces a copy with unsaved changes (the file was changed elsewhere in the meantime): keep the
     * copy's site/ under var/recovered/<time>/, so nothing is lost. @return string the folder it went to
     */
    public function keepUnsaved(): string
    {
        $to = "$this->dir/var/recovered/" . date('Y-m-d-His');
        Files::ensureDir($to);
        foreach (['site', '.lou'] as $part) {
            if (is_dir("$this->dir/$part") && !rename("$this->dir/$part", "$to/$part")) {
                throw new DesktopException("Cannot keep the unsaved copy of $part");
            }
        }
        return $to;
    }

    /** Note that site/ and .lou/ now match $file (after opening or saving it). */
    public function markSaved(string $file): void
    {
        clearstatcache();
        Files::ensureDir("$this->dir/var");
        Fs::write("$this->dir/var/desktop-file.json", json_encode(['file' => self::fileId($file), 'at' => time()]) . "\n");
    }

    /** @return array{file: string, at: int}|null */
    private function stamp(): ?array
    {
        $f = "$this->dir/var/desktop-file.json";
        $d = is_file($f) ? json_decode((string) file_get_contents($f), true) : null;
        return is_array($d) && is_string($d['file'] ?? null) && is_int($d['at'] ?? null) ? ['file' => $d['file'], 'at' => $d['at']] : null;
    }

    /** The file as it is now: size and modification time (a save elsewhere changes one of them). */
    private static function fileId(string $file): string
    {
        clearstatcache(true, $file);
        return is_file($file) ? filesize($file) . ':' . filemtime($file) : '';
    }

    /** .env.php with 'profile' => 'desktop', keeping whatever else is in it (it never leaves this computer). */
    private function writeEnv(): void
    {
        $file = "$this->dir/.env.php";
        $env = is_file($file) ? (static fn (string $f): mixed => require $f)($file) : [];
        $env = is_array($env) ? $env : [];
        if (($env['profile'] ?? null) === App::PROFILE_DESKTOP) {
            return;
        }
        $env['profile'] = App::PROFILE_DESKTOP;
        Fs::write($file, "<?php\n\nreturn " . var_export($env, true) . ";\n");
    }

    /** The site's name from Site details / site/config.php, for the window title. */
    public function name(): string
    {
        $name = trim((string) ($this->app()->config['name'] ?? ''));
        return $name !== '' ? $name : 'Untitled site';
    }
}
