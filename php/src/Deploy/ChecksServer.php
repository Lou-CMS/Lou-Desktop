<?php

declare(strict_types=1);

namespace LouDesktop\Deploy;

/** A transport whose server says who it is (SFTP host key, FTPS certificate), before any password is sent. */
interface ChecksServer
{
    /** Connect once and hang up again. Throws UnknownServer when the person has to say that it is the right server. */
    public function checkServer(): void;
}
