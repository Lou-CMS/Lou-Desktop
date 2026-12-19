<?php

declare(strict_types=1);

namespace LouDesktop\Deploy;

/** Paths on a server: the target's folder plus a file's relative path, and the folders above it. */
final class RemotePath
{
    public function __construct(private readonly string $base)
    {
    }

    public static function checkFolder(string $folder): ?string
    {
        if ($folder !== '' && (str_contains($folder, '\\') || in_array('..', explode('/', $folder), true))) {
            return 'Give the folder on the server with / between names, for example /public_html.';
        }
        return null;
    }

    public function file(string $rel): string
    {
        if (!Deployer::safeRel($rel)) {
            throw new DeployException("Refusing the path $rel.");
        }
        return $this->root() . '/' . $rel;
    }

    /** The folder without a trailing slash: "." for the folder the login starts in, "" for the server's top (/). */
    public function root(): string
    {
        if (trim($this->base) === '') {
            return '.';
        }
        return rtrim($this->base, '/');
    }

    /** Folders between the target folder and $rel's file, deepest first (for removing empty ones). @return list<string> */
    public function parents(string $rel): array
    {
        $out = [];
        $parts = explode('/', $rel);
        array_pop($parts);
        while ($parts !== []) {
            $out[] = $this->root() . '/' . implode('/', $parts);
            array_pop($parts);
        }
        return $out;
    }
}
