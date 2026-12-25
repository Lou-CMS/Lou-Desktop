<?php

declare(strict_types=1);

namespace LouDesktop\Deploy;

use Lou\Http\HttpClient;

/**
 * JSON calls to a hosting service's API (Netlify, Cloudflare, GitLab), with the same habits everywhere: a network
 * failure becomes a DeployException for people, and a busy answer (429, 502–504) is tried again a few times after a
 * pause.
 */
final class HostApi
{
    /** @param \Closure(float): void|null $sleep for tests */
    public function __construct(
        private readonly HttpClient $http,
        private readonly string $host,
        private readonly int $tries = 4,
        private ?\Closure $sleep = null,
    ) {
        $this->sleep ??= static function (float $s): void {
            usleep((int) ($s * 1_000_000));
        };
    }

    /**
     * @param array<string, string> $headers
     * @return array{status: int, json: mixed, body: string}
     */
    public function call(string $method, string $url, array $headers = [], ?string $body = null): array
    {
        for ($try = 1; ; $try++) {
            try {
                $res = $this->http->request($method, $url, $headers, $body);
            } catch (\Throwable) {
                if ($try < $this->tries) {
                    ($this->sleep)(2 ** $try);
                    continue;
                }
                throw new DeployException("Cannot reach {$this->host}. Check the internet connection.");
            }
            if (in_array($res['status'], [429, 502, 503, 504], true) && $try < $this->tries) {
                ($this->sleep)(2 ** $try * 2);
                continue;
            }
            return ['status' => $res['status'], 'json' => json_decode($res['body'], true), 'body' => $res['body']];
        }
    }

    /** Wait between status checks. */
    public function pause(float $seconds): void
    {
        ($this->sleep)($seconds);
    }

    /**
     * A multipart/form-data body of plain fields and files (name => contents). Returns [content type, body].
     * @param array<string, string> $fields
     * @param array<string, string> $files
     * @return array{0: string, 1: string}
     */
    public static function multipart(array $fields, array $files = []): array
    {
        $boundary = '----LouDesktop' . bin2hex(random_bytes(12));
        $body = '';
        foreach ($fields as $name => $value) {
            $body .= "--$boundary\r\nContent-Disposition: form-data; name=\"$name\"\r\n\r\n$value\r\n";
        }
        foreach ($files as $name => $contents) {
            $body .= "--$boundary\r\nContent-Disposition: form-data; name=\"$name\"; filename=\"$name\"\r\nContent-Type: application/octet-stream\r\n\r\n$contents\r\n";
        }
        return ["multipart/form-data; boundary=$boundary", "$body--$boundary--\r\n"];
    }

    /** a/b c.html → a/b%20c.html (each folder name encoded, the slashes kept) */
    public static function path(string $rel): string
    {
        return implode('/', array_map('rawurlencode', explode('/', $rel)));
    }
}
