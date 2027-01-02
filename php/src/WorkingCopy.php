<?php

declare(strict_types=1);

namespace LouDesktop;

use Lou\Admin\Desktop;
use Lou\App;
use Lou\Build\Builder;
use Lou\LouException;
use Lou\Plugin\Plugins;
use Lou\Settings;
use Lou\Setup\Migrations;
use Lou\Setup\Updater;
use Lou\SiteConfig;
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

    /**
     * Make the copy ready for the admin: the folders, the desktop profile, the official plugins of the Lou in use
     * (those the site needs are switched on), and a local build when there is none, the site was just read from its file or folder (siteChanged()), or it was made
     * by another Lou version (after a Lou update).
     */
    public function prepare(): array
    {
        if (SiteConfig::nameIn("$this->dir/site") === null) {
            throw new DesktopException('This working copy has no site.');
        }
        if (SiteConfig::formatIn("$this->dir/site") > SiteConfig::FORMAT) {
            throw new DesktopException(SiteFile::NEWER);
        }
        Files::ensureDir("$this->dir/var");
        $state = SiteState::load($this->dir);
        (new SiteHistory($this->dir))->bringIn();
        $this->writeEnv();
        $this->buildHere();
        $this->migrate();
        $plugins = [...$this->syncPlugins(), ...$this->addUsedPlugins()];
        $this->installOwnPlugins();
        $built = null;
        if (is_file($this->dir . self::REBUILD) || !is_file($this->app()->outputDir() . '/index.html') || Updater::needsRebuild($this->app()) || $plugins !== []) {
            $built = (new Builder($this->app()))->build(View::MODE_LIVE);
            @unlink($this->dir . self::REBUILD);
        }
        return ['id' => $state->id, 'name' => $this->name(), 'admin' => $this->app()->adminPath(), 'built' => $built !== null,
            'lou' => App::VERSION, 'plugins' => $plugins];
    }

    /**
     * The local build is always public/ in the working copy: the site's settings may name another folder for a server (or
     * for harm), and a build replaces everything in it. var/settings.json wins over them.
     */
    private function buildHere(): void
    {
        $want = ['output_dir' => 'public', 'output_swap' => 'rename'];
        $app = $this->app();
        if (array_intersect_key($app->settings(), $want) != $want) {
            Settings::update($app, static fn (array $s): array => $want + $s);
        }
    }

    /**
     * A site from before this Lou's file format moves to it (the settings from config.php to config.json), drafts
     * included; its file has it from the next save. It runs config.php, so only after SiteCode's question. A site
     * folder stays as it is: it can be a Git repository whose own Lou is older, and `php lou migrate` is for that.
     */
    private function migrate(): void
    {
        if (is_file("$this->dir/" . SiteFolder::BASE)) {
            return;
        }
        try {
            $r = Migrations::run($this->app(), self::USER);
        } catch (LouException $e) {
            AppLog::line('format', $e->getMessage() . ' sites/' . basename($this->dir));   // it goes on working as it is
            return;
        }
        if ($r !== null) {
            AppLog::line('format', "moved from format {$r['from']} to {$r['to']}, sites/" . basename($this->dir));
            $this->siteChanged();
        }
    }

    private const REBUILD = '/var/desktop-rebuild';

    /** site/ changed without the admin: the local build is out of date until prepare() has built again (a mark on disk, so a failed build is tried again). */
    public function siteChanged(): void
    {
        Files::ensureDir("$this->dir/var");
        touch($this->dir . self::REBUILD);
    }

    /**
     * This copy for another file or folder ("Save as"): drafts, history and caches come along, so the work goes on
     * there. The original copy stays as it is. A copy left from an earlier site at the same path is moved aside.
     */
    public function copyTo(string $dir): void
    {
        if (is_dir($dir) && !@rename($dir, "$dir-old-" . date('YmdHis') . bin2hex(random_bytes(2)))) {
            throw new DesktopException("Cannot move the old working copy $dir aside");
        }
        foreach (Files::listFiles($this->dir) as $rel) {
            // each says how this copy relates to its own file or folder, or what runs in it
            if (in_array($rel, ['var/desktop-file.json', 'var/desktop-folder.json', 'var/deploy-status.json', 'var/deploy.lock'], true)) {
                continue;
            }
            Files::ensureDir(dirname("$dir/$rel"));
            if (!copy("$this->dir/$rel", "$dir/$rel")) {
                throw new DesktopException("Cannot copy $rel");
            }
            @touch("$dir/$rel", (int) filemtime("$this->dir/$rel"));
        }
    }

    /** Lou Desktop's own plugins; .env.php names them as 'app_plugins', so Settings → Plugins says "Part of Lou Desktop" (Lou 0.13.1+). */
    public const OWN_PLUGINS = ['publish'];

    /** Lou Desktop's own admin screens (Publish) as a local plugin of the working copy, always the app's copy, always on. */
    private function installOwnPlugins(): void
    {
        foreach (self::OWN_PLUGINS as $id) {
            $src = dirname(__DIR__) . "/plugins/$id";
            $dst = "$this->dir/local-plugins/$id";
            if (self::treeHash($src) !== self::treeHash($dst)) {
                Files::removeDir($dst);
                foreach (Files::listFiles($src) as $rel) {
                    Files::ensureDir(dirname("$dst/$rel"));
                    copy("$src/$rel", "$dst/$rel");
                }
            }
            $app = $this->app();
            if ((Plugins::of($app)->state()[$id]['enabled'] ?? false) !== true) {
                Settings::update($app, static function (array $s) use ($id): array {
                    $s['plugins'][$id] = ['enabled' => true] + (is_array($s['plugins'][$id] ?? null) ? $s['plugins'][$id] : []);
                    $s['plugins'][$id]['enabled'] = true;
                    return $s;
                });
                Plugins::forget($app);
            }
        }
    }

    private static function treeHash(string $dir): string
    {
        $h = hash_init('sha256');
        foreach (Files::listFiles($dir) as $rel) {
            hash_update($h, $rel . "\0" . hash_file('sha256', "$dir/$rel") . "\0");
        }
        return hash_final($h);
    }

    /**
     * The app's plugins come with its Lou: an installed official plugin older than the copy that came with the Lou in
     * use is replaced by that copy (its settings and data stay). @return list<string> "id version" of those updated
     */
    private function syncPlugins(): array
    {
        $updated = [];
        $app = $this->app();
        foreach (Plugins::seeds($this->dir) as $id => $seed) {
            $json = "$this->dir/plugins/$id/plugin.json";
            $have = is_file($json) ? json_decode((string) file_get_contents($json), true) : null;
            if (is_array($have) && is_string($have['version'] ?? null) && version_compare($seed->version, $have['version'], '>')
                && $seed->fitsLou(App::VERSION)) {
                Plugins::installSeed($app, $id);
                $updated[] = "$id $seed->version";
            }
        }
        if ($updated !== []) {
            Plugins::forget($app);
        }
        return $updated;
    }

    /**
     * A site from a server or a zip brings no plugins, only the templates and forms that use them, and the build stops
     * without them. The official ones come with the app's Lou, so those in use are installed and switched on. Lou
     * doesn't let anyone disable a plugin in use, so this never undoes a choice. @return list<string> ids switched on
     */
    private function addUsedPlugins(): array
    {
        $app = $this->app();
        $seeds = Plugins::seeds($this->dir);
        $want = array_values(array_intersect($this->usedPlugins(), array_keys($seeds)));
        for ($i = 0; $i < count($want); $i++) {   // and what those need themselves
            $want = array_values(array_unique([...$want, ...array_intersect($seeds[$want[$i]]->requires, array_keys($seeds))]));
        }
        $have = Plugins::of($app);
        $add = array_values(array_filter($want, static fn (string $id): bool => !$have->isEnabled($id) && $seeds[$id]->fitsLou(App::VERSION)));
        if ($add === []) {
            return [];
        }
        foreach ($add as $id) {
            if ($have->get($id) === null) {
                Plugins::installSeed($app, $id);
            }
        }
        Settings::update($app, static function (array $s) use ($add): array {
            foreach ($add as $id) {
                $s['plugins'][$id] = ['enabled' => true] + (is_array($s['plugins'][$id] ?? null) ? $s['plugins'][$id] : []);
            }
            return $s;
        });
        Plugins::forget($app);
        return $add;
    }

    /** @return list<string> plugins this site can't be built without: $v-><id> in a template, a form's subscribe action or file field */
    private function usedPlugins(): array
    {
        $used = [];
        foreach (Files::listFiles("$this->dir/site/templates") as $rel) {
            if (str_ends_with($rel, '.php')
                && preg_match_all('/\$v\s*->\s*([a-z][a-z0-9_]*)\s*->/', (string) file_get_contents("$this->dir/site/templates/$rel"), $m)) {
                array_push($used, ...$m[1]);
            }
        }
        foreach ((array) ($this->app()->config['forms'] ?? []) as $form) {
            foreach ((array) ($form['fields'] ?? []) as $rules) {
                if (is_string($rules) && explode('|', $rules)[0] === 'file') {
                    $used[] = 'form-uploads';
                }
            }
            foreach ((array) ($form['actions'] ?? []) as $a) {
                if (is_array($a) && ($a[0] ?? $a['type'] ?? '') === 'subscribe') {
                    $used[] = 'newsletter';
                }
            }
        }
        return array_values(array_unique($used));
    }

    /**
     * True when the working copy can be used as it is instead of unpacking $file again: it has a site, and $file
     * hasn't changed since this copy last opened or saved it. That keeps changes made after the last save, for
     * example when the app or the computer stopped before the window was closed.
     */
    public function canResume(string $file): bool
    {
        $stamp = $this->stamp();
        return SiteConfig::nameIn("$this->dir/site") !== null && $stamp !== null && $stamp['file'] === self::fileId($file);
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
        // local plugins: Lou Desktop's own Publish screen is one (installOwnPlugins)
        if (($env['profile'] ?? null) === App::PROFILE_DESKTOP && ($env['local_plugins'] ?? null) === true && ($env['app_plugins'] ?? null) === self::OWN_PLUGINS) {
            return;
        }
        $env['profile'] = App::PROFILE_DESKTOP;
        $env['local_plugins'] = true;
        $env['app_plugins'] = self::OWN_PLUGINS;
        Fs::write($file, "<?php\n\nreturn " . var_export($env, true) . ";\n");
    }

    /** The site's name from Site details / the site's settings, for the window title. */
    public function name(): string
    {
        $name = trim((string) ($this->app()->config['name'] ?? ''));
        return $name !== '' ? $name : 'Untitled site';
    }
}
