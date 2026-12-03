<?php

declare(strict_types=1);

namespace Raphp\Http;

/** A session could not be saved as asked: above all, it would be larger than its limit (plan P9.2). */
final class SessionException extends \RuntimeException {}
