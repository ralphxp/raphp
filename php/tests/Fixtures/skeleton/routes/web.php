<?php

declare(strict_types=1);

use Raphp\Core\App\Settings;
use Raphp\Http\Routes;
use Raphp\Http\Server\Request;
use Raphp\Http\Server\Response;
use Raphp\Tests\Fixtures\Skeleton\Greeter;

return static function (Routes $routes, Settings $settings): void {
    $routes->get('/', static fn(): Response => new Response(body: \is_string($name = $settings->get('app.name')) ? $name : ''), name: 'home');
    $routes->post('/echo', static fn(Request $request): Response => new Response(body: $request->getBody()->buffer()));
    $routes->group(prefix: '/greet', name: 'greet.', routes: static function (Routes $greet): void {
        $greet->get('/{name}', [Greeter::class, 'greet'], name: 'one');
    });
};
