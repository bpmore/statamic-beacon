<?php

declare(strict_types=1);

namespace Bpmore\Beacon\Fetch;

/**
 * Name to addresses. The addon layer asks the system resolver; tests
 * answer from a map, so no test resolves a real name.
 */
interface HostResolver
{
    /** @return list<string> every address the name answers with, empty when it does not resolve */
    public function resolve(string $host): array;
}
