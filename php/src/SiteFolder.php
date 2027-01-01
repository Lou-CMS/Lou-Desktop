<?php

declare(strict_types=1);

namespace LouDesktop;

/**
 * A site as a plain folder instead of a .lou file, for people who keep it in Git or edit its files by hand:
 * <folder>/site/ and <folder>/.lou/, the same two parts a .lou file holds. Nothing else in the folder is looked at.
 *
 * The admin still works on a working copy in the app's data folder. Opening brings the folder's changes into the
 * copy; saving writes the copy's changes to the folder, only the files that differ (so Git shows real changes only).
 * var/desktop-folder.json in the copy remembers every file's hash as both sides last had it. With it, a file changed
 * on one side only goes to the other. One changed on both sides is settled by what the person just did (opening: the
 * folder's version; saving: the app's), and the other version is kept under var/recovered/<time>/.
 */
final class SiteFolder
{
    private const BASE = 'var/desktop-folder.json';

    /** Files that belong to other programs: not copied, not removed. */
    private const IGNORED = ['.git', '.DS_Store', 'Thumbs.db', 'desktop.ini'];

    private string $aside = '';

    /** @var list<string> code files left in the folder by save(), see SiteCode */
    private array $held = [];

    public function __construct(private readonly string $folder, private readonly string $copy)
    {
    }

    /** Bring the folder's changes into the working copy. The folder is only read. @return array{changed: int, aside: ?string} */
    public function open(): array
    {
        $this->check();
        return $this->sync(false);
    }

    /** Write the working copy's changes to the folder. @return array{written: int, changed: int, aside: ?string, held: list<string>} changed: files taken from the folder; held: left there, the person has to allow them first */
    public function save(): array
    {
        if (!is_file("$this->copy/site/config.php")) {
            throw new DesktopException('There is no site to save in this working copy.');
        }
        // also stops a folder that went away (a USB stick, a renamed folder) from looking like "every file deleted"
        $this->check();
        return $this->sync(true) + ['held' => $this->held];
    }

    /** Put the site into a folder that has none yet ("Save as folder"). */
    public function create(): void
    {
        if (!is_dir($this->folder)) {
            throw new DesktopException("There is no folder $this->folder.");
        }
        foreach (SiteFile::PARTS as $p) {
            if (file_exists("$this->folder/$p") || is_link("$this->folder/$p")) {
                throw new DesktopException("This folder already has a \"$p\" folder in it. Choose another folder, or open this one with File → Open folder.");
            }
        }
        foreach (self::files($this->copy) as $rel => $_) {
            $this->put("$this->copy/$rel", $this->folder, $rel);
        }
    }

    private function check(): void
    {
        if (!is_file("$this->folder/site/config.php")) {
            if (is_file("$this->folder/site/config.json")) {
                throw new DesktopException(SiteFile::NEWER);
            }
            throw new DesktopException("There is no Lou site in $this->folder (no site/config.php). Was the folder moved or renamed?");
        }
        foreach (SiteFile::PARTS as $p) {
            if (is_link("$this->folder/$p")) {
                throw new DesktopException("The \"$p\" folder in $this->folder is a link. Lou Desktop needs the real folder.");
            }
        }
    }

