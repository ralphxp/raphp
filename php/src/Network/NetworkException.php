<?php

declare(strict_types=1);

namespace Raphp\Network;

use Raphp\Error\RaphpException;

/**
 * A connection, a listener or a datagram socket could not be made, or an address is not one Raphp takes. The
 * message names the address; the underlying error is the previous exception.
 */
final class NetworkException extends RaphpException {}
