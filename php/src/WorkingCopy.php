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
