<?php

declare(strict_types=1);

namespace LouDesktop\Deploy;

use Lou\App;
use Lou\Build\Builder;
use Lou\Build\BuildLock;
use Lou\Build\Job;
use Lou\Http\HttpClient;
use Lou\Build\StaticExport;
use Lou\Support\Fs;
use Lou\View;
use LouDesktop\AppLog;
use LouDesktop\Files;
use LouDesktop\Secrets;
use LouDesktop\WorkingCopy;

/**
 * Publishing a site to a target, the same way for every kind of target:
 *
 *  1. build this computer's own live copy (public/) unless it is up to date, and take its files (StaticExport's list: no
 *     PHP, no admin files) into a temporary folder,
 *  2. hash every file and compare with the manifest of the last deploy to this target (.lou/deploys/<id>.json),
 *  3. send only new and changed files (pictures, styles and scripts first, pages last, so a page never points to
 *     something not there yet), then remove the files the last deploy sent that are gone now.
 *
 * Only files an earlier deploy sent are ever removed. If sending stops halfway, the manifest records what did arrive,
 * so the next deploy carries on from there. A target that is always written whole (a zip) skips the comparison.
 */
final class Deployer
{
    /** @var \Closure(array<string, mixed>): Transport */
    private \Closure $make;

    /** @param (callable(array<string, mixed>, Secrets): Transport)|null $make for tests: builds a target's transport */
    public function __construct(
        private readonly WorkingCopy $copy,
        private readonly Secrets $secrets,
        ?callable $make = null,
    ) {
        $this->make = $make !== null
            ? fn (array $t): Transport => $make($t, $this->secrets)
            : fn (array $t): Transport => self::transport($t, $this->secrets);
    }

    public function targets(): Targets
    {
        return new Targets($this->copy->dir);
    }

    public function status(): Status
    {
        return new Status($this->copy->dir);
    }

    /** A problem with a target's settings (before anything is sent), or null. @param array<string, mixed> $settings */
    public static function transportProblem(string $type, array $settings): ?string
    {
        return match ($type) {
            'folder' => FolderTransport::check((string) ($settings['path'] ?? '')),
            'zip'    => ZipTransport::check((string) ($settings['path'] ?? '')),
            'ftp', 'sftp' => self::serverProblem($settings),
            'github' => GitHubPagesTransport::check((string) ($settings['repo'] ?? ''), (string) ($settings['branch'] ?? ''), (string) ($settings['domain'] ?? '')),
            'gitlab' => GitLabPagesTransport::check((string) ($settings['url'] ?? ''), (string) ($settings['project'] ?? ''), (string) ($settings['branch'] ?? '')),
            'netlify' => NetlifyTransport::check((string) ($settings['site'] ?? '')),
            'cloudflare' => CloudflarePagesTransport::check((string) ($settings['account'] ?? ''), (string) ($settings['project'] ?? ''), (string) ($settings['branch'] ?? '')),
            default  => null,
        };
    }

    /** @param array<string, mixed> $settings */
    private static function serverProblem(array $settings): ?string
    {
        $host = (string) ($settings['host'] ?? '');
        if (!preg_match('/^[A-Za-z0-9.-]+$/', $host) && filter_var(trim($host, '[]'), FILTER_VALIDATE_IP) === false) {
            return 'Give the server\'s name without ftp:// or a path, for example ftp.example.com.';
        }
        $port = (string) ($settings['port'] ?? '');
        if ($port !== '' && (!ctype_digit($port) || (int) $port < 1 || (int) $port > 65535)) {
            return 'The port is a number from 1 to 65535.';
        }
        return RemotePath::checkFolder((string) ($settings['folder'] ?? ''));
    }

