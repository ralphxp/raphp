<?php

declare(strict_types=1);

namespace Raphp\WebSocket;

use Raphp\Stream\ClosedException;

/** A message sent on a WebSocket connection that is closed or closing. */
final class WebSocketClosedException extends ClosedException {}
