<?php

declare(strict_types=1);

namespace LouDesktop\Deploy;

use Lou\Http\HttpClient;

/**
 * Cloudflare Pages, through its Direct Upload API (as Wrangler does): every file gets a content hash, Cloudflare
 * says which hashes it lacks, only those are uploaded (in bundles), and a new deployment is made from the full list of
 * paths and hashes. Earlier deployments stay in Cloudflare's list for rollback. A project that doesn't exist yet is
 * created (production branch "main").
 *
 * The token is a Cloudflare API token with "Cloudflare Pages: Edit" on the account. The account ID is on the
 * account's overview page in the Cloudflare dashboard.
 */
final class CloudflarePagesTransport implements WholeSite
{
    public const API = 'https://api.cloudflare.com/client/v4';
    public const MAX_FILE = 25 * 1024 * 1024;
    private const BUNDLE_BYTES = 40 * 1024 * 1024;
    private const BUNDLE_FILES = 1000;

    private readonly HostApi $api;
    private string $jwt = '';
    /** @var array<string, string> _headers and _redirects: name => contents */
    private array $settings = [];
    /** @var array<string, string> "/path" => hash */
    private array $manifest = [];
    /** @var array<string, string> rel => hash */
    private array $hashOf = [];
    /** @var list<array{key: string, value: string, metadata: array{contentType: string}, base64: true}> */
    private array $bundle = [];
    private int $bundleBytes = 0;
    private bool $planned = false;

    public function __construct(
        HttpClient $http,
        private readonly string $account,
        private readonly string $project,
        private readonly string $branch,
        private readonly string $token,
        ?\Closure $sleep = null,
    ) {
        $this->api = new HostApi($http, 'Cloudflare', sleep: $sleep);
    }

    public static function check(string $account, string $project, string $branch): ?string
    {
        if (!preg_match('/^[0-9a-f]{32}$/', strtolower($account))) {
            return 'The account ID is 32 letters and digits, from the account\'s overview page in the Cloudflare dashboard.';
        }
        if (!preg_match('/^[a-z0-9][a-z0-9-]{0,57}$/', $project)) {
            return 'The project name uses lowercase letters, digits and -, for example example-site.';
        }
        if ($branch !== '' && !preg_match('#^[A-Za-z0-9._/-]+$#', $branch)) {
            return 'That is not a branch name.';
        }
        return null;
    }

    /** Cloudflare's hash of a file: BLAKE3 of its base64 text plus its extension, first 32 hex digits. */
    public static function hash(string $contents, string $rel): string
    {
        return substr(Blake3::hex(base64_encode($contents) . pathinfo($rel, PATHINFO_EXTENSION)), 0, 32);
    }

    public function open(): void
    {
        $base = '/accounts/' . rawurlencode(strtolower($this->account)) . '/pages/projects';
        $project = $this->call('GET', "$base/{$this->project}", null, [200, 404]);
        if ($project['status'] === 404) {
            $this->call('POST', $base, ['name' => $this->project, 'production_branch' => 'main'], [200, 201]);
        }
        $this->refreshJwt();
    }

    public function plan(array $files, string $buildDir): array
    {
        $first = [];
        foreach ($files as $rel => $_) {
            $file = "$buildDir/$rel";
            if ($rel === '_headers' || $rel === '_redirects') {
                $this->settings[$rel] = (string) file_get_contents($file);   // sent with the deployment, not as a page's file
                continue;
            }
            if ((int) filesize($file) > self::MAX_FILE) {
                throw new DeployException("Cloudflare Pages takes files up to 25 MB; $rel is bigger.");
            }
            $hash = self::hash((string) file_get_contents($file), $rel);
            $this->manifest['/' . $rel] = $hash;
            $this->hashOf[$rel] = $hash;
            $first[$hash] ??= $rel;   // the same file twice is uploaded once
        }
        $missing = $this->upload('POST', '/pages/assets/check-missing', ['hashes' => array_keys($first)]);
        $this->planned = true;
        $send = [];
        foreach (is_array($missing) ? $missing : [] as $hash) {
            if (is_string($hash) && isset($first[$hash])) {
                $send[] = $first[$hash];
            }
        }
        return $send;
    }

    public function put(string $rel, string $localFile): void
    {
        if (!isset($this->hashOf[$rel])) {
            throw new DeployException("Refusing the path $rel.");
        }
        $size = (int) filesize($localFile);
        if ($this->bundle !== [] && ($this->bundleBytes + $size > self::BUNDLE_BYTES || count($this->bundle) >= self::BUNDLE_FILES)) {
            $this->flush();
        }
        $this->bundle[] = ['key' => $this->hashOf[$rel], 'value' => base64_encode((string) file_get_contents($localFile)),
            'metadata' => ['contentType' => self::type($rel)], 'base64' => true];
        $this->bundleBytes += $size;
    }

    public function delete(string $rel): void
    {
        // never called: a file left out of the deployment's list is not in it
    }