    /**
     * @param array<string, mixed> $target
     * @param ?\Closure(float): void $sleep for tests: the pause between tries and status checks
     */
    public static function transport(array $target, Secrets $secrets, ?HttpClient $http = null, ?\Closure $sleep = null): Transport
    {
        $s = $target['settings'];
        $secret = static fn (string $f): string => (string) Targets::secret($target, $f, $secrets);
        if (Targets::moved($target, $secrets)) {
            throw new DeployException('The password or token saved for this place belongs to another server than the one it names now. '
                . 'Check the server under Change, and type the password or token again. Nothing was sent.');
        }
        $port = static fn (int $default): int => ($s['port'] ?? '') !== '' ? (int) $s['port'] : $default;
        return match ($target['type']) {
            'folder' => new FolderTransport((string) $s['path']),
            'zip'    => new ZipTransport((string) $s['path']),
            'ftp'    => new FtpTransport((string) $s['host'], $port(21), (string) $s['user'], $secret('password'),
                (string) ($s['folder'] ?? ''), (bool) ($s['secure'] ?? true), (string) ($s['cert_key'] ?? '')),
            'sftp'   => new SftpTransport((string) $s['host'], $port(22), (string) $s['user'], $secret('password'), $secret('private_key'),
                (string) ($s['folder'] ?? ''), (string) ($s['host_key'] ?? '')),
            'github' => new GitHubPagesTransport($http ?? new KeepAliveHttp(60), (string) $s['repo'],
                ($s['branch'] ?? '') !== '' ? (string) $s['branch'] : 'gh-pages', $secret('token'), (string) ($s['domain'] ?? ''), $sleep),
            'gitlab' => new GitLabPagesTransport($http ?? new KeepAliveHttp(120), (string) ($s['url'] ?? ''), (string) $s['project'],
                (string) ($s['branch'] ?? ''), $secret('token'), $sleep),
            'netlify' => new NetlifyTransport($http ?? new KeepAliveHttp(120), (string) $s['site'], $secret('token'), $sleep),
            'cloudflare' => new CloudflarePagesTransport($http ?? new KeepAliveHttp(120), (string) $s['account'], (string) $s['project'],
                (string) ($s['branch'] ?? ''), $secret('token'), $sleep),
            default  => throw new DeployException('Unknown kind of target.'),
        };
    }

    /**
     * Publish to one target. Status goes to var/deploy-status.json as it runs.
     * @return array{target: string, name: string, files: int, sent: int, removed: int, unchanged: int, bytes: int, pages: int, ms: int, warnings: list<string>}
     */
    public function run(string $id): array
    {
        if ($this->targets()->get($id) === null) {
            throw new DeployException('That target no longer exists.');
        }
        [$end, $error] = $this->all([$id])[0];
        if ($error !== null) {
            throw $error;
        }
        unset($end['state']);
        return $end;
    }

    /**
     * Publish to several targets, one after another. One that fails doesn't stop the others; Cancel stops them all.
     * The status at the end is that of the first one that needs a look (or the last), with all of them under "places".
     * @param list<string> $ids
     * @return list<array<string, mixed>> how each one ended: state, target, name, …
     */
    public function runAll(array $ids): array
    {
        return array_column($this->all($ids), 0);
    }

    /** @param list<string> $ids @return list<array{0: array<string, mixed>, 1: ?\Throwable}> */
    private function all(array $ids): array
    {
        $status = $this->status();
        if (!$status->lock()) {
            throw new DeployException('This site is being published already.');
        }
        $ended = [];
        try {
            foreach ($ids as $i => $id) {
                $ended[] = $one = $this->one($id, count($ids) > 1 ? ['part' => $i, 'parts' => count($ids)] : []);
                AppLog::line('publish', self::logLine($this->targets()->get($id)['type'] ?? '?', $one[0]) . ', sites/' . basename($this->copy->dir));
                if ($one[0]['state'] === 'cancelled') {
                    break;
                }
            }
        } finally {
            // how it ended is told last: whoever reads it can publish again at once, without waiting for the cleaning up
            $ends = array_column($ended, 0);
            $look = array_values(array_filter($ends, static fn (array $e): bool => $e['state'] !== 'done'))[0] ?? end($ends) ?: ['state' => 'stopped'];
            $status->forgetCancel();
            $status->write($look + (count($ids) > 1 ? ['places' => $ends] : []));
            $status->unlock();
        }
        return $ended;
    }

    /** @param array<string, mixed> $end how one place ended, for the log: what kind of place, not its address */
    private static function logLine(string $type, array $end): string
    {
        return "$type " . match ($end['state']) {
            'done'   => "done in {$end['ms']} ms: {$end['sent']} sent, {$end['removed']} removed, {$end['unchanged']} unchanged"
                . ($end['warnings'] === [] ? '' : ', warnings: ' . implode(' ', $end['warnings'])),
            'failed' => 'failed: ' . $end['error'],
            'ask'    => 'stopped to ask about the server',
            default  => (string) $end['state'],
        };
    }

