<?php

declare(strict_types=1);

namespace LouDesktop\Deploy;

/**
 * FTP, or FTPS (FTP over TLS, "explicit": the usual one on shared hosting), with curl: PHP's own ftp extension
 * can't check the server's certificate.
 *
 * FTPS: the certificate must be valid for the server's name. Shared hosts often answer with a certificate for another
 * name; then the person is asked (UnknownServer), and only a server with that same key is accepted without asking again.
 */
final class FtpTransport implements Transport, SetsAside, ChecksServer
{
    private ?\CurlHandle $c = null;
    private RemotePath $path;
    /** The certificate isn't valid for this name, and the person accepted its key. */
    private bool $pinned = false;

    /** @param string $certKey the accepted key of a server whose certificate isn't valid ("sha256//…", as curl writes it) */
    public function __construct(
        private readonly string $host,
        private readonly int $port,
        private readonly string $user,
        private readonly string $password,
        private readonly string $folder,
        private readonly bool $secure,
        private readonly string $certKey = '',
        private readonly int $timeout = 30,
    ) {
        $this->path = new RemotePath($folder);
    }

    public function open(): void
    {
        $this->pinned = false;
        $this->c = curl_init();
        $error = $this->request('/', [CURLOPT_NOBODY => true]);
        if ($error === CURLE_SSL_PEER_CERTIFICATE || $error === CURLE_SSL_CACERT) {
            $this->unproven();   // throws, unless it is the server the person accepted
            $this->pinned = true;
            $error = $this->request('/', [CURLOPT_NOBODY => true]);
        }
        if ($error !== CURLE_OK) {
            $why = $this->why();
            $this->close();
            throw new DeployException(match ($error) {
                CURLE_FTP_USER_PASSWORD_INCORRECT, 67 /* CURLE_LOGIN_DENIED */ => 'The server refused the user name or password.',
                CURLE_FTP_SSL_FAILED => 'The server does not offer encrypted FTP. Use SFTP if your host has it; untick "Encrypted (FTPS)" only if your host says so.',
                90 /* CURLE_SSL_PINNEDPUBKEYNOTMATCH */ => 'The server showed two different certificates. Someone may be in between: nothing was sent.',
                CURLE_COULDNT_CONNECT, CURLE_COULDNT_RESOLVE_HOST, CURLE_OPERATION_TIMEOUTED => "Cannot reach {$this->host} on port {$this->port}.",
                default => "Cannot connect to {$this->host}: $why",
            });
        }
        // full paths from here on: a kept connection stays in the folder of its last file
        $root = $this->path->root();
        if ($root === '.' || ($root !== '' && !str_starts_with($root, '/'))) {
            $home = rtrim((string) curl_getinfo($this->c, CURLINFO_FTP_ENTRY_PATH), '/');
            $root = $root === '.' ? $home : "$home/$root";
        }
        $this->path = new RemotePath($root === '' ? '/' : $root);
        if ($root !== '' && $this->request("$root/", [CURLOPT_NOBODY => true, CURLOPT_FTP_CREATE_MISSING_DIRS => CURLFTP_CREATE_DIR_RETRY]) !== CURLE_OK) {
            $this->close();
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
        $in = fopen($localFile, 'rb');
        if ($in === false) {
            throw new DeployException("Cannot read $rel.");
        }
        $error = $this->request($this->path->file($rel), [
            CURLOPT_UPLOAD => true, CURLOPT_INFILE => $in, CURLOPT_INFILESIZE => (int) filesize($localFile),
            CURLOPT_FTP_CREATE_MISSING_DIRS => CURLFTP_CREATE_DIR_RETRY,
        ]);
        fclose($in);
        if ($error !== CURLE_OK) {
            throw new DeployException("Sending $rel failed. " . $this->why());
        }
    }

    public function delete(string $rel): void
    {
        // the file may be gone already ("*"); the folders go until one isn't empty (or not ours to remove)
        $this->commands(['*DELE ' . $this->path->file($rel), ...array_map(static fn (string $d): string => "RMD $d", $this->path->parents($rel))]);
    }

    public function setAside(string $rel, string $suffix): bool
    {
        $file = $this->path->file($rel);
        // asks for the size of a file: works where listings hide names that start with a dot
        return $this->commands(['TYPE I', "SIZE $file"]) && !$this->commands(['TYPE I', "SIZE $file$suffix"])
            && $this->commands(["RNFR $file", "RNTO $file$suffix"]);
    }

    public function close(): void
    {
        $this->c = null;
        $this->path = new RemotePath($this->folder);
    }

    public function abort(): void
    {
        $this->close();
    }

    public function full(): bool
    {
        return false;
    }

    /** FTP commands one after the other, up to the first that fails. @param list<string> $commands */
    private function commands(array $commands): bool
    {
        foreach ($commands as $command) {
            if (preg_match('/[\x00-\x1f\x7f]/', $command)) {
                throw new DeployException('Refusing a file name with control characters.');
            }
        }
        // after going to the top folder: some servers don't remove a folder the connection is in
        return $this->request('/', [CURLOPT_NOBODY => true, CURLOPT_POSTQUOTE => $commands]) === CURLE_OK;
    }

    /** One request on the kept connection. @param string $path from the server's top @param array<int, mixed> $options @return int curl's error number */
    private function request(string $path, array $options): int
    {
        $c = $this->c ?? throw new DeployException('Not connected.');
        curl_reset($c);   // the options only; the connection stays
        $host = str_contains($this->host, ':') ? '[' . trim($this->host, '[]') . ']' : $this->host;
        // "/%2F…": a path from the server's top, not from the folder the login starts in ("/" alone is that folder)
        $url = "ftp://$host:{$this->port}/" . ($path === '/' ? '' : '%2F' . implode('/', array_map('rawurlencode', explode('/', ltrim($path, '/')))));
        curl_setopt_array($c, $options + [
            CURLOPT_URL => $url,
            CURLOPT_PROTOCOLS => CURLPROTO_FTP,
            CURLOPT_USERNAME => $this->user,
            CURLOPT_PASSWORD => $this->password,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => $this->timeout,
            CURLOPT_LOW_SPEED_LIMIT => 1,
            CURLOPT_LOW_SPEED_TIME => 2 * $this->timeout,
            // servers behind NAT often announce a private address for passive mode: use the one we connected to
            CURLOPT_FTP_SKIP_PASV_IP => true,
            CURLOPT_USE_SSL => $this->secure ? CURLUSESSL_ALL : CURLUSESSL_NONE,
            CURLOPT_SSL_VERIFYPEER => !$this->pinned,
            CURLOPT_SSL_VERIFYHOST => $this->pinned ? 0 : 2,
        ] + ($this->pinned ? [CURLOPT_PINNEDPUBLICKEY => $this->certKey] : []));
        curl_exec($c);
        return curl_errno($c);
    }

    private function why(): string
    {
        return $this->c === null ? '' : curl_error($this->c);
    }

    /** The certificate isn't valid for this server's name: fine when it has the key the person accepted, else ask. */
    private function unproven(): void
    {
        [$key, $names, $problem] = $this->certificate();
        if ($this->certKey !== '' && hash_equals($this->certKey, $key)) {
            return;
        }
        $this->close();
        // hosts renew certificates every few months, often with a new key: a changed one is asked about, not refused
        throw new UnknownServer('cert_key', $key, $this->host, "The certificate of {$this->host} does not prove that it is the right server. Nothing was sent.",
            trim(($this->certKey !== '' ? 'It is another certificate than the one you accepted before. Hosts renew them every few months. ' : '')
                . ($problem !== '' ? $problem : ($names === [] ? '' : 'Its certificate is for: ' . implode(', ', array_slice($names, 0, 5))))));
    }

    /**
     * The certificate the server shows, read on a connection of its own that sends no user name or password.
     * @return array{0: string, 1: list<string>, 2: string} its public key's hash, the names it is for, "expired" in words or ''
     */
    private function certificate(): array
    {
        $host = str_contains($this->host, ':') ? '[' . trim($this->host, '[]') . ']' : $this->host;
        $ssl = ['verify_peer' => false, 'verify_peer_name' => false, 'capture_peer_cert' => true, 'peer_name' => trim($this->host, '[]')];
        $context = stream_context_create(['ssl' => $ssl]);
        $s = @stream_socket_client("tcp://$host:{$this->port}", $no, $error, $this->timeout, STREAM_CLIENT_CONNECT, $context);
        $cert = null;
        if ($s !== false) {
            stream_set_timeout($s, $this->timeout);
            $answer = static function () use ($s): string {
                do {
                    $line = fgets($s, 4096);
                } while (is_string($line) && !preg_match('/^\d{3} /', $line));
                return (string) $line;
            };
            $answer();
            fwrite($s, "AUTH TLS\r\n");
            if (str_starts_with($answer(), '234') && @stream_socket_enable_crypto($s, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                $cert = stream_context_get_options($context)['ssl']['peer_certificate'] ?? null;
            }
            fclose($s);
        }
        $pem = $cert !== null ? (openssl_pkey_get_details(openssl_pkey_get_public($cert) ?: throw new DeployException("The certificate of {$this->host} cannot be read."))['key'] ?? '') : '';
        $der = base64_decode((string) preg_replace('/-----[^-]+-----|\s+/', '', $pem), true);
        if ($cert === null || $der === false || $der === '') {
            throw new DeployException("The certificate of {$this->host} cannot be checked. Nothing was sent.");
        }
        $info = openssl_x509_parse($cert) ?: [];
        preg_match_all('/DNS:([^,\s]+)/', (string) ($info['extensions']['subjectAltName'] ?? ''), $m);
        $names = $m[1] !== [] ? $m[1] : array_values(array_filter([$info['subject']['CN'] ?? null], is_string(...)));
        $until = (int) ($info['validTo_time_t'] ?? 0);
        return ['sha256//' . base64_encode(hash('sha256', $der, true)), $names, $until > 0 && $until < time() ? 'Its certificate ran out on ' . gmdate('Y-m-d', $until) . '.' : ''];
    }
}
