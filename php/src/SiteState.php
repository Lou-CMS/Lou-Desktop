<?php

declare(strict_types=1);

namespace LouDesktop;

/**
 * .lou/site.json: what the app keeps with the site (option C of the plan). For now only the site id, which tells
 * the app which site this is when the file is moved or renamed. Deploy targets and manifests come later.
 */
final class SiteState
{
    public const FORMAT = 1;

    private function __construct(public readonly string $id, public readonly int $format)
    {
    }

    /** Read .lou/site.json under $dir, creating it with a new id when it is missing or unreadable. */
    public static function load(string $dir): self
    {
        $file = "$dir/.lou/site.json";
        $data = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        if (is_array($data) && is_string($data['id'] ?? null) && preg_match('/^[a-f0-9]{32}$/', $data['id'])) {
            return new self($data['id'], (int) ($data['format'] ?? self::FORMAT));
        }
        $state = new self(bin2hex(random_bytes(16)), self::FORMAT);
        Files::ensureDir("$dir/.lou");
        file_put_contents($file, json_encode(['id' => $state->id, 'format' => $state->format], JSON_PRETTY_PRINT) . "\n");
        return $state;
    }
}
