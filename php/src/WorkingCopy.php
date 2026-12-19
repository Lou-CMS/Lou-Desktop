<?php

declare(strict_types=1);

namespace LouDesktop;

use Lou\Admin\Users;
use Lou\App;
use Lou\Build\Builder;
use Lou\View;

/**
 * The unpacked copy of a site in the app's data folder, laid out like a server install: site/ and .lou/ come from
 * the .lou file; var/ (drafts, history, caches, the admin's database) and public/ (the local build) stay here.
 */
final class WorkingCopy
{
    /** The one admin account of a desktop working copy. Nobody types its password: the app signs it in (Gate). */
    public const USER = 'desktop';

    public function __construct(public readonly string $dir)
    {
    }

    public function app(): App
    {
        return new App($this->dir);
    }

    /** Make the copy ready for the admin: the folders, the desktop account, a first local build. */
    public function prepare(): array
    {
        if (!is_file("$this->dir/site/config.php")) {
            throw new DesktopException('This working copy has no site.');
        }
        Files::ensureDir("$this->dir/var");
        $state = SiteState::load($this->dir);
        $users = new Users("$this->dir/var/users.json");
        if ($users->get(self::USER) === null) {
            // a long random password that is thrown away: there is no login screen in the desktop app
            $users->add(self::USER, bin2hex(random_bytes(32)), 'admin');
        }
        $built = null;
        if (!is_file($this->app()->outputDir() . '/index.html')) {
            $built = (new Builder($this->app()))->build(View::MODE_LIVE);
        }
        return ['id' => $state->id, 'name' => $this->name(), 'admin' => $this->app()->adminPath(), 'built' => $built !== null];
    }

    /** The site's name from Site details / site/config.php, for the window title. */
    public function name(): string
    {
        $name = trim((string) ($this->app()->config['name'] ?? ''));
        return $name !== '' ? $name : 'Untitled site';
    }
}
