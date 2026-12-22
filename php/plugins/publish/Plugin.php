<?php

declare(strict_types=1);

namespace LouLocal\Publish;

use Lou\Plugin\Registry;

/**
 * Lou Desktop's Publish screen in Lou's admin. Lou Desktop installs it into every working copy (local-plugins/) and
 * keeps it on; the code that publishes is Lou Desktop's own (LouDesktop\Deploy), so it only works inside the app.
 */
final class Plugin implements \Lou\Plugin\Plugin
{
    public function register(Registry $r): void
    {
        foreach ([['GET', 'publish'], ['GET', 'publish-target'], ['GET', 'publish-status'], ['POST', 'publish-target'],
                     ['POST', 'publish-target-delete'], ['POST', 'publish-run'], ['POST', 'publish-cancel']] as [$method, $route]) {
            $r->adminRoute($method, $route, AdminPages::class, 'editor');
        }
        $r->menuItem('publish', 'Publish to the web', 'ext', 'editor', ['publish-target', 'publish-status']);
    }
}
