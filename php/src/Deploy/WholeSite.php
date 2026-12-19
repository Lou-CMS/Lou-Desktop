<?php

declare(strict_types=1);

namespace LouDesktop\Deploy;

/**
 * A host that takes the whole site's file list with every deploy and says itself which files it lacks (Netlify,
 * Cloudflare Pages). The engine then skips its own comparison: it hands over every file, sends what plan() names, and
 * close() makes the deploy. Files missing from the list are gone from the new deploy, so nothing is deleted one by one.
 */
interface WholeSite extends Transport
{
    /**
     * Called after open(), with every file of the build. Returns the files to send with put().
     * @param array<string, string> $files relative path => sha256
     * @return list<string>
     */
    public function plan(array $files, string $buildDir): array;
}
