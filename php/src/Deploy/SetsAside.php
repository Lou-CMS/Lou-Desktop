<?php

declare(strict_types=1);

namespace LouDesktop\Deploy;

/** A transport that can rename a file at the target, so one that was there before Lou isn't lost. */
interface SetsAside
{
    /** Rename $rel to $rel + $suffix if it exists. A file that already has that name stays. True when it was renamed. */
    public function setAside(string $rel, string $suffix): bool;
}
