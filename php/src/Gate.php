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
 * - "Open the site in your browser" uses a second per-launch key (VIEW_PARAM, VIEW_COOKIE) the same way. It lets a
 *   browser see the site (the local build, previews), never the admin: viewOnly() tells the router.
 */
final class Gate
{
    public const COOKIE = 'lou_desktop';
    public const PARAM = 'lou-desktop-key';
    public const VIEW_COOKIE = 'lou_desktop_view';
    public const VIEW_PARAM = 'lou-desktop-view';

    public function __construct(private readonly string $key, private readonly int $port, private readonly string $viewKey = '')
    {
        if (strlen($key) < 32 || ($viewKey !== '' && (strlen($viewKey) < 32 || $viewKey === $key))) {
            throw new DesktopException('The local server needs keys of at least 32 characters.');
        }
    }

    /**
     * True when the request may see the site but not the admin (a browser opened with the view key).
     * @param array<string, mixed> $cookies
     */
    public function viewOnly(array $cookies): bool
    {
        return !$this->valid($this->key, $cookies[self::COOKIE] ?? null) && $this->valid($this->viewKey, $cookies[self::VIEW_COOKIE] ?? null);
    }

    private function valid(string $key, mixed $given): bool
    {
        return $key !== '' && is_string($given) && hash_equals($key, $given);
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
        foreach ([self::PARAM => [$this->key, self::COOKIE], self::VIEW_PARAM => [$this->viewKey, self::VIEW_COOKIE]] as $param => [$key, $cookie]) {
            $given = $query[$param] ?? null;
            if ($given === null) {
                continue;
            }
            if (!$this->valid($key, $given)) {
                return ['status' => 403, 'body' => 'Forbidden'];
            }
            unset($query[$param]);
            $rest = http_build_query($query, '', '&', PHP_QUERY_RFC3986);
            return ['status' => 303, 'headers' => [
                'Set-Cookie' => $cookie . '=' . $key . '; Path=/; HttpOnly; SameSite=Strict',
                'Location' => $path . ($rest !== '' ? "?$rest" : ''),
                'Cache-Control' => 'no-store',
            ]];
        }
        if (!$this->valid($this->key, $cookies[self::COOKIE] ?? null) && !$this->valid($this->viewKey, $cookies[self::VIEW_COOKIE] ?? null)) {
            return ['status' => 403, 'body' => 'Forbidden'];
        }
        return null;
    }
}
