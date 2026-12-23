<?php

declare(strict_types=1);

namespace LouDesktop\Deploy;

use Lou\Http\HttpClient;

/** An HTTP client that can have several requests under way at once. */
interface ParallelHttp extends HttpClient
{
    /**
     * @param list<array{0: string, 1: string, 2: array<string, string>, 3: ?string}> $requests method, address, headers, body
     * @return list<array{status: int, body: string, retryAfter?: int}> in the same order
     */
    public function all(array $requests): array;
}
