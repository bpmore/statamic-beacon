<?php

declare(strict_types=1);

namespace Bpmore\Beacon\Fetch;

use RuntimeException;

/** No response at all: timeout, DNS, refused connection. Or, as `UnsafeUrl`, a request never made. */
class TransportFailed extends RuntimeException {}
