<?php

declare(strict_types=1);

namespace LouDesktop\Deploy;

use LouDesktop\Secrets;

/**
 * A site's deploy targets: .lou/targets.json in the working copy, so they travel with the .lou file. No secrets in
 * it: passwords and tokens go to the keychain (Secrets) under "target.<id>.<field>".
 *
 * The .lou file may come back from someone else with another server in it, while the ids that lead to the saved
 * passwords are the same. So the server a password was typed for is kept with it ("target.<id>.for"), and it is
 * never sent to another one (moved()).
 *
 * A target: {id, type, name, off, settings: {…}}; off: not ticked on the Publish page. Each type says which settings it has (TYPES) and which of them are
 * secret.
 */
final class Targets
{
    /**
     * type => [label, settings => [field => [label, kind (text|path|secret|bool), required, help, default]]]
     * @var array<string, array{label: string, settings: array<string, array{0: string, 1: string, 2: bool, 3?: string, 4?: bool}>}>
     */
    public const TYPES = [
        'folder' => ['label' => 'A folder on this computer', 'settings' => [
            'path' => ['Folder', 'path', true, 'The full path, for example /Users/me/Sites/example or C:\\Sites\\example. Files an earlier publish put there are updated or removed; nothing else in the folder is touched.'],
            'htaccess' => ['Settings for an Apache web host (.htaccess)', 'bool', false, 'For files that end up on an Apache or LiteSpeed web host. Adds the site\'s own not-found page, real redirects and security headers. A .htaccess file that is there already is kept as .htaccess.before-lou.', false],
        ]],
        'zip' => ['label' => 'A zip file', 'settings' => [
            'path' => ['Zip file', 'path', true, 'The full path of the .zip file to write, for example /Users/me/Desktop/example-site.zip. Each publish writes the whole site again.'],
            'htaccess' => ['Settings for an Apache web host (.htaccess)', 'bool', false, 'For files that end up on an Apache or LiteSpeed web host. Adds the site\'s own not-found page, real redirects and security headers. A .htaccess file that is there already is kept as .htaccess.before-lou.', false],
        ]],
        'ftp' => ['label' => 'A web host over FTP', 'settings' => [
            'host'     => ['Server', 'text', true, 'From your host, for example ftp.example.com.'],
            'port'     => ['Port', 'text', false, 'Leave empty for 21.'],
            'user'     => ['User name', 'text', true],
            'password' => ['Password', 'secret', true],
            'folder'   => ['Folder on the server', 'text', false, 'Where the site\'s files go, for example /public_html. Empty: the folder you land in after signing in.'],
            'secure'   => ['Encrypted (FTPS)', 'bool', false, 'Recommended. Untick only if your host offers plain FTP alone.', true],
            'htaccess' => ['Settings for an Apache web host (.htaccess)', 'bool', false, 'Most web hosts use Apache or LiteSpeed. Adds the site\'s own not-found page, real redirects and security headers. A .htaccess file that is there already is kept as .htaccess.before-lou. If the site shows a server error afterwards, untick this and publish again.', true],
        ]],
        'sftp' => ['label' => 'A web host over SFTP (SSH)', 'settings' => [
            'host'        => ['Server', 'text', true, 'For example ssh.example.com.'],
            'port'        => ['Port', 'text', false, 'Leave empty for 22.'],
            'user'        => ['User name', 'text', true],
            'password'    => ['Password', 'secret', false, 'Or the private key\'s passphrase when you give a key.'],
            'private_key' => ['Private key', 'secret', false, 'Paste the whole key (-----BEGIN … KEY----- …) to sign in with a key instead of a password.'],
            'folder'      => ['Folder on the server', 'text', false, 'Where the site\'s files go, for example /var/www/example.com. Empty: your home folder.'],
            'htaccess' => ['Settings for an Apache web host (.htaccess)', 'bool', false, 'Most web hosts use Apache or LiteSpeed. Adds the site\'s own not-found page, real redirects and security headers. A .htaccess file that is there already is kept as .htaccess.before-lou. If the site shows a server error afterwards, untick this and publish again.', true],
        ]],
        'github' => ['label' => 'GitHub Pages', 'settings' => [
            'repo'   => ['Repository', 'text', true, 'owner/name, for example acme/example-site. It may be new and empty. After the first publish, choose "Deploy from a branch" and the branch below in the repository\'s Settings → Pages. The site is then at owner.github.io/name/.'],
            'branch' => ['Branch', 'text', false, 'Leave empty for gh-pages. Each publish is one commit on it.'],
            'domain' => ['Domain', 'text', false, 'Leave empty for the address at github.io. Only for a domain of your own that points to GitHub Pages, for example www.example.com.'],
            'token'  => ['Access token', 'secret', true, 'A fine-grained personal access token for this repository only, with Contents: read and write (github.com → Settings → Developer settings).'],
        ]],
        'gitlab' => ['label' => 'GitLab Pages', 'settings' => [
            'project' => ['Project', 'text', true, 'group/name, for example acme/example-site. The site goes into its public/ folder, with a small .gitlab-ci.yml that publishes it.'],
            'branch'  => ['Branch', 'text', false, 'Leave empty for the project\'s default branch.'],
            'url'     => ['GitLab address', 'text', false, 'Leave empty for gitlab.com. For a GitLab of your own, for example https://gitlab.example.com.'],
            'token'   => ['Access token', 'secret', true, 'A project access token with the api scope and the Maintainer role (the project\'s Settings → Access tokens).'],
        ]],
        'netlify' => ['label' => 'Netlify', 'settings' => [
            'site'  => ['Site', 'text', true, 'The site\'s name, for example example-site (from example-site.netlify.app). Create the site on Netlify first: Add new site → Deploy manually.'],
            'token' => ['Access token', 'secret', true, 'A personal access token (Netlify → User settings → Applications → Personal access tokens).'],
        ]],
        'cloudflare' => ['label' => 'Cloudflare Pages', 'settings' => [
            'account' => ['Account ID', 'text', true, 'On the account\'s overview page in the Cloudflare dashboard (32 letters and digits).'],
            'project' => ['Project name', 'text', true, 'For example example-site (the site is then at example-site.pages.dev). Made for you if it doesn\'t exist yet.'],
            'branch'  => ['Branch', 'text', false, 'Leave empty to publish the live site. Any other name makes a preview at <name>.<project>.pages.dev.'],
            'token'   => ['API token', 'secret', true, 'A Cloudflare API token with Account → Cloudflare Pages → Edit (My Profile → API Tokens → Create Token).'],
        ]],
    ];

