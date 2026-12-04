<?php

declare(strict_types=1);

namespace Raphp\Http\Client;

/** A request's `transferTimeout` or `inactivityTimeout` passed; the previous of the exception the caller gets. */
final class TimeoutException extends \RuntimeException {}
