<?php

declare(strict_types=1);

namespace Bpmore\Beacon\Tests;

use Bpmore\Beacon\Fetch\HostResolver;

/**
 * Names answered from a map. No test resolves a real name: the suite
 * runs offline, and a real answer for `feed.example` would be whatever
 * the search domain made of it.
 */
final class FakeResolver implements HostResolver
{
    /** An address outside every blocked range, for any name the map does not list. */
    public const PUBLIC = '93.184.216.34';

    /** @param  array<string, list<string>>  $map  host => addresses; a missing host answers with one public address */
    public function __construct(private readonly array $map = [], private readonly bool $unknownResolves = true) {}

    public function resolve(string $host): array
    {
        if (array_key_exists($host, $this->map)) {
            return $this->map[$host];
        }

        return $this->unknownResolves ? [self::PUBLIC] : [];
    }
}