    /** Settings a target keeps that aren't in its form, and the fields that make them out of date when changed. */
    private const KEPT = ['host_key' => ['host', 'port'], 'cert_key' => ['host', 'port']];

    public function __construct(private readonly string $work)
    {
    }

    /** @return array<string, array{id: string, type: string, name: string, off: bool, settings: array<string, mixed>}> by id */
    public function all(): array
    {
        $file = $this->file();
        $data = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        $out = [];
        foreach (is_array($data['targets'] ?? null) ? $data['targets'] : [] as $t) {
            if (is_array($t) && self::validId($t['id'] ?? null) && isset(self::TYPES[$t['type'] ?? ''])) {
                $out[$t['id']] = ['id' => $t['id'], 'type' => $t['type'], 'name' => (string) ($t['name'] ?? ''), 'off' => ($t['off'] ?? false) === true,
                    'settings' => is_array($t['settings'] ?? null) ? $t['settings'] : []];
            }
        }
        return $out;
    }

    /** @return array{id: string, type: string, name: string, off: bool, settings: array<string, mixed>}|null */
    public function get(string $id): ?array
    {
        return $this->all()[$id] ?? null;
    }

    /**
     * Add or change a target from a form: plain settings into targets.json, secret ones into the keychain (an empty
     * secret field keeps the one saved before). Returns the target's id.
     * @param array<string, string> $input
     */
    public function save(?string $id, string $type, string $name, array $input, Secrets $secrets): string
    {
        if (!isset(self::TYPES[$type])) {
            throw new DeployException('Unknown kind of target.');
        }
        $all = $this->all();
        if ($id !== null && (!isset($all[$id]) || $all[$id]['type'] !== $type)) {
            throw new DeployException('That target no longer exists.');
        }
        $id ??= bin2hex(random_bytes(6));
        $settings = [];
        $typed = [];
        $needed = [];
        foreach (self::TYPES[$type]['settings'] as $field => [$label, $kind, $required]) {
            $value = trim((string) ($input[$field] ?? ''));
            if ($kind === 'secret') {
                if ($value !== '') {
                    $typed[$field] = $value;
                } elseif ($required) {
                    $needed[$field] = $label;
                }
                continue;
            }
            if ($kind === 'bool') {
                $settings[$field] = $value === '1';
                continue;
            }
            if ($required && $value === '') {
                throw new DeployException("$label is needed.");
            }
            if ($field === 'domain') {   // an address pasted from the browser is fine too
                $value = strtolower((string) preg_replace('#^https?://|/+$#i', '', $value));
            }
            $settings[$field] = $value;
        }
        // secrets saved for another server don't count: they were typed for that one
        $target = ['id' => $id, 'type' => $type, 'settings' => $settings];
        $moved = self::moved($target, $secrets);
        foreach ($needed as $field => $label) {
            if (self::secret($target, $field, $secrets) === null) {
                throw new DeployException($moved ? "The server is another one now, so type this again: $label." : "$label is needed.");
            }
        }
        if ($type === 'sftp' && $typed === [] && self::secret($target, 'password', $secrets) === null && self::secret($target, 'private_key', $secrets) === null) {
            throw new DeployException($moved ? 'The server is another one now, so give the password or the private key again.' : 'Give a password or a private key.');
        }
        // what the app learned on its own (SFTP: the server's host key) stays unless the server changed
        foreach (self::KEPT as $key => $dependsOn) {
            $before = $all[$id]['settings'] ?? [];
            $same = array_reduce($dependsOn, static fn (bool $c, string $f): bool => $c && ($before[$f] ?? null) === ($settings[$f] ?? null), true);
            if (isset($before[$key]) && $same) {
                $settings[$key] = $before[$key];
            }
        }
        $problem = Deployer::transportProblem($type, $settings);
        if ($problem !== null) {
            throw new DeployException($problem);
        }
        if ($typed !== []) {
            if ($moved) {
                self::forget($id, $type, $secrets);
            }
            foreach ($typed as $field => $value) {
                $secrets->set("target.$id.$field", $value);
            }
            if (self::server($target) !== null) {
                $secrets->set("target.$id.for", self::server($target));
            }
        }
        // another server, folder or project holds nothing of this site yet: what was sent to the old one doesn't count
        $place = static fn (array $s): array => array_diff_key($s, self::KEPT, ['secure' => true, 'htaccess' => true, 'domain' => true]);
        if (isset($all[$id]) && $place($all[$id]['settings']) != $place($settings)) {
            @unlink($this->manifestFile($id));
        }
        $name = trim($name) !== '' ? trim($name) : self::TYPES[$type]['label'];
        $all[$id] = ['id' => $id, 'type' => $type, 'name' => mb_substr($name, 0, 80), 'off' => $all[$id]['off'] ?? false, 'settings' => $settings];
        $this->write($all);
        return $id;
    }

