<?php

declare(strict_types=1);

namespace LouDesktop;

/**
 * .lou/site.json: what the app keeps with the site (option C of the plan). The site id tells the app which
 * site this is when the file is moved or renamed; keepHistory is the "Keep history with the site" switch (SiteHistory).
 */
final class SiteState
{
    public const FORMAT = 1;

    private function __construct(public readonly string $id, public readonly int $format, public readonly bool $keepHistory = false)
    {
    }

    /** Read .lou/site.json under $dir, creating it with a new id when it is missing or unreadable. */
    public static function load(string $dir): self
    {
        $file = "$dir/.lou/site.json";
        $data = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        if (is_array($data) && is_string($data['id'] ?? null) && preg_match('/^[a-f0-9]{32}$/', $data['id'])) {
            return new self($data['id'], (int) ($data['format'] ?? self::FORMAT), ($data['history'] ?? false) === true);
        }
        $state = new self(bin2hex(random_bytes(16)), self::FORMAT);
        $state->write($dir);
        return $state;
    }

    public static function keepHistory(string $dir, bool $on): void
    {
        $s = self::load($dir);
        (new self($s->id, $s->format, $on))->write($dir);
    }

    private function write(string $dir): void
    {
        Files::ensureDir("$dir/.lou");
        $tmp = "$dir/.lou/site.json.tmp-" . bin2hex(random_bytes(4));
        file_put_contents($tmp, json_encode(['id' => $this->id, 'format' => $this->format] + ($this->keepHistory ? ['history' => true] : []), JSON_PRETTY_PRINT) . "\n");
        Files::replace($tmp, "$dir/.lou/site.json");
    }
}