    /** @return array{written: int, changed: int, aside: ?string} */
    private function sync(bool $save): array
    {
        $base = $this->base();
        $ours = self::files($this->copy);
        $theirs = self::files($this->folder);
        $next = $base;
        $toFolder = $toCopy = [];
        $code = new SiteCode($this->copy);
        foreach (array_keys($ours + $theirs + $base) as $rel) {
            $rel = (string) $rel;
            [$o, $t, $b] = [$ours[$rel] ?? null, $theirs[$rel] ?? null, $base[$rel] ?? null];
            if ($o === $t) {
                $next[$rel] = $o;
            } elseif ($o === $b) {
                if ($save && $t !== null && !$code->allows($this->folder, $rel)) {
                    // the site is open, so its code would run at once: the next opening asks about it
                    $this->held[] = substr($rel, 5);
                    continue;
                }
                $toCopy[$rel] = $t;
            } elseif ($t === $b) {
                if ($save) {
                    $toFolder[$rel] = $o;
                }
            } elseif ($save) {
                $this->keep($this->folder, $rel, $t);
                $toFolder[$rel] = $o;
            } else {
                $this->keep($this->copy, $rel, $o);
                $toCopy[$rel] = $t;
            }
        }
        $next = $this->apply($toFolder, $this->copy, $this->folder) + $next;
        if ($toCopy !== []) {
            (new WorkingCopy($this->copy))->siteChanged();
        }
        $next = $this->apply($toCopy, $this->folder, $this->copy) + $next;
        Files::ensureDir("$this->copy/var");
        $tmp = "$this->copy/" . self::BASE . '.tmp';
        file_put_contents($tmp, json_encode(array_filter($next, static fn (?string $h): bool => $h !== null), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        Files::replace($tmp, "$this->copy/" . self::BASE);
        return ['written' => count($toFolder), 'changed' => count($toCopy), 'aside' => $this->aside === '' ? null : $this->aside];
    }

    /**
     * Removals first: when only a name's case changed, removing the old name after writing the new one would remove
     * the new file on Windows and macOS.
     * @param array<string, ?string> $changes path → new hash, null = remove
     * @return array<string, ?string> the same
     */
    private function apply(array $changes, string $from, string $to): array
    {
        foreach ($changes as $rel => $hash) {
            if ($hash === null) {
                $this->remove($to, (string) $rel);
            }
        }
        foreach ($changes as $rel => $hash) {
            if ($hash !== null) {
                $this->put("$from/$rel", $to, (string) $rel);
            }
        }
        return $changes;
    }

    private function put(string $source, string $root, string $rel): void
    {
        self::noLinks($root, $rel);
        $target = "$root/$rel";
        $dir = dirname($target);
        if (!is_dir($dir) && !@mkdir($dir, 0777, true) && !is_dir($dir)) {
            throw new DesktopException("Cannot create the folder $dir");
        }
        $tmp = $dir . '/.lou-desktop-' . bin2hex(random_bytes(4)) . '.tmp';
        if (!@copy($source, $tmp)) {
            @unlink($tmp);
            throw new DesktopException("Cannot write $target. Is the folder read-only, or the disk full?");
        }
        if (is_file($target)) {
            @chmod($tmp, fileperms($target) & 0777);
        }
        Files::replace($tmp, $target);
    }

    private function remove(string $root, string $rel): void
    {
        self::noLinks($root, $rel);
        $file = "$root/$rel";
        if (is_file($file) && !@unlink($file)) {
            throw new DesktopException("Cannot remove $file. Is it open in another program?");
        }
        // folders this leaves empty go too; rmdir() refuses any other
        for ($dir = dirname($rel); str_contains($dir, '/') && @rmdir("$root/$dir"); $dir = dirname($dir)) {
        }
    }

    /** The version that isn't used goes to var/recovered/. */
    private function keep(string $root, string $rel, ?string $hash): void
    {
        if ($hash === null) {
            return; // removed on that side: nothing to keep
        }
        if ($this->aside === '') {
            $this->aside = "$this->copy/var/recovered/" . date('Y-m-d-His');
        }
        Files::ensureDir(dirname("$this->aside/$rel"));
        if (!copy("$root/$rel", "$this->aside/$rel")) {
            throw new DesktopException("Cannot keep a copy of $rel");
        }
    }

    /** A link inside the site could lead anywhere on the computer: never write or remove through one. */
    private static function noLinks(string $root, string $rel): void
    {
        $path = $root;
        foreach (explode('/', $rel) as $seg) {
            $path .= "/$seg";
            if (is_link($path)) {
                throw new DesktopException("$path is a link, and Lou Desktop doesn't write through links.");
            }
        }
    }

    /** @return array<string, string> path relative to $root (site/… or .lou/…) → hash */
    private static function files(string $root): array
    {
        $out = [];
        foreach (SiteFile::PARTS as $p) {
            foreach (Files::listFiles("$root/$p") as $rel) {
                $name = basename($rel);
                if (array_intersect(explode('/', $rel), self::IGNORED) !== [] || (str_starts_with($name, '.lou-desktop-') && str_ends_with($name, '.tmp'))) {
                    continue;
                }
                $hash = hash_file('sha256', "$root/$p/$rel");
                if ($hash === false) {
                    // unreadable must not look like removed
                    throw new DesktopException("Cannot read $root/$p/$rel");
                }
                $out["$p/$rel"] = $hash;
            }
        }
        return $out;
    }

    /** @return array<string, string> */
    private function base(): array
    {
        $f = "$this->copy/" . self::BASE;
        $d = is_file($f) ? json_decode((string) file_get_contents($f), true) : null;
        return is_array($d) ? array_filter($d, is_string(...)) : [];
    }
}