    /**
     * The server a target's password or token goes to, null where the kind of target says it (GitHub, Netlify, …).
     * @param array<string, mixed> $target
     */
    private static function server(array $target): ?string
    {
        $s = $target['settings'];
        $str = static fn (string $k, string $default): string => is_scalar($s[$k] ?? null) && (string) $s[$k] !== '' ? strtolower((string) $s[$k]) : $default;
        return match ($target['type']) {
            // without encryption is another place too: the password would travel readable
            'ftp'    => (($s['secure'] ?? true) ? 'ftps://' : 'ftp://') . $str('host', '') . ':' . (int) $str('port', '21'),
            'sftp'   => 'sftp://' . $str('host', '') . ':' . (int) $str('port', '22'),
            'gitlab' => rtrim($str('url', GitLabPagesTransport::DEFAULT_URL), '/'),
            default  => null,
        };
    }

    /**
     * True when the secrets saved for this target were typed for another server than the one it names now.
     * @param array<string, mixed> $target
     */
    public static function moved(array $target, Secrets $secrets): bool
    {
        $server = self::server($target);
        if ($server === null || $secrets->get("target.{$target['id']}.for") === $server) {
            return false;
        }
        foreach (self::TYPES[$target['type']]['settings'] as $field => [, $kind]) {
            if ($kind === 'secret' && $secrets->get("target.{$target['id']}.$field") !== null) {
                return true;
            }
        }
        return false;
    }

    /** A target's saved secret; null when there is none, or it was typed for another server. @param array<string, mixed> $target */
    public static function secret(array $target, string $field, Secrets $secrets): ?string
    {
        return self::moved($target, $secrets) ? null : $secrets->get("target.{$target['id']}.$field");
    }

    private static function forget(string $id, string $type, Secrets $secrets): void
    {
        foreach (self::TYPES[$type]['settings'] as $field => [, $kind]) {
            if ($kind === 'secret') {
                $secrets->delete("target.$id.$field");
            }
        }
        $secrets->delete("target.$id.for");
    }

    /** Set one setting the app learned (not from the form), e.g. an SFTP host key. */
    public function remember(string $id, string $key, string $value): void
    {
        $all = $this->all();
        if (isset($all[$id]) && isset(self::KEPT[$key])) {
            $all[$id]['settings'][$key] = $value;
            $this->write($all);
        }
    }

    /** The places ticked on the Publish page, kept for the next time: one someone unticked must not get the site by surprise. @param list<string> $ids */
    public function tick(array $ids): void
    {
        $all = $this->all();
        $new = $all;
        foreach (array_keys($new) as $id) {
            $new[$id]['off'] = !in_array($id, $ids, true);
        }
        if ($new !== $all) {
            $this->write($new);
        }
    }

