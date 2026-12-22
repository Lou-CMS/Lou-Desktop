<?php

declare(strict_types=1);

namespace LouDesktop\Deploy;

/** A deploy problem with a message meant for the person publishing (no stack traces, no secrets). */
class DeployException extends \RuntimeException
{
}
