<?php

declare(strict_types=1);

namespace LouDesktop;

/**
 * A site's secrets (deploy passwords, API tokens): never inside the site or its .lou file.
 *
 * In the app they live in the OS keychain. PHP can't reach the keychain itself, so the app runs a small broker on
 * 127.0.0.1 (src-tauri/src/secrets.rs) and gives each site window's PHP server its own token in LOU_DESKTOP_SECRETS
 * ("<port> <token>"). The token is tied to the site, so one site can't read another's secrets.
 *
 * Where the OS has no keychain (a Linux desktop without Secret Service), or PHP runs without the app, secrets go to
 * an encrypted file in the app's data folder instead: secrets/<site id>.json, sealed with sodium secretbox and a key
 * in secrets/key. That keeps them out of the site and out of plain sight, but anyone who can read the app's data
 * folder can read them, which is why the keychain comes first.
 *
 * A copy of a .lou file keeps its site id, so the copy uses the same secrets.
 */
final class Secrets
{
    public const NAME = '/^[a-z0-9._-]{1,64}$/';
    private const MAX_VALUE = 16 * 1024;

    /** @var (callable(array<string, mixed>): array<string, mixed>)|null */
    private $broker;

    /**
     * @param (callable(array<string, mixed>): array<string, mixed>)|null $broker sends one request to the app's broker
     * @param string|null $dataDir the app's data folder, for the fallback file
     */
    public function __construct(private readonly string $siteId, ?callable $broker, private readonly ?string $dataDir)
    {
        if (!preg_match('/^[a-f0-9]{32}$/', $siteId)) {
            throw new DesktopException('Not a site id.');
        }
        $this->broker = $broker;
    }

    /** The secrets of the site in $workDir, reached the way the app set up this PHP process. */
    public static function forSite(string $workDir): self
    {
        $data = (string) getenv('LOU_DESKTOP_DATA');
        return new self(SiteState::load($workDir)->id, self::brokerFromEnv(), $data !== '' ? $data : null);
    }

    /** @return (callable(array<string, mixed>): array<string, mixed>)|null */
    public static function brokerFromEnv(): ?callable
    {
        if (!preg_match('/^(\d{1,5}) ([a-f0-9]{64})$/', (string) getenv('LOU_DESKTOP_SECRETS'), $m)) {
            return null;
        }
        [$port, $token] = [(int) $m[1], $m[2]];
        return static function (array $req) use ($port, $token): array {
            $s = @stream_socket_client("tcp://127.0.0.1:$port", $errno, $errstr, 5);
            if ($s === false) {
                return ['ok' => false, 'unavailable' => true, 'error' => "The app's secrets service did not answer ($errstr)."];
            }
            stream_set_timeout($s, 10);
            fwrite($s, json_encode(['token' => $token] + $req) . "\n");
            $line = fgets($s, 64 * 1024);
            fclose($s);
            $answer = is_string($line) ? json_decode($line, true) : null;
            return is_array($answer) ? $answer : ['ok' => false, 'unavailable' => true, 'error' => "The app's secrets service gave no answer."];
        };
    }

    public function get(string $name): ?string
    {
        self::checkName($name);
        $a = $this->ask(['op' => 'get', 'name' => $name]);
        if ($a !== null && is_string($a['value'] ?? null)) {
            return $a['value'];
        }
        return $this->readFile()[$name] ?? null;   // also after the keychain came back, for what was kept here meanwhile
    }

    public function set(string $name, string $value): void
    {
        self::checkName($name);
        if (strlen($value) > self::MAX_VALUE) {
            throw new DesktopException('A secret can be at most 16 KB.');
        }
        if ($this->ask(['op' => 'set', 'name' => $name, 'value' => $value]) !== null) {
            $this->dropFromFile($name);
            return;
        }
        $all = $this->readFile();
        $all[$name] = $value;
        $this->writeFile($all);
    }

    public function delete(string $name): void
    {
        self::checkName($name);
        $this->ask(['op' => 'delete', 'name' => $name]);
        $this->dropFromFile($name);
    }

    /** Where new secrets go: "keychain", or "file" (the encrypted fallback). */
    public function where(): string
    {
        return $this->ask(['op' => 'get', 'name' => 'lou-desktop.probe']) !== null ? 'keychain' : 'file';
    }

    /**
     * The broker's answer, or null when the keychain is unavailable (use the file).
     * @param array<string, mixed> $req
     * @return array<string, mixed>|null
     */
    private function ask(array $req): ?array
    {
        if ($this->broker === null) {
            return null;
        }
        $a = ($this->broker)($req);
        if (($a['ok'] ?? false) === true) {
            return $a;
        }
        if (($a['unavailable'] ?? false) === true) {
            return null;
        }
        throw new DesktopException('The keychain refused: ' . (string) ($a['error'] ?? 'no reason given'));
    }

    private static function checkName(string $name): void
    {
        if (!preg_match(self::NAME, $name)) {
            throw new DesktopException('A secret name is 1-64 characters: a-z, 0-9, dot, dash, underscore.');
        }
    }

    // ---------------------------------------------------------------- the encrypted fallback file

    private function dir(): string
    {
        if ($this->dataDir === null) {
            throw new DesktopException('There is no keychain and no app data folder to keep secrets in.');
        }
        return rtrim($this->dataDir, '/\\') . '/secrets';
    }

    private function key(): string
    {
        $dir = $this->dir();
        if (!is_dir($dir)) {
            mkdir($dir, 0700, true);
        }
        $file = "$dir/key";
        $key = is_file($file) ? (string) file_get_contents($file) : '';
        if (strlen($key) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
            $key = sodium_crypto_secretbox_keygen();
            $tmp = "$file.tmp-" . bin2hex(random_bytes(4));
            file_put_contents($tmp, $key);
            @chmod($tmp, 0600);
            if (!@rename($tmp, $file) && !is_file($file)) {
                throw new DesktopException('Cannot write the secrets key.');
            }
            $key = (string) file_get_contents($file);
        }
        return $key;
    }

    /** @return array<string, string> */
    private function readFile(): array
    {
        if ($this->dataDir === null || !is_file($this->dir() . "/$this->siteId.json")) {
            return [];
        }
        $data = json_decode((string) file_get_contents($this->dir() . "/$this->siteId.json"), true);
        $key = $this->key();
        $out = [];
        foreach (is_array($data) ? $data : [] as $name => $sealed) {
            $raw = is_string($sealed) ? base64_decode($sealed, true) : false;
            if (!is_string($name) || $raw === false || strlen($raw) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
                continue;
            }
            $plain = sodium_crypto_secretbox_open(substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
                substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), $key);
            if ($plain !== false) {
                $out[$name] = $plain;
            }
        }
        return $out;
    }

    /** @param array<string, string> $all */
    private function writeFile(array $all): void
    {
        $key = $this->key();
        $sealed = [];
        foreach ($all as $name => $value) {
            $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
            $sealed[$name] = base64_encode($nonce . sodium_crypto_secretbox($value, $nonce, $key));
        }
        $file = $this->dir() . "/$this->siteId.json";
        if ($sealed === []) {
            @unlink($file);
            return;
        }
        $tmp = "$file.tmp-" . bin2hex(random_bytes(4));
        file_put_contents($tmp, json_encode($sealed, JSON_PRETTY_PRINT) . "\n");
        @chmod($tmp, 0600);
        Files::replace($tmp, $file);
    }

    private function dropFromFile(string $name): void
    {
        $all = $this->readFile();
        if (array_key_exists($name, $all)) {
            unset($all[$name]);
            $this->writeFile($all);
        }
    }
}
