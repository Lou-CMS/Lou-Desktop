<?php

declare(strict_types=1);

namespace LouLocal\Publish;

use Lou\Plugin\AdminContext;
use Lou\Plugin\Registry;
use LouDesktop\Deploy\Targets;

/**
 * Lou Desktop's own screens in Lou's admin: Publish, and "Keep history with the site" (from the app's File menu). Lou Desktop installs it into every working copy (local-plugins/) and
 * keeps it on; the code that publishes is Lou Desktop's own (LouDesktop\Deploy), so it only works inside the app.
 */
final class Plugin implements \Lou\Plugin\Plugin
{
    public function register(Registry $r): void
    {
        foreach ([['GET', 'publish'], ['GET', 'publish-target'], ['GET', 'publish-status'], ['POST', 'publish-target'],
                     ['POST', 'publish-target-delete'], ['POST', 'publish-run'], ['POST', 'publish-cancel'], ['POST', 'publish-trust'],
                     ['GET', 'keep-history'], ['POST', 'keep-history']] as [$method, $route]) {
            $r->adminRoute($method, $route, AdminPages::class, 'editor');
        }
        $r->menuItem('publish', 'Publish to the web', 'ext', 'editor', ['publish-target', 'publish-status']);
        $r->publishedAt(static fn (AdminContext $a): ?string => (new Targets($a->app()->root))->publishedAt($a->app()));   // the top bar's link to the published site
    }
}
