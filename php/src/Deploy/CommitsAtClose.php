<?php

declare(strict_types=1);

namespace LouDesktop\Deploy;

/**
 * A target where files land only when close() commits them (GitHub Pages, GitLab Pages): if a publish stops before
 * that, the engine keeps the last manifest as it was, so the next publish sends those files again.
 */
interface CommitsAtClose extends Transport
{
}
