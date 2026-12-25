<?php

declare(strict_types=1);

namespace LouDesktop\Deploy;

/** The person pressed Cancel while the site was being published. */
final class DeployCancelled extends DeployException
{
    public function __construct()
    {
        parent::__construct('Publishing was cancelled.');
    }
}
