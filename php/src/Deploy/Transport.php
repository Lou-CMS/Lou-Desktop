<?php

declare(strict_types=1);

namespace LouDesktop\Deploy;

/**
 * Where a deploy sends files: a folder, a zip, an FTP or SFTP server, a Git host. The engine (Deployer) decides what
 * to send; a transport only knows how. Paths are relative, with / between folders.
 */
interface Transport
{
    /** Connect, sign in, check the place exists. Throws DeployException with a message for people. */
    public function open(): void;

    /** Put one file at $rel (folders are made as needed), replacing what is there. */
    public function put(string $rel, string $localFile): void;

    /** Remove a file the last deploy put there (and folders left empty by it). Missing is fine. */
    public function delete(string $rel): void;

    /** Finish (a zip is written, a Git commit made, a connection closed). */
    public function close(): void;

    /** Stop after a failure: drop what isn't finished (a half-written zip, an open connection). Never throws. */
    public function abort(): void;

    /** True when every deploy sends everything (a zip): the engine then skips the comparison. */
    public function full(): bool;
}
