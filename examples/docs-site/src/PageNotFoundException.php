<?php

declare(strict_types=1);

namespace Raphp\Examples\DocsSite;

use RuntimeException;

/** The site has no page at the address asked for. */
final class PageNotFoundException extends RuntimeException {}
