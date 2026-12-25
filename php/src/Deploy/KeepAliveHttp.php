<?php

declare(strict_types=1);

namespace LouDesktop\Deploy;

use Lou\LouException;

/**
 * HTTP for publishing: connections stay open between requests (a new one costs several round trips each time, more
 * than a small file does), and all() has several requests under way at once. Only https addresses, no redirects.
 */
final class KeepAliveHttp implements ParallelHttp
{
    private readonly \CurlMultiHandle $multi;

    public function __construct(private readonly int $timeout = 60, private readonly int $parallel = 6, private readonly bool $httpsOnly = true)
    {
        $this->multi = curl_multi_init();   // keeps the connections
        curl_multi_setopt($this->multi, CURLMOPT_MAX_HOST_CONNECTIONS, $parallel);
        curl_multi_setopt($this->multi, CURLMOPT_MAXCONNECTS, $parallel);
    }

    public function request(string $method, string $url, array $headers = [], ?string $body = null): array
    {
        return $this->all([[$method, $url, $headers, $body]])[0];
    }

    public function all(array $requests): array
    {
        $out = [];
        $waiting = array_keys($requests);
        /** @var array<int, array{0: int, 1: \CurlHandle}> $running */
        $running = [];
        $after = [];
        try {
            while ($waiting !== [] || $running !== []) {
                while ($waiting !== [] && count($running) < $this->parallel) {
                    $i = array_shift($waiting);
                    $ch = $this->handle($requests[$i], $i, $after);
                    curl_multi_add_handle($this->multi, $ch);
                    $running[spl_object_id($ch)] = [$i, $ch];
                }
                curl_multi_exec($this->multi, $active);
                while (($done = curl_multi_info_read($this->multi)) !== false) {
                    $ch = $done['handle'];
                    [$i] = $running[spl_object_id($ch)];
                    unset($running[spl_object_id($ch)]);
                    $body = (string) curl_multi_getcontent($ch);
                    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
                    curl_multi_remove_handle($this->multi, $ch);
                    if ($done['result'] !== CURLE_OK) {
                        throw new LouException("HTTP {$requests[$i][0]} {$requests[$i][1]} failed: " . curl_strerror($done['result']));
                    }
                    $out[$i] = ['status' => $status, 'body' => $body] + (isset($after[$i]) ? ['retryAfter' => $after[$i]] : []);
                }
                if ($running !== [] && curl_multi_select($this->multi, 1.0) === -1) {
                    usleep(5000);
                }
            }
        } finally {
            foreach ($running as [, $ch]) {
                curl_multi_remove_handle($this->multi, $ch);
            }
        }
        ksort($out);
        return array_values($out);
    }

    /**
     * @param array{0: string, 1: string, 2: array<string, string>, 3: ?string} $request
     * @param array<int, int> $after Retry-After per request, filled in as the answers come
     */
    private function handle(array $request, int $i, array &$after): \CurlHandle
    {
        [$method, $url, $headers, $body] = $request;
        if (!str_starts_with($url, 'https://') && ($this->httpsOnly || !str_starts_with($url, 'http://'))) {
            throw new LouException("Refusing non-HTTPS URL: $url");
        }
        $ch = curl_init($url);
        $lines = ['Expect:'];   // no waiting for "100 Continue" before a big body
        foreach ($headers as $k => $v) {
            $lines[] = "$k: $v";
        }
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_NOBODY         => $method === 'HEAD',
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => $lines,
            CURLOPT_TIMEOUT        => $this->timeout,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_PROTOCOLS      => $this->httpsOnly ? CURLPROTO_HTTPS : CURLPROTO_HTTPS | CURLPROTO_HTTP,
            CURLOPT_USERAGENT      => 'Lou-Desktop',
            CURLOPT_HEADERFUNCTION => static function (\CurlHandle $ch, string $line) use ($i, &$after): int {
                if (preg_match('/^retry-after:\s*(\d+)\s*$/i', $line, $m)) {
                    $after[$i] = (int) $m[1];
                }
                return strlen($line);
            },
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        return $ch;
    }
}
