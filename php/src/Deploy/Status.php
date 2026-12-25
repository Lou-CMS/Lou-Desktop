<?php

declare(strict_types=1);

namespace LouDesktop\Deploy;

/**
 * What the running (or last) deploy of a working copy is doing: var/deploy-status.json, written by the deploy
 * process, read by the Publish screen. var/deploy.lock is held while one runs, so a deploy that was killed (the app
 * quit) shows as stopped rather than running forever.
 */
final class Status
{
    /** @var resource|null */
    private $lock = null;

    public function __construct(private readonly string $work)
    {
    }

    /** Take the lock, or false when another deploy of this site runs. */
    public function lock(): bool
    {
        \LouDesktop\Files::ensureDir("$this->work/var");
        $h = fopen("$this->work/var/deploy.lock", 'c');
        if ($h === false || !flock($h, LOCK_EX | LOCK_NB)) {
            if ($h !== false) {
                fclose($h);
            }
            return false;
        }
        $this->lock = $h;
        return true;
    }

    public function unlock(): void
    {
        if ($this->lock !== null) {
            flock($this->lock, LOCK_UN);
            fclose($this->lock);
            $this->lock = null;
        }
    }

    /** Whether a deploy holds the lock right now (in any process). */
    public function running(): bool
    {
        if ($this->lock !== null) {
            return true;
        }
        if (!is_file("$this->work/var/deploy.lock")) {
            return false;
        }
        $h = fopen("$this->work/var/deploy.lock", 'c');
        if ($h === false) {
            return false;
        }
        $free = flock($h, LOCK_EX | LOCK_NB);
        if ($free) {
            flock($h, LOCK_UN);
        }
        fclose($h);
        return !$free;
    }

    /** Cancel on the progress page: the running deploy looks for this mark between files and stops. */
    public function cancel(): void
    {
        touch("$this->work/var/deploy-cancel");
    }

    public function cancelled(): bool
    {
        clearstatcache(true, "$this->work/var/deploy-cancel");
        return is_file("$this->work/var/deploy-cancel");
    }

    public function forgetCancel(): void
    {
        @unlink("$this->work/var/deploy-cancel");
    }

    /** @param array<string, mixed> $data */
    public function write(array $data): void
    {
        $file = "$this->work/var/deploy-status.json";
        $tmp = "$file.tmp-" . bin2hex(random_bytes(4));
        file_put_contents($tmp, json_encode($data + ['at' => gmdate('c')], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        \LouDesktop\Files::replace($tmp, $file);
    }

    /**
     * The last status; a "running" one whose process is gone reads as "stopped".
     * @return array<string, mixed>|null
     */
    public function read(): ?array
    {
        $file = "$this->work/var/deploy-status.json";
        $s = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        if (!is_array($s)) {
            return null;
        }
        // (a deploy that was just started may not hold the lock yet)
        $starting = ($s['step'] ?? '') === 'start' && time() - (int) strtotime((string) ($s['at'] ?? '')) < 15;
        if (($s['state'] ?? '') === 'running' && !$starting && !$this->running()) {
            $s['state'] = 'stopped';
        }
        return $s;
    }
}
