<?php

/**
 * The routes. The first parameter is the registrar; ask for anything else the container holds (the settings, the
 * logger, the supervisor of the workers, your own services) by its type.
 */

declare(strict_types=1);

use App\Http\Controllers\HomeController;
use Raphp\Http\Router;
use Raphp\Http\Routes;
use Raphp\Http\Server\Request;
use Raphp\Http\Server\Response;

return static function (Routes $routes): void {
    $routes->get('/', [HomeController::class, 'index'], name: 'home');
    $routes->get('/hello/{name}', static function (Request $request): Response {
        return new Response(headers: ['content-type' => 'text/plain; charset=utf-8'], body: 'Hello, ' . Router::parameters($request)['name'] . "!\n");
    }, name: 'hello');
};