    public function delete(string $id, Secrets $secrets): void
    {
        $all = $this->all();
        $t = $all[$id] ?? null;
        if ($t === null) {
            return;
        }
        self::forget($id, $t['type'], $secrets);
        unset($all[$id]);
        $this->write($all);
        @unlink($this->manifestFile($id));
    }

    /** The last deploy to a target: {at, lou, files: {path: sha256}}, or null before the first one. */
    public function manifest(string $id): ?array
    {
        $file = $this->manifestFile($id);
        $m = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        return is_array($m) && is_array($m['files'] ?? null) ? $m : null;
    }

    /**
     * Forget what the files at the target hold, but not which files they are: the next deploy sends every file again
     * and still removes the ones the site no longer has. For when someone changed files on the server.
     */
    public function resend(string $id): void
    {
        $m = $this->manifest($id);
        if ($m !== null) {
            $this->saveManifest($id, array_map(static fn (): string => '', $m['files']), false);
        }
    }

    /** @param array<string, string> $files */
    public function saveManifest(string $id, array $files, bool $complete): void
    {
        ksort($files);
        self::writeJson($this->manifestFile($id), ['at' => gmdate('c'), 'complete' => $complete, 'lou' => \Lou\App::VERSION, 'files' => $files]);
    }

    /** Where a target sends the site, in a few words for the list (a path, a server, a repository, a project). @param array<string, mixed> $target */
    public static function where(array $target): string
    {
        $s = $target['settings'] ?? [];
        $str = static fn (string $k): string => is_scalar($s[$k] ?? null) ? (string) $s[$k] : '';
        return match ($target['type'] ?? '') {
            'folder', 'zip' => $str('path'),
            'ftp', 'sftp' => $str('host') . '/' . ltrim($str('folder'), '/'),
            'github' => $str('repo') . ($str('branch') !== '' ? ' (' . $str('branch') . ')' : ''),
            'gitlab' => $str('project') . ($str('branch') !== '' ? ' (' . $str('branch') . ')' : ''),
            'netlify' => NetlifyTransport::siteRef($str('site')),
            'cloudflare' => $str('project') . '.pages.dev' . ($str('branch') !== '' ? ' (' . $str('branch') . ')' : ''),
            default => '',
        };
    }

    /** The web address of the site at a target, where the target alone says it (GitHub Pages, Netlify, Cloudflare Pages). @param array<string, mixed> $target */
    public static function address(array $target, \Lou\App $app): ?string
    {
        return match ($target['type'] ?? '') {
            'github' => SubFolder::address($target, $app),
            'netlify' => 'https://' . self::where($target) . '/',
            'cloudflare' => ($target['settings']['branch'] ?? '') === '' ? 'https://' . self::where($target) . '/' : null,
            default => null,
        };
    }

    /**
     * Where the published site is, when Settings doesn't say (no site address there, or one at github.io, which can't
     * name the repository's folder): the address of the target published to last. Null: go by Settings.
     */
    public function publishedAt(\Lou\App $app): ?string
    {
        $host = strtolower((string) parse_url((string) $app->config['base_url'], PHP_URL_HOST));
        if ($app->baseUrlConfigured() && !str_ends_with($host, '.github.io')) {
            return null;
        }
        [$last, $address] = ['', null];
        foreach ($this->all() as $id => $t) {
            $at = (string) ($this->manifest($id)['at'] ?? '');
            $url = $at > $last ? self::address($t, $app) : null;
            if ($url !== null) {
                [$last, $address] = [$at, $url];
            }
        }
        return $address;
    }

    public static function validId(mixed $id): bool
    {
        return is_string($id) && (bool) preg_match('/^[a-f0-9]{12}$/', $id);
    }

    private function file(): string
    {
        return "$this->work/.lou/targets.json";
    }

    private function manifestFile(string $id): string
    {
        if (!self::validId($id)) {
            throw new DeployException('Not a target id.');
        }
        return "$this->work/.lou/deploys/$id.json";
    }

    /** @param array<string, array<string, mixed>> $all */
    private function write(array $all): void
    {
        self::writeJson($this->file(), ['format' => 1, 'targets' => array_values($all)]);
    }

    /** @param array<string, mixed> $data */
    private static function writeJson(string $file, array $data): void
    {
        \LouDesktop\Files::ensureDir(dirname($file));
        $tmp = "$file.tmp-" . bin2hex(random_bytes(4));
        file_put_contents($tmp, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
        \LouDesktop\Files::replace($tmp, $file);
    }
}