    /**
     * @param array<string, int> $part which of several places this is, for the progress page
     * @return array{0: array<string, mixed>, 1: ?\Throwable} how it ended, and why it did not finish
     */
    private function one(string $id, array $part): array
    {
        $targets = $this->targets();
        $target = $targets->get($id);
        $about = ['target' => $id, 'name' => $target['name'] ?? ''];
        $base = $about + $part;
        $status = $this->status();
        $t0 = hrtime(true);
        $tmp = $this->copy->app()->varDir . '/desktop-deploy-' . bin2hex(random_bytes(4));
        try {
            if ($target === null) {
                throw new DeployException('That target no longer exists.');
            }
            $app = $this->copy->app();
            $transport = ($this->make)($target);
            if ($transport instanceof ChecksServer && $targets->manifest($id) === null) {
                $transport->checkServer();   // the first time: a question about the server comes before the long build
            }
            self::stopIfCancelled($status);
            if (self::upToDate($app)) {
                $base['built'] = true;   // no building part in the progress bar
                $built = ['warnings' => []];
            } else {
                $built = $this->build($app, $status, $base);
            }
            $built['pages'] = self::take($app, $tmp);
            $files = [];
            $sub = SubFolder::for($target, $app);
            foreach ((new StaticExport($app))->files($tmp) as $rel) {
                if ($sub !== null && SubFolder::touches($rel)) {
                    $contents = $sub->contents($rel, (string) file_get_contents("$tmp/$rel"));
                    unlink("$tmp/$rel");   // may be a hard link to the site's own file, which must stay as it is
                    file_put_contents("$tmp/$rel", $contents);
                }
                $files[$rel] = (string) hash_file('sha256', "$tmp/$rel");
            }
            foreach (HostFiles::for($target, $app, $tmp) as $rel => $contents) {
                @unlink("$tmp/$rel");   // a hard link too, maybe
                file_put_contents("$tmp/$rel", $contents);
                $files[$rel] = hash('sha256', $contents);
            }

            $whole = $transport instanceof WholeSite;
            $last = $targets->manifest($id)['files'] ?? [];
            $last = is_array($last) ? array_filter($last, 'is_string') : [];
            $send = $transport->full() ? array_keys($files) : array_keys(array_filter($files, static fn (string $h, string $rel): bool => ($last[$rel] ?? null) !== $h, ARRAY_FILTER_USE_BOTH));
            $remove = $transport->full() || $whole ? [] : array_values(array_diff(array_keys($last), array_keys($files)));

            $done = $transport->full() ? [] : $last;   // what the target holds, as far as we know
            $n = 0;
            $bytes = 0;
            $status->write($base + ['state' => 'running', 'step' => 'send', 'done' => 0, 'total' => count($send) + count($remove)]);
            try {
                $transport->open();
                if ($whole) {
                    // the host compares for us: it names what it lacks, and a deploy holds exactly $files
                    $send = $transport->plan($files, $tmp);
                }
                usort($send, static fn (string $a, string $b): int => [self::isPage($a), $a] <=> [self::isPage($b), $b]);
                $total = count($send) + count($remove);
                foreach ($send as $rel) {
                    self::stopIfCancelled($status);
                    if (basename($rel) === '.htaccess' && !isset($last[$rel]) && $transport instanceof SetsAside && $transport->setAside($rel, HostFiles::ASIDE)) {
                        $built['warnings'][] = "There was a $rel file already. It is still there, as $rel" . HostFiles::ASIDE . '.';
                    }
                    $transport->put($rel, "$tmp/$rel");
                    if (!$whole) {
                        $done[$rel] = $files[$rel];
                    }
                    $bytes += (int) filesize("$tmp/$rel");
                    $this->progress($status, $base, ++$n, $total, $rel);
                }
                foreach ($remove as $rel) {
                    self::stopIfCancelled($status);
                    $transport->delete($rel);
                    unset($done[$rel]);
                    $this->progress($status, $base, ++$n, $total, $rel);
                }
                $transport->close();
            } catch (\Throwable $e) {
                $transport->abort();
                if (!$transport->full()) {
                    // what arrived is known file by file, except where nothing lands before the commit at the end
                    $targets->saveManifest($id, $transport instanceof CommitsAtClose ? $last : $done, false);
                }
                throw $e;
            }
            $targets->saveManifest($id, $files, true);
            if ($whole) {
                $remove = array_values(array_diff(array_keys($last), array_keys($files)));   // gone with the new deploy
            }
            return [['state' => 'done'] + $about + ['files' => count($files), 'sent' => count($send), 'removed' => count($remove),
                'unchanged' => count($files) - count($send), 'bytes' => $bytes, 'pages' => (int) $built['pages'],
                'ms' => intdiv(hrtime(true) - $t0, 1_000_000), 'warnings' => array_values($built['warnings'])], null];
        } catch (DeployCancelled $e) {
            return [$about + ['state' => 'cancelled'], $e];
        } catch (UnknownServer $e) {
            return [$about + ['state' => 'ask', 'setting' => $e->setting, 'key' => $e->key, 'host' => $e->host, 'about' => $e->about], $e];
        } catch (\Throwable $e) {
            $message = $e instanceof DeployException ? $e->getMessage() : 'Publishing stopped: ' . $e->getMessage();
            return [$about + ['state' => 'failed', 'error' => $message], $e instanceof DeployException ? $e : new DeployException($message, 0, $e)];
        } finally {
            Files::removeDir($tmp);
        }
    }

