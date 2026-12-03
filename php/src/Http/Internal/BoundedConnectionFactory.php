<?php

declare(strict_types=1);

namespace Raphp\Http\Internal;

use Amp\Cancellation;
use Amp\Http\Client\Connection\Connection;
use Amp\Http\Client\Connection\ConnectionFactory;
use Amp\Http\Client\Request;
use Amp\Http\Client\SocketException;
use WeakMap;

/**
 * Makes at most {@see self::PER_REQUEST} connections for one request.
 *
 * Amp's ConnectionLimitingPool opens a new connection, and again without end, whenever the one it just made is closed
 * before the request could use it (`getStreamFor` calls itself): a server that accepts and closes at once was
 * connected to more than 2,500 times in 20 s, and none of the request's timeouts ends that (F79). This ends it.
 *
 * @internal
 */
final class BoundedConnectionFactory implements ConnectionFactory
{
    public const int PER_REQUEST = 3;

    /** @var WeakMap<Request, int> */
    private WeakMap $made;

    public function __construct(private readonly ConnectionFactory $factory)
    {
        $this->made = new WeakMap();
    }

    public function create(Request $request, Cancellation $cancellation): Connection
    {
        $made = $this->made[$request] ?? 0;
        if ($made >= self::PER_REQUEST) {
            throw new SocketException('the server closed ' . self::PER_REQUEST . ' new connections before the request could be sent on one');
        }
        $this->made[$request] = $made + 1;

        return $this->factory->create($request, $cancellation);
    }
}
