<?php

declare(strict_types=1);

namespace Bpmore\Beacon\Fetch;

/**
 * The address was refused, not unreachable: the wrong scheme, or a host
 * that resolves somewhere Beacon does not fetch from. A TransportFailed so
 * the poller treats it like any other fetch that got no answer, and its
 * own class so the settings screen can tell a refusal from a DNS blip.
 */
final class UnsafeUrl extends TransportFailed {}
