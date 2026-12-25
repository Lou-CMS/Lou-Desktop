<?php

declare(strict_types=1);

namespace LouDesktop\Deploy;

use phpseclib3\Crypt\PublicKeyLoader;
use phpseclib3\Net\SFTP;

/**
 * SFTP (files over SSH), with the bundled phpseclib. Signs in with a password or a private key (the password is
 * then the key's passphrase, if it has one).
 *
 * The server's identity: the first connection asks the person about its host key fingerprint (SHA256:…, like ssh
 * shows) before the password goes out (UnknownServer), and later ones refuse to send if it changed.
 */
final class SftpTransport implements Transport, SetsAside, ChecksServer
{
    private ?SFTP $s = null;
    /** @var array<string, true> */
    private array $made = [];
    private RemotePath $path;

    /** @param string $hostKey the fingerprint the person accepted, '' before the first connection */
    public function __construct(
        private readonly string $host,
        private readonly int $port,
        private readonly string $user,
        private readonly string $password,
        private readonly string $privateKey,
        string $folder,
        private readonly string $hostKey,
        private readonly int $timeout = 30,
    ) {
        $this->path = new RemotePath($folder);
    }

    public function open(): void
    {
        $s = new SFTP($this->host, $this->port, $this->timeout);
        try {
            $key = $s->getServerPublicHostKey();
        } catch (\Throwable $e) {
            throw new DeployException("Cannot reach {$this->host} on port {$this->port}.");
        }
        if (!is_string($key) || $key === '') {
            throw new DeployException("Cannot reach {$this->host} on port {$this->port}.");
        }
        $seen = self::fingerprint($key);
        if ($this->hostKey === '') {
            $s->disconnect();
            throw new UnknownServer('host_key', $seen, $this->host, "This is the first connection to {$this->host}. Nothing was sent.");
        }
        if (!hash_equals($this->hostKey, $seen)) {
            throw new DeployException("The server's identity has changed since the last publish ($seen, was {$this->hostKey}). "
                . 'If your host moved the site to a new server, remove this target and add it again. Otherwise someone may be in between: nothing was sent.');
        }
        try {
            $ok = $this->privateKey !== ''
                ? $s->login($this->user, PublicKeyLoader::load($this->privateKey, $this->password !== '' ? $this->password : false))
                : $s->login($this->user, $this->password);
        } catch (\Throwable $e) {
            throw new DeployException('The private key could not be read (or its passphrase is wrong).');
        }
        if (!$ok) {
            throw new DeployException('The server refused the user name, password or key.');
        }
        $this->s = $s;
        $root = $this->path->root();
        if ($root !== '' && $root !== '.' && !$s->is_dir($root) && !$s->mkdir($root, -1, true)) {
            throw new DeployException("The folder $root does not exist on the server and cannot be made.");
        }
    }

    public function checkServer(): void
    {
        $this->open();
        $this->close();
    }

    public function put(string $rel, string $localFile): void
    {
        $s = $this->conn();
        $remote = $this->path->file($rel);
        $dir = dirname($remote);
        if ($dir !== '.' && $dir !== '/' && !isset($this->made[$dir])) {
            if (!$s->is_dir($dir)) {
                $s->mkdir($dir, -1, true);
            }
            $this->made[$dir] = true;
        }
        if (!$s->put($remote, $localFile, SFTP::SOURCE_LOCAL_FILE)) {
            throw new DeployException("Sending $rel failed." . ($s->getLastSFTPError() !== '' ? ' ' . $s->getLastSFTPError() : ''));
        }
    }

    public function delete(string $rel): void
    {
        $s = $this->conn();
        $s->delete($this->path->file($rel), false);
        foreach ($this->path->parents($rel) as $dir) {
            if (!$s->rmdir($dir)) {
                break;
            }
            unset($this->made[$dir]);
        }
    }

    public function setAside(string $rel, string $suffix): bool
    {
        $s = $this->conn();
        $file = $this->path->file($rel);
        return $s->file_exists($file) && !$s->file_exists($file . $suffix) && $s->rename($file, $file . $suffix);
    }

    public function close(): void
    {
        $this->s?->disconnect();
        $this->s = null;
    }

    public function abort(): void
    {
        try {
            $this->close();
        } catch (\Throwable) {
        }
    }

    public function full(): bool
    {
        return false;
    }

    /** "SHA256:<base64 without padding>" of the host key, as OpenSSH shows it. */
    public static function fingerprint(string $hostKey): string
    {
        $parts = explode(' ', trim($hostKey));
        $blob = base64_decode($parts[1] ?? $parts[0], true);
        return 'SHA256:' . rtrim(base64_encode(hash('sha256', $blob === false ? $hostKey : $blob, true)), '=');
    }

    private function conn(): SFTP
    {
        return $this->s ?? throw new DeployException('Not connected.');
    }
}
