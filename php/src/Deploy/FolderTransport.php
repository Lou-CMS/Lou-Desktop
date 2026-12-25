<?php

declare(strict_types=1);

namespace LouDesktop\Deploy;

/**
 * A folder on this computer (a synced Dropbox/OneDrive folder, a USB stick, a local web server's folder). Only files
 * an earlier deploy put there are ever removed: anything else in the folder is left alone.
 */
final class FolderTransport implements Transport, SetsAside
{
    public function __construct(private readonly string $dir)
    {
    }

    public static function check(string $dir): ?string
    {
        if (!self::absolute($dir)) {
            return 'Give the full path of the folder, for example /Users/me/Sites/example or C:\\Sites\\example.';
        }
        $norm = rtrim(str_replace('\\', '/', $dir), '/');
        if ($norm === '' || preg_match('#^[A-Za-z]:$#', $norm)) {
            return 'Choose a folder, not a whole drive.';
        }
        $home = rtrim(str_replace('\\', '/', (string) (getenv('HOME') ?: getenv('USERPROFILE'))), '/');
        if ($home !== '' && strcasecmp($norm, $home) === 0) {
            return 'Choose a folder of its own, not your home folder.';
        }
        return null;
    }

    public function open(): void
    {
        $problem = self::check($this->dir);
        if ($problem !== null) {
            throw new DeployException($problem);
        }
        if (!is_dir($this->dir) && !@mkdir($this->dir, 0777, true) && !is_dir($this->dir)) {
            throw new DeployException("The folder {$this->dir} does not exist and cannot be made.");
        }
        if (!is_writable($this->dir)) {
            throw new DeployException("The folder {$this->dir} cannot be written to.");
        }
    }

    public function put(string $rel, string $localFile): void
    {
        $to = $this->path($rel);
        $dir = dirname($to);
        if (!is_dir($dir) && !@mkdir($dir, 0777, true) && !is_dir($dir)) {
            throw new DeployException("Cannot make the folder $dir.");
        }
        $tmp = "$to.lou-tmp";
        if (!@copy($localFile, $tmp) || !@rename($tmp, $to)) {
            @unlink($tmp);
            throw new DeployException("Cannot write $to.");
        }
    }

    public function delete(string $rel): void
    {
        $file = $this->path($rel);
        if (is_file($file) && !@unlink($file)) {
            throw new DeployException("Cannot remove $file.");
        }
        // folders the site left empty go too, up to the target folder itself
        $root = rtrim(str_replace('\\', '/', $this->dir), '/');
        for ($d = dirname(str_replace('\\', '/', $file)); strlen($d) > strlen($root) && is_dir($d); $d = dirname($d)) {
            if ((scandir($d) ?: ['.', '..', 'x']) !== ['.', '..'] || !@rmdir($d)) {
                break;
            }
        }
    }

    public function setAside(string $rel, string $suffix): bool
    {
        $file = $this->path($rel);
        return is_file($file) && !file_exists($file . $suffix) && @rename($file, $file . $suffix);
    }

    public function close(): void
    {
    }

    public function abort(): void
    {
    }

    public function full(): bool
    {
        return false;
    }

    private function path(string $rel): string
    {
        if (!Deployer::safeRel($rel)) {
            throw new DeployException("Refusing the path $rel.");
        }
        return rtrim($this->dir, '/\\') . '/' . $rel;
    }

    public static function absolute(string $p): bool
    {
        return str_starts_with($p, '/') || (bool) preg_match('#^[A-Za-z]:[\\\\/]#', $p) || str_starts_with($p, '\\\\');
    }
}
