<?php

declare(strict_types=1);

namespace Raphp\Core\Container;

use Psr\Container\ContainerExceptionInterface;

/** A service could not be built: a parameter nothing can fill, a circular dependency, a class that cannot be made. */
class ContainerException extends \RuntimeException implements ContainerExceptionInterface {}
