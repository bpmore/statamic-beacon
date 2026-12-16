<?php

declare(strict_types=1);

namespace Bpmore\Beacon\Fetch;

/**
 * A checked address and the one IP the transport may connect to for it.
 * The pin is what stops a name from answering with a public address at
 * check time and a private one a moment later.
 */
final class Destination
{
    public function __construct(
        public readonly string $url,
        public readonly string $host,
        public readonly int $port,
        public readonly string $ip,
    ) {}

    /** In curl's CURLOPT_RESOLVE form, so TLS still verifies the name while the socket goes to the checked address. */
    public function pin(): string
    {
        return "{$this->host}:{$this->port}:{$this->ip}";
    }
}
