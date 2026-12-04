<?php

declare(strict_types=1);

namespace Raphp\Stream;

/** A write to a stream that is closed, by this side or the other. */
class ClosedException extends StreamException {}
