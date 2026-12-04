<?php

declare(strict_types=1);

namespace Raphp\Core\Container;

use Psr\Container\NotFoundExceptionInterface;

/** No definition for the id asked for, and it is not a class that can be autowired. */
final class NotFoundException extends ContainerException implements NotFoundExceptionInterface {}
