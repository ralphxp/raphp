<?php

declare(strict_types=1);

namespace Raphp\Http\Server\Http2\Internal;

use Raphp\Async\DeferredCancellation;

/**
 * One HTTP/2 stream of a connection, as the server tracks it.
 *
 * @internal
 */
final class Stream
{
    /** Receiving the request: its body may still come. */
    public bool $remoteOpen = true;

    /** Its response is not finished. */
    public bool $localOpen = true;

    /** Bytes the peer may still send on this stream before this side gives more window. */
    public int $receiveWindow;

    /** Bytes this side may still send on this stream. */
    public int $sendWindow;

    /** Body bytes received, against `content-length`. */
    public int $received = 0;

    public ?int $contentLength = null;

    /** The body passed its limit: what else comes is dropped while the 413 is answered. */
    public bool $overLimit = false;

    public ?Body $body = null;

    public readonly DeferredCancellation $cancel;

    public function __construct(public readonly int $id, int $receiveWindow, int $sendWindow)
    {
        $this->receiveWindow = $receiveWindow;
        $this->sendWindow = $sendWindow;
        $this->cancel = new DeferredCancellation();
    }
}
