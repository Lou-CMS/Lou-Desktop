<?php

declare(strict_types=1);

namespace LouDesktop;

/**
 * Who may talk to a site window's local server: only the app's own window.
 *
 * - The Host header must be exactly 127.0.0.1:<port>. A web page the person visits can point its own domain at
 *   127.0.0.1 (DNS rebinding), but its requests then carry that domain as Host and stop here.
 * - Every request needs the per-launch key. The app opens the window at /?lou-desktop-key=<key>; that first request
 *   turns it into an HttpOnly, SameSite=Strict cookie and redirects to the same address without the key, so the
 *   key never stays in the address bar or in the history. Other programs on the computer don't know the key.
 */
final class Gate
{
    public const COOKIE = 'lou_desktop';
    public const PARAM = 'lou-desktop-key';

    public function __construct(private readonly string $key, private readonly int $port)
    {
        if (strlen($key) < 32) {
            throw new DesktopException('The local server needs a key of at least 32 characters.');
        }
    }

    /**
     * @param array<string, string> $cookies
     * @param array<string, mixed> $query
     * @return array{status: int, headers?: array<string, string>, body?: string}|null null when the request may go on
     */
    public function check(string $host, string $path, array $query, array $cookies): ?array
    {
        if (strtolower($host) !== "127.0.0.1:$this->port") {
            return ['status' => 403, 'body' => 'Forbidden'];
        }
        $given = $query[self::PARAM] ?? null;
        if (is_string($given)) {
            if (!hash_equals($this->key, $given)) {
                return ['status' => 403, 'body' => 'Forbidden'];
            }
            unset($query[self::PARAM]);
            $rest = http_build_query($query, '', '&', PHP_QUERY_RFC3986);
            return ['status' => 303, 'headers' => [
                'Set-Cookie' => self::COOKIE . '=' . $this->key . '; Path=/; HttpOnly; SameSite=Strict',
                'Location' => $path . ($rest !== '' ? "?$rest" : ''),
                'Cache-Control' => 'no-store',
            ]];
        }
        $cookie = $cookies[self::COOKIE] ?? '';
        if (!is_string($cookie) || !hash_equals($this->key, $cookie)) {
            return ['status' => 403, 'body' => 'Forbidden'];
        }
        return null;
    }
}
