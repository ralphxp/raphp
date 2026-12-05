<?php

declare(strict_types=1);

namespace Raphp\Tests\Fixtures\Skeleton;

use Raphp\Http\Router;
use Raphp\Http\Server\Request;
use Raphp\Http\Server\Response;
use Raphp\Supervisor\Supervisor;

/** A controller made by the container: its supervisor is the master's. */
final readonly class Greeter
{
    public function __construct(private Supervisor $supervisor) {}

    public function greet(Request $request): Response
    {
        $loud = $this->supervisor->call('shout', 'upper', ['text' => 'hello ' . Router::parameters($request)['name']]);

        return new Response(body: \is_string($loud) ? $loud : 'not a string');
    }
}
