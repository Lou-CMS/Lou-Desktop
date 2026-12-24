<?php

declare(strict_types=1);

namespace LouDesktop\Deploy;

/**
 * The server can't be recognised by itself: a first SFTP connection, or an FTPS certificate that doesn't prove the
 * server's name. Nothing was sent, not even the password. The Publish screen shows this and asks; a yes keeps $key in
 * the target's $setting (Targets::remember), and only that server is accepted from then on.
 */
final class UnknownServer extends DeployException
{
    /** @param string $setting 'host_key' or 'cert_key' @param string $about what is known of the server, for the person */
    public function __construct(public readonly string $setting, public readonly string $key, public readonly string $host, string $message, public readonly string $about = '')
    {
        parent::__construct($message);
    }
}
