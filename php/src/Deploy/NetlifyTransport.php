<?php

declare(strict_types=1);

namespace LouDesktop\Deploy;

use Lou\Http\HttpClient;

/**
 * Netlify, through its API (file digest deploys, as the Netlify CLI does): each publish is a new deploy that lists
 * every file with its SHA-1; Netlify answers with the ones it doesn't have yet, only those are uploaded, and the
 * deploy goes live when the last one arrives. Files left out of the list are simply not in the new deploy, and every
 * earlier deploy stays in Netlify's list, so a publish can be rolled back there.
 *
 * The site is its name (example-site, or example-site.netlify.app), its own address on Netlify, or its API ID. The
 * token is a personal access token (Netlify → User settings → Applications).
 */
final class NetlifyTransport implements WholeSite
{
    public const API = 'https://api.netlify.com/api/v1';

    private readonly HostApi $api;
    private string $siteId = '';
    private string $deployId = '';
    private bool $live = false;

    public function __construct(
        HttpClient $http,
        private readonly string $site,
        private readonly string $token,
        ?\Closure $sleep = null,
        private readonly int $waitSeconds = 300,
    ) {
        $this->api = new HostApi($http, 'Netlify', sleep: $sleep);
    }

    public static function check(string $site): ?string
    {
        return preg_match('/^[A-Za-z0-9][A-Za-z0-9.-]*$/', $site)
            ? null : 'Give the site\'s name as Netlify shows it, for example example-site or example-site.netlify.app.';
    }

    /** example-site → example-site.netlify.app; an address or an API ID stays as it is */
    public static function siteRef(string $site): string
    {
        $site = strtolower(trim($site));
        return str_contains($site, '.') || preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $site)
            ? $site : "$site.netlify.app";
    }

    public function open(): void
    {
        $site = $this->call('GET', '/sites/' . rawurlencode(self::siteRef($this->site)), null, [200, 404]);
        if ($site['status'] === 404) {
            throw new DeployException("Netlify has no site {$this->site} that this token can see. Create it on Netlify first (Add new site → Deploy manually), then use its name here.");
        }
        $this->siteId = (string) ($site['json']['id'] ?? '');
        if ($this->siteId === '') {
            throw new DeployException('Netlify sent an answer Lou Desktop does not understand.');
        }
    }

    public function plan(array $files, string $buildDir): array
    {
        $digests = [];
        $bySha = [];
        foreach ($files as $rel => $_) {
            $sha = (string) hash_file('sha1', "$buildDir/$rel");
            $digests['/' . $rel] = $sha;
            $bySha[$sha] ??= $rel;   // the same file twice is uploaded once
        }
        $deploy = $this->call('POST', "/sites/{$this->siteId}/deploys",
            ['files' => (object) $digests, 'async' => true, 'title' => 'Published with Lou Desktop'], [200, 201]);
        $this->deployId = (string) ($deploy['json']['id'] ?? '');
        if ($this->deployId === '') {
            throw new DeployException('Netlify did not start the deploy.');
        }
        // a big site is "preparing" for a moment while Netlify compares; then it says what it needs
        $deploy = $this->waitWhile($deploy['json'], ['preparing', 'new', 'pending_review']);
        $required = is_array($deploy['required'] ?? null) ? $deploy['required'] : [];
        $send = [];
        foreach ($required as $sha) {
            if (is_string($sha) && isset($bySha[$sha])) {
                $send[] = $bySha[$sha];
            }
        }
        return $send;
    }

    public function put(string $rel, string $localFile): void
    {
        if (!Deployer::safeRel($rel)) {
            throw new DeployException("Refusing the path $rel.");
        }
        $this->call('PUT', "/deploys/{$this->deployId}/files/" . HostApi::path($rel), (string) file_get_contents($localFile), [200, 201],
            'application/octet-stream');
    }

    public function delete(string $rel): void
    {
        // never called: a file left out of the deploy's list is gone from the site
    }

    public function close(): void
    {
        if ($this->deployId === '') {
            return;
        }
        $deploy = $this->call('GET', "/deploys/{$this->deployId}", null, [200]);
        $deploy = $this->waitWhile($deploy['json'], ['preparing', 'prepared', 'uploading', 'uploaded', 'processing', 'processed', 'new', 'enqueued', 'building']);
        $state = (string) ($deploy['state'] ?? '');
        if ($state !== 'ready') {
            $why = is_string($deploy['error_message'] ?? null) && $deploy['error_message'] !== '' ? ': ' . $deploy['error_message'] : '';
            throw new DeployException("Netlify did not finish the deploy (state: $state$why).");
        }
        $this->live = true;
    }

    public function abort(): void
    {
        if ($this->deployId !== '' && !$this->live) {
            try {   // an unfinished deploy would only sit in Netlify's list
                $this->api->call('POST', self::API . "/deploys/{$this->deployId}/cancel", $this->headers('application/json'), '{}');
            } catch (\Throwable) {
            }
        }
    }

    public function full(): bool
    {
        return false;
    }

    /**
     * @param array<string, mixed> $deploy
     * @param list<string> $states
     * @return array<string, mixed>
     */
    private function waitWhile(array $deploy, array $states): array
    {
        $until = microtime(true) + $this->waitSeconds;
        while (in_array($deploy['state'] ?? '', $states, true)) {
            if (microtime(true) > $until) {
                throw new DeployException('Netlify is taking too long with the deploy. Look at the site\'s Deploys on Netlify, then publish again.');
            }
            $this->api->pause(1.5);
            $deploy = $this->call('GET', "/deploys/{$this->deployId}", null, [200])['json'];
        }
        return $deploy;
    }

    /** @return array<string, string> */
    private function headers(string $type): array
    {
        return ['Authorization' => 'Bearer ' . $this->token, 'Content-Type' => $type, 'Accept' => 'application/json'];
    }

    /**
     * @param array<string, mixed>|string|null $body an array is sent as JSON
     * @param list<int> $ok
     * @return array{status: int, json: array<string, mixed>}
     */
    private function call(string $method, string $path, array|string|null $body, array $ok, string $type = 'application/json'): array
    {
        $res = $this->api->call($method, self::API . $path, $this->headers($type),
            is_array($body) ? (string) json_encode($body, JSON_UNESCAPED_SLASHES) : $body);
        if (!in_array($res['status'], $ok, true)) {
            $msg = is_array($res['json']) && is_string($res['json']['message'] ?? null) ? $res['json']['message'] : "HTTP {$res['status']}";
            throw new DeployException(match ($res['status']) {
                401 => 'Netlify did not accept the token (expired or mistyped?).',
                403 => "Netlify refused: $msg. Can this token change the site?",
                422 => "Netlify refused the deploy: $msg.",
                default => "Netlify refused: $msg.",
            });
        }
        return ['status' => $res['status'], 'json' => is_array($res['json']) ? $res['json'] : []];
    }
}
