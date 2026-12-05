<?php

declare(strict_types=1);

use Psr\Log\LoggerInterface;
use Raphp\Auth\WorkerPasswordHasher;
use Raphp\Examples\WebApp\Notes;
use Raphp\Examples\WebApp\Site;
use Raphp\Examples\WebApp\Users;
use Raphp\Http\HttpServer;
use Raphp\Http\Routes;
use Raphp\Http\UrlSigner;
use Raphp\Supervisor\Supervisor;
use Raphp\View\Views;

// The site's routes; its parts come from the container (the signer is made in bootstrap/app.php, the views are
// resources/views/, compiled at start).
return static function (Routes $routes, HttpServer $server, Supervisor $supervisor, UrlSigner $signer, Views $views, LoggerInterface $logger): void {
    (new Site(new Users(), new Notes(), new WorkerPasswordHasher($supervisor, 'passwords'), $signer, $server->urls(signer: $signer), $views, $logger))
        ->routes($routes);
};