    /** Whether public/, this computer's own live build, holds what is in site/ now. */
    private static function upToDate(App $app): bool
    {
        $file = $app->varDir . '/live.json';
        $live = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        // (built today: a page may show the date it was built on)
        return is_array($live) && ($live['lou'] ?? '') === App::VERSION && substr((string) ($live['at'] ?? ''), 0, 10) === gmdate('Y-m-d')
            && is_file($app->outputDir() . '/index.html') && ($live['site_hash'] ?? '') === Builder::siteHash($app);
    }

    /** The live build's files into $tmp, as hard links where possible: a host may need some of them changed. Returns the number of pages. */
    private static function take(App $app, string $tmp): int
    {
        return BuildLock::run($app, static function () use ($app, $tmp): int {
            $dir = $app->outputDir();
            $pages = 0;
            foreach ((new StaticExport($app))->files($dir, true) as $rel) {   // with .htaccess: HostFiles reads it
                Fs::copyFile("$dir/$rel", "$tmp/$rel", true);
                $pages += self::isPage($rel);
            }
            return $pages;
        });
    }

    /**
     * Lou's live build into public/, in short parts so the progress page can show how far it is.
     * @param array<string, mixed> $base
     * @return array{warnings: list<string>}
     */
    private function build(App $app, Status $status, array $base): array
    {
        if (($job = Job::active($app)) !== null) {
            throw Job::busy($job);
        }
        $builder = new Builder($app);
        $state = BuildLock::run($app, static fn (): array => $builder->begin(View::MODE_LIVE));
        try {
            do {
                $status->write($base + ['state' => 'running', 'step' => 'build', 'done' => (int) $state['next'], 'total' => (int) $state['total']]);
                self::stopIfCancelled($status);
                $rendered = BuildLock::run($app, static function () use ($builder, &$state): bool {
                    return $builder->step($state, microtime(true) + 0.5);
                });
            } while (!$rendered);
            $status->write($base + ['state' => 'running', 'step' => 'build', 'done' => (int) $state['total'], 'total' => (int) $state['total']]);
            return ['warnings' => BuildLock::run($app, static fn (): array => $builder->end($state))['warnings']];
        } catch (\Throwable $e) {
            $builder->abandon($state);
            throw $e;
        }
    }

    private static function stopIfCancelled(Status $status): void
    {
        if ($status->cancelled()) {
            throw new DeployCancelled();
        }
    }

    /** Safe relative path inside a target: no .., no absolute paths, no backslashes. */
    public static function safeRel(string $rel): bool
    {
        return $rel !== '' && !str_starts_with($rel, '/') && !str_contains($rel, '\\') && !str_contains($rel, "\0")
            && !in_array('..', explode('/', $rel), true) && !preg_match('#^[A-Za-z]:#', $rel);
    }

    private static function isPage(string $rel): int
    {
        return preg_match('/\.html?$/i', $rel) ? 1 : 0;
    }

    /** @param array<string, mixed> $base */
    private function progress(Status $status, array $base, int $n, int $total, string $rel): void
    {
        // a status write per file would slow a big first deploy down; a few per second is plenty
        static $last = 0.0;
        $now = microtime(true);
        if ($n === $total || $now - $last > 0.25) {
            $last = $now;
            $status->write($base + ['state' => 'running', 'step' => 'send', 'done' => $n, 'total' => $total, 'file' => $rel]);
        }
    }
}
