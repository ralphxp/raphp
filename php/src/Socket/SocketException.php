<?php

declare(strict_types=1);

namespace Raphp\Socket;

use Raphp\Stream\StreamException;

/** A socket could not be made, bound, connected or used. */
class SocketException extends StreamException {}
