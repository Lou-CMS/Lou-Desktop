<?php

declare(strict_types=1);

namespace LouDesktop\Deploy;

/**
 * FTP, or FTPS (FTP over TLS, "explicit": the usual one on shared hosting). PHP's ftp extension is in the bundled
 * PHP. Note: PHP's FTPS encrypts the connection but does not check the server's certificate; SFTP checks the
 * server's identity (SftpTransport).
 */
final class FtpTransport implements Transport, SetsAside
{
    /** @var \FTP\Connection|null */
    private ?\FTP\Connection $c = null;
    /** @var array<string, true> */
    private array $made = [];
    private RemotePath $path;

    public function __construct(
        private readonly string $host,
        private readonly int $port,
        private readonly string $user,
        private readonly string $password,
        string $folder,
        private readonly bool $secure,
        private readonly bool $passive = true,
        private readonly int $timeout = 30,
    ) {
        $this->path = new RemotePath($folder);
    }

    public function open(): void
    {
        if ($this->secure && !function_exists('ftp_ssl_connect')) {
            throw new DeployException('This PHP has no FTPS. Untick "Encrypted (FTPS)" or use SFTP.');
        }
        $c = $this->secure ? @ftp_ssl_connect($this->host, $this->port, $this->timeout) : @ftp_connect($this->host, $this->port, $this->timeout);
        if ($c === false) {
            throw new DeployException("Cannot reach {$this->host} on port {$this->port}.");
        }
        if (!@ftp_login($c, $this->user, $this->password)) {
            @ftp_close($c);
            throw new DeployException($this->secure
                ? 'The server refused the user name or password (or does not offer encrypted FTP: try without "Encrypted (FTPS)" only if your host says so).'
                : 'The server refused the user name or password.');
        }
        // servers behind NAT often announce a private address for passive mode: use the one we connected to
        @ftp_set_option($c, FTP_USEPASVADDRESS, false);
        @ftp_pasv($c, $this->passive);
        $this->c = $c;
        $root = $this->path->root();
        if ($root !== '' && $root !== '.' && !@ftp_chdir($c, $root)) {
            $this->mkdirs($root);
            if (!@ftp_chdir($c, $root)) {
                throw new DeployException("The folder $root does not exist on the server and cannot be made.");
            }
            $this->path = new RemotePath('');   // from here on, paths are relative to the folder we are in
            $this->made = [];
        }
    }

    public function put(string $rel, string $localFile): void
    {
        $remote = $this->path->file($rel);
        $this->mkdirs(dirname($remote));
        if (!@ftp_put($this->conn(), $remote, $localFile, FTP_BINARY)) {
            $why = error_get_last()['message'] ?? '';
            throw new DeployException("Sending $rel failed." . ($why !== '' ? ' ' . preg_replace('/^ftp_put\(\): /', '', $why) : ''));
        }
    }

    public function delete(string $rel): void
    {
        $c = $this->conn();
        @ftp_delete($c, $this->path->file($rel));
        foreach ($this->path->parents($rel) as $dir) {
            if (!@ftp_rmdir($c, $dir)) {   // not empty (or not ours to remove): stop climbing
                break;
            }
            unset($this->made[$dir]);
        }
    }

    public function setAside(string $rel, string $suffix): bool
    {
        $c = $this->conn();
        $file = $this->path->file($rel);
        // the size of a file, -1 for none: works where listings hide names that start with a dot
        @ftp_raw($c, 'TYPE I');
        return @ftp_size($c, $file) >= 0 && @ftp_size($c, $file . $suffix) < 0 && @ftp_rename($c, $file, $file . $suffix);
    }

    public function close(): void
    {
        if ($this->c !== null) {
            @ftp_close($this->c);
            $this->c = null;
        }
    }

    public function abort(): void
    {
        $this->close();
    }

    public function full(): bool
    {
        return false;
    }

    private function conn(): \FTP\Connection
    {
        return $this->c ?? throw new DeployException('Not connected.');
    }

    private function mkdirs(string $dir): void
    {
        if ($dir === '' || $dir === '.' || $dir === '/' || isset($this->made[$dir])) {
            return;
        }
        $c = $this->conn();
        $build = str_starts_with($dir, '/') ? '' : '.';
        foreach (array_filter(explode('/', $dir), static fn (string $p): bool => $p !== '' && $p !== '.') as $part) {
            $build .= "/$part";
            if (!isset($this->made[$build])) {
                @ftp_mkdir($c, $build);   // fails when it exists: fine
                $this->made[$build] = true;
            }
        }
    }
}
