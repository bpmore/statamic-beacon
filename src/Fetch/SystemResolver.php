<?php

declare(strict_types=1);

namespace Bpmore\Beacon\Fetch;

/**
 * The operating system's resolver: /etc/hosts and DNS, A and AAAA records
 * both. Every address comes back, not the first, because the check that
 * uses them refuses a name if any of its addresses is private: a name that
 * answers with one public and one private address is the oldest trick for
 * getting past a check that looks at one.
 */
final class SystemResolver implements HostResolver
{
    public function resolve(string $host): array
    {
        $addresses = [];

        foreach (gethostbynamel($host) ?: [] as $ip) {
            $addresses[] = $ip;
        }

        foreach (@dns_get_record($host, DNS_AAAA) ?: [] as $record) {
            if (is_string($record['ipv6'] ?? null) && $record['ipv6'] !== '') {
                $addresses[] = $record['ipv6'];
            }
        }

        return array_values(array_unique($addresses));
    }
}
