<?php

declare(strict_types=1);

namespace Raphp\Dns;

/** No nameserver answered within the configured time and attempts. */
final class DnsTimeoutException extends DnsException {}
