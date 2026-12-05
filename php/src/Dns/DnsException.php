<?php

declare(strict_types=1);

namespace Raphp\Dns;

/** A name could not be resolved: it is not a valid name, has no address, or the nameservers failed. */
class DnsException extends \RuntimeException {}
