<?php

declare(strict_types=1);

namespace Raphp\Http\Client;

/**
 * The server's answer broke HTTP or the client's limits (headers or body too large); the previous of the exception
 * the caller gets.
 */
final class ParseException extends \RuntimeException {}