    public function close(): void
    {
        if (!$this->planned) {
            return;
        }
        $this->flush();
        $this->upload('POST', '/pages/assets/upsert-hashes', ['hashes' => array_values(array_unique($this->manifest))]);
        $fields = ['manifest' => (string) json_encode((object) $this->manifest, JSON_UNESCAPED_SLASHES)];
        if ($this->branch !== '') {
            $fields['branch'] = $this->branch;
        }
        $fields['commit_message'] = 'Published with Lou Desktop';
        [$type, $body] = HostApi::multipart($fields, $this->settings);
        $this->call('POST', '/accounts/' . rawurlencode(strtolower($this->account)) . "/pages/projects/{$this->project}/deployments", $body, [200, 201], $type);
        $this->planned = false;
    }

    public function abort(): void
    {
        $this->bundle = [];
        $this->planned = false;   // uploaded files stay in Cloudflare's store: the next publish needn't send them again
    }

    public function full(): bool
    {
        return false;
    }

    private function flush(): void
    {
        if ($this->bundle !== []) {
            $this->upload('POST', '/pages/assets/upload', $this->bundle);
            $this->bundle = [];
            $this->bundleBytes = 0;
        }
    }

    private function refreshJwt(): void
    {
        $res = $this->call('GET', '/accounts/' . rawurlencode(strtolower($this->account)) . "/pages/projects/{$this->project}/upload-token", null, [200]);
        $this->jwt = (string) ($res['json']['result']['jwt'] ?? '');
        if ($this->jwt === '') {
            throw new DeployException('Cloudflare did not give an upload key for the project.');
        }
    }

    /**
     * Calls to the file store, signed with the project's short-lived upload key (fetched again once if it ran out).
     * @param array<mixed> $body
     */
    private function upload(string $method, string $path, array $body): mixed
    {
        for ($try = 1; ; $try++) {
            $res = $this->api->call($method, self::API . $path,
                ['Authorization' => 'Bearer ' . $this->jwt, 'Content-Type' => 'application/json'], (string) json_encode($body, JSON_UNESCAPED_SLASHES));
            if ($res['status'] === 401 && $try === 1) {
                $this->refreshJwt();
                continue;
            }
            return $this->result($res, [200, 201])['json']['result'] ?? null;
        }
    }

    /**
     * Calls with the API token.
     * @param array<string, mixed>|string|null $body an array is sent as JSON
     * @param list<int> $ok
     * @return array{status: int, json: array<string, mixed>}
     */
    private function call(string $method, string $path, array|string|null $body, array $ok, string $type = 'application/json'): array
    {
        $res = $this->api->call($method, self::API . $path, ['Authorization' => 'Bearer ' . $this->token, 'Content-Type' => $type],
            is_array($body) ? (string) json_encode($body, JSON_UNESCAPED_SLASHES) : $body);
        return $this->result($res, $ok);
    }

    /**
     * @param array{status: int, json: mixed, body: string} $res
     * @param list<int> $ok
     * @return array{status: int, json: array<string, mixed>}
     */
    private function result(array $res, array $ok): array
    {
        $json = is_array($res['json']) ? $res['json'] : [];
        if (!in_array($res['status'], $ok, true) || ($json['success'] ?? true) === false && $res['status'] < 300) {
            $msg = is_string($json['errors'][0]['message'] ?? null) ? $json['errors'][0]['message'] : "HTTP {$res['status']}";
            throw new DeployException(match ($res['status']) {
                400 => "Cloudflare refused: $msg.",
                401, 403 => "Cloudflare did not accept the token ($msg). It needs Cloudflare Pages: Edit on this account.",
                404 => "Cloudflare found no such account or project ($msg). Check the account ID.",
                default => "Cloudflare refused: $msg.",
            });
        }
        return ['status' => $res['status'], 'json' => $json];
    }

    private static function type(string $rel): string
    {
        return match (strtolower(pathinfo($rel, PATHINFO_EXTENSION))) {
            'html', 'htm' => 'text/html', 'css' => 'text/css', 'js', 'mjs' => 'application/javascript',
            'json' => 'application/json', 'xml' => 'application/xml', 'txt' => 'text/plain', 'svg' => 'image/svg+xml',
            'png' => 'image/png', 'jpg', 'jpeg' => 'image/jpeg', 'gif' => 'image/gif', 'webp' => 'image/webp',
            'avif' => 'image/avif', 'ico' => 'image/x-icon', 'woff' => 'font/woff', 'woff2' => 'font/woff2',
            'ttf' => 'font/ttf', 'otf' => 'font/otf', 'pdf' => 'application/pdf', 'mp4' => 'video/mp4',
            'webm' => 'video/webm', 'mp3' => 'audio/mpeg', 'zip' => 'application/zip', 'webmanifest' => 'application/manifest+json',
            default => 'application/octet-stream',
        };
    }
}
