<?php

declare(strict_types=1);

namespace Bpmore\Beacon\Fetch;

/**
 * Where a remote source may point.
 *
 * A source address is typed into the settings screen, so anyone who can
 * edit addon settings can write one, and what the address answers with is
 * mapped into alerts that render on every page. Without this check that is
 * a way to read a cloud instance's metadata service, an admin page on the
 * private network, or anything on the server's own loopback, through the
 * public banner. Laravel's `url` rule lets all of those through.
 *
 * The rules: http or https only. The host resolves, and every address it
 * resolves to is public: no loopback, private, link-local, carrier-grade
 * NAT, multicast, reserved or documentation range, and none of the IPv6
 * forms that carry one of those inside. The address that passed is the one
 * the transport connects to, pinned, and every redirect hop is checked
 * again, so neither a name that changes its answer nor a public host that
 * answers with a redirect gets anywhere the address itself could not.
 *
 * `allowPrivate` is the escape hatch for a feed that really does live on
 * the private network. It lives in the config file only, never on the
 * screen, so the person who can type an address cannot also switch the
 * check off.
 */
final class OutboundUrl
{
    private const HINT = 'Beacon fetches from public addresses only; `outbound.allow_private_hosts` in config/statamic-beacon.php is the override.';

    /** Address blocks a source may not resolve to: network, prefix length, and the words the refusal uses. */
    private const BLOCKED_V4 = [
        ['0.0.0.0', 8, 'the "this network" range'],
        ['10.0.0.0', 8, 'a private network address'],
        ['100.64.0.0', 10, 'a carrier-grade NAT address'],
        ['127.0.0.0', 8, 'a loopback address'],
        ['169.254.0.0', 16, 'a link-local address (where cloud metadata services live)'],
        ['172.16.0.0', 12, 'a private network address'],
        ['192.0.0.0', 24, 'a reserved address'],
        ['192.0.2.0', 24, 'a documentation address'],
        ['192.88.99.0', 24, 'a reserved address'],
        ['192.168.0.0', 16, 'a private network address'],
        ['198.18.0.0', 15, 'a benchmarking address'],
        ['198.51.100.0', 24, 'a documentation address'],
        ['203.0.113.0', 24, 'a documentation address'],
        ['224.0.0.0', 4, 'a multicast address'],
        ['240.0.0.0', 4, 'a reserved address'],
    ];

    private const BLOCKED_V6 = [
        ['::', 96, 'a loopback or unspecified address'],
        ['64:ff9b:1::', 48, 'a local NAT64 address'],
        ['100::', 64, 'a discard address'],
        ['2001:2::', 48, 'a benchmarking address'],
        ['2001:10::', 28, 'a reserved address'],
        ['2001:db8::', 32, 'a documentation address'],
        ['fc00::', 7, 'a unique local address'],
        ['fe80::', 10, 'a link-local address'],
        ['fec0::', 10, 'a site-local address'],
        ['ff00::', 8, 'a multicast address'],
    ];

    /**
     * @param  list<string>  $allowHosts  names exempt from the address check, matched exactly
     */
    public function __construct(
        private readonly HostResolver $resolver,
        private readonly bool $allowPrivate = false,
        private readonly array $allowHosts = [],
    ) {}

    /**
     * @throws UnsafeUrl  the address is refused and will be until the config or the address changes
     * @throws TransportFailed  the name does not resolve right now
     */
    public function check(string $url): Destination
    {
        $parts = parse_url($url);

        if ($parts === false || ! isset($parts['scheme'], $parts['host'])) {
            throw new UnsafeUrl("`{$url}` is not an absolute http or https address.");
        }

        $scheme = strtolower($parts['scheme']);

        if (! in_array($scheme, ['http', 'https'], true)) {
            throw new UnsafeUrl("Beacon fetches over http or https only, not `{$scheme}`.");
        }

        $host = strtolower(rtrim(trim($parts['host'], '[]'), '.'));
        $port = (int) ($parts['port'] ?? ($scheme === 'https' ? 443 : 80));

        if ($host === '') {
            throw new UnsafeUrl("`{$url}` names no host.");
        }

        $exempt = $this->allowPrivate || in_array($host, array_map('strtolower', $this->allowHosts), true);

        // The name is refused before resolving: on a server with no hosts
        // entry it would not resolve and the refusal would read as a blip.
        if (! $exempt && ($host === 'localhost' || str_ends_with($host, '.localhost'))) {
            throw new UnsafeUrl("`{$host}` is this server itself. ".self::HINT);
        }

        $addresses = filter_var($host, FILTER_VALIDATE_IP) !== false ? [$host] : $this->resolver->resolve($host);

        if ($addresses === []) {
            throw new TransportFailed("`{$host}` does not resolve.");
        }

        if (! $exempt) {
            foreach ($addresses as $ip) {
                $reason = self::whyNotPublic($ip);

                if ($reason !== null) {
                    throw new UnsafeUrl(sprintf('`%s` resolves to %s, %s. %s', $host, $ip, $reason, self::HINT));
                }
            }
        }

        return new Destination($url, $host, $port, $addresses[0]);
    }

    public static function isPublicAddress(string $ip): bool
    {
        return self::whyNotPublic($ip) === null;
    }

    /** Null for a public address, otherwise the words for why it is not. */
    public static function whyNotPublic(string $ip): ?string
    {
        $packed = @inet_pton($ip);

        if ($packed === false) {
            return 'not an address';
        }

        if (strlen($packed) === 4) {
            return self::blockedV4($packed);
        }

        // An IPv4 address carried inside an IPv6 one is judged as the IPv4
        // address: mapped (::ffff:10.0.0.1 is 10.0.0.1 to the socket), the
        // NAT64 well-known prefix, and 6to4.
        if (self::inRange($packed, '::ffff:0:0', 96) || self::inRange($packed, '64:ff9b::', 96)) {
            return self::blockedV4(substr($packed, 12));
        }

        if (self::inRange($packed, '2002::', 16)) {
            return self::blockedV4(substr($packed, 2, 4));
        }

        foreach (self::BLOCKED_V6 as [$network, $bits, $reason]) {
            if (self::inRange($packed, $network, $bits)) {
                return $reason;
            }
        }

        return null;
    }

    private static function blockedV4(string $packed): ?string
    {
        foreach (self::BLOCKED_V4 as [$network, $bits, $reason]) {
            if (self::inRange($packed, $network, $bits)) {
                return $reason;
            }
        }

        return null;
    }

    private static function inRange(string $packed, string $network, int $bits): bool
    {
        $net = inet_pton($network);

        if ($net === false || strlen($net) !== strlen($packed)) {
            return false;
        }

        $whole = intdiv($bits, 8);

        if (substr($packed, 0, $whole) !== substr($net, 0, $whole)) {
            return false;
        }

        $rest = $bits % 8;

        if ($rest === 0) {
            return true;
        }

        $mask = (0xFF << (8 - $rest)) & 0xFF;

        return (ord($packed[$whole]) & $mask) === (ord($net[$whole]) & $mask);
    }
}
