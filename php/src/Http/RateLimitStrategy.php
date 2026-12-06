<?php

declare(strict_types=1);

namespace Raphp\Http;

/** How {@see RateLimit} counts (plan P11.6). */
enum RateLimitStrategy
{
    /**
     * `$limit` requests in a window of `$seconds`, from a key's first request; the next window starts afresh. Simple
     * and exact to explain, but a client can send `$limit` at the end of one window and `$limit` at the start of the
     * next.
     */
    case FixedWindow;

    /**
     * A bucket of `$limit` tokens, filled again at `$limit` every `$seconds`, one token a request: bursts up to
     * `$limit`, then a steady rate.
     */
    case TokenBucket;
}
