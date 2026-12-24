<?php

declare(strict_types=1);

namespace LouDesktop\Deploy;

/** A zip file of the whole site, for uploading by hand or handing over. Always complete, so it skips the comparison. */
final class ZipTransport implements Transport
{
    private ?\ZipArchive $zip = null;
    private string $tmp = '';

    public function __construct(private readonly string $file)
    {
    }

    public static function check(string $file): ?string
    {
        if (!FolderTransport::absolute($file) || !str_ends_with(strtolower($file), '.zip')) {
            return 'Give the full path of a .zip file, for example /Users/me/Desktop/example-site.zip.';
        }
        return null;
    }

    public function open(): void
    {
        $problem = self::check($this->file);
        if ($problem !== null) {
            throw new DeployException($problem);
        }
        $dir = dirname($this->file);
        if (!is_dir($dir) || !is_writable($dir)) {
            throw new DeployException("The folder $dir does not exist or cannot be written to.");
        }
        $this->tmp = $this->file . '.' . bin2hex(random_bytes(4)) . '.tmp';
        $this->zip = new \ZipArchive();
        if ($this->zip->open($this->tmp, \ZipArchive::CREATE | \ZipArchive::EXCL) !== true) {
            throw new DeployException("Cannot write {$this->file}.");
        }
    }

    public function put(string $rel, string $localFile): void
    {
        if (!Deployer::safeRel($rel)) {
            throw new DeployException("Refusing the path $rel.");
        }
        $this->zip?->addFile($localFile, $rel);
        if (preg_match('/\.(jpe?g|png|webp|avif|gif|woff2?|mp4|webm|pdf|zip)$/i', $rel)) {
            $this->zip?->setCompressionName($rel, \ZipArchive::CM_STORE);
        }
    }

    public function delete(string $rel): void
    {
    }

    public function close(): void
    {
        if ($this->zip === null) {
            return;
        }
        $ok = $this->zip->close();
        $this->zip = null;
        if (!$ok || !@rename($this->tmp, $this->file)) {
            @unlink($this->tmp);
            throw new DeployException("Cannot finish writing {$this->file}. Is the disk full?");
        }
    }

    public function abort(): void
    {
        if ($this->zip !== null) {
            $this->zip->unchangeAll();
            @$this->zip->close();
            $this->zip = null;
        }
        if ($this->tmp !== '') {
            @unlink($this->tmp);
        }
    }

    public function full(): bool
    {
        return true;
    }
}
