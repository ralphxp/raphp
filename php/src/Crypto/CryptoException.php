<?php

declare(strict_types=1);

namespace Raphp\Crypto;

use Raphp\Error\RaphpException;

/**
 * Sealed data that cannot be opened: altered, cut, sealed with another key or for another context, or not sealed by
 * {@see Crypto::seal()} at all. Deliberately says no more than that.
 */
final class CryptoException extends RaphpException {}
