<?php

declare(strict_types=1);

/*
 * Makes the key pair that signs Lou Desktop's updates, on your own computer, with plain PHP (sodium):
 *
 *   php php/UpdaterKey.php
 *
 * It asks for a password and prints two things:
 *  - the PRIVATE key (and you keep the password): add them as the repository secrets TAURI_SIGNING_PRIVATE_KEY and
 *    TAURI_SIGNING_PRIVATE_KEY_PASSWORD, and keep both in your password manager. Never commit them.
 *  - the PUBLIC key: it goes into src-tauri/tauri.conf.json (plugins.updater.pubkey); it is not secret.
 *
 * The format is the one `cargo tauri signer generate` writes (minisign keys, the secret one encrypted with scrypt),
 * so the Tauri CLI signs with it and the app's updater checks against it. Nothing is written to disk.
 */

final class UpdaterKey
{
    private const OPSLIMIT = 1048576;   // minisign's defaults
    private const MEMLIMIT = 33554432;

    /** @return array{public: string, private: string} both base64, as Tauri wants them */
    public static function generate(string $password): array
    {
        $pair = sodium_crypto_sign_keypair();
        $sk = sodium_crypto_sign_secretkey($pair);   // seed + public key, 64 bytes, as minisign keeps it
        $pk = sodium_crypto_sign_publickey($pair);
        $keynum = random_bytes(8);
        $salt = random_bytes(32);
        $chk = sodium_crypto_generichash('Ed' . $keynum . $sk, '', 32);
        $stream = sodium_crypto_pwhash_scryptsalsa208sha256(8 + 64 + 32, $password, $salt, self::OPSLIMIT, self::MEMLIMIT);
        $secret = 'Ed' . 'Sc' . 'B2' . $salt . pack('P', self::OPSLIMIT) . pack('P', self::MEMLIMIT) . (($keynum . $sk . $chk) ^ $stream);
        $id = strtoupper(bin2hex(strrev($keynum)));
        return [
            'public' => base64_encode("untrusted comment: minisign public key: $id\n" . base64_encode('Ed' . $keynum . $pk) . "\n"),
            'private' => base64_encode("untrusted comment: rsign encrypted secret key\n" . base64_encode($secret) . "\n"),
        ];
    }

    /** Opens a private key made by generate() (or the Tauri CLI). @return array{public: string, secret: string} raw keys */
    public static function open(string $private, string $password): array
    {
        $lines = explode("\n", (string) base64_decode($private, true));
        $raw = (string) base64_decode($lines[1] ?? '', true);
        if (strlen($raw) !== 158 || substr($raw, 0, 6) !== 'EdScB2') {
            throw new RuntimeException('Not a Tauri updater private key.');
        }
        [$salt, $ops, $mem] = [substr($raw, 6, 32), unpack('P', substr($raw, 38, 8))[1], unpack('P', substr($raw, 46, 8))[1]];
        $plain = substr($raw, 54) ^ sodium_crypto_pwhash_scryptsalsa208sha256(104, $password, $salt, $ops, $mem);
        [$keynum, $sk, $chk] = [substr($plain, 0, 8), substr($plain, 8, 64), substr($plain, 72, 32)];
        if (!hash_equals(sodium_crypto_generichash('Ed' . $keynum . $sk, '', 32), $chk)) {
            throw new RuntimeException('Wrong password for that key.');
        }
        return ['public' => base64_encode('Ed' . $keynum . sodium_crypto_sign_publickey_from_secretkey($sk)), 'secret' => $sk];
    }
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    if (!extension_loaded('sodium')) {
        fwrite(STDERR, "This needs PHP's sodium extension.\n");
        exit(1);
    }
    $ask = static function (string $prompt): string {
        echo $prompt;
        return rtrim((string) fgets(STDIN), "\r\n");
    };
    $password = $ask('Password for the private key (you will need it for the second secret): ');
    if (strlen($password) < 12 || $ask('The same password again: ') !== $password) {
        fwrite(STDERR, "The passwords differ, or the password is shorter than 12 characters.\n");
        exit(1);
    }
    $keys = UpdaterKey::generate($password);
    UpdaterKey::open($keys['private'], $password);   // reads back
    echo "\nTAURI_SIGNING_PRIVATE_KEY (secret: repository secret + password manager):\n\n{$keys['private']}\n";
    echo "\nTAURI_SIGNING_PRIVATE_KEY_PASSWORD: the password you just typed.\n";
    echo "\nPublic key (for src-tauri/tauri.conf.json, plugins.updater.pubkey; not secret):\n\n{$keys['public']}\n";
}
