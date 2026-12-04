<?php

declare(strict_types=1);

namespace Raphp\Dns;

/**
 * A name could not be resolved: it is not a valid name, has no address, or the nameservers failed. Extends Amp's, so
 * Amp's clients, which resolve through Raphp's resolver until they are replaced (plan P10.3c), handle it as theirs.
 */
class DnsException extends \Amp\Dns\DnsException {}
