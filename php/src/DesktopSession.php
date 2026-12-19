<?php

declare(strict_types=1);

namespace LouDesktop;

use Lou\Admin\SessionStore;
use Lou\Admin\Users;

/**
 * The admin's session in the desktop app: Lou's own file session, always signed in as the desktop account.
 * Gate has already checked the per-launch key, which is the sign-in. Lou's CSRF tokens stay as they are.
 *
 * Phase 1 spike only: the desktop profile in Lou core (phase 2) replaces this with a proper "no login" mode that also
 * hides Users, two-step login and the other server-only screens.
 */
final class DesktopSession implements SessionStore
{
    public function __construct(private readonly SessionStore $inner, Users $users)
    {
        $now = time();
        $sv = $users->sessionVersion(WorkingCopy::USER);
        if ($inner->get('user') !== WorkingCopy::USER || (int) $inner->get('sv', -1) !== $sv) {
            $inner->regenerate();
            $inner->set('user', WorkingCopy::USER);
            $inner->set('role', 'admin');
            $inner->set('sv', $sv);
            $inner->set('csrf', bin2hex(random_bytes(32)));
        }
        // the window stays open for days: no idle or absolute timeout
        $inner->set('started', $now);
        $inner->set('seen', $now);
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->inner->get($key, $default);
    }

    public function set(string $key, mixed $value): void
    {
        $this->inner->set($key, $value);
    }

    public function regenerate(): void
    {
        $this->inner->regenerate();
    }

    public function destroy(): void
    {
        // "Log out" has no meaning here; the next request signs in again
        $this->inner->destroy();
    }
}
