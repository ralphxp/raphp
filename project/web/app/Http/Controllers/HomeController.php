<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use Raphp\Core\App\Settings;
use Raphp\Http\Server\Request;
use Raphp\Http\Server\Response;
use Raphp\View\Views;

/**
 * Made once by the container, which gives it the settings and the views (`resources/views/`, compiled when the
 * application starts); shared by every request, so it keeps no request's state.
 */
final readonly class HomeController
{
    public function __construct(private Settings $settings, private Views $views) {}

    public function index(Request $request): Response
    {
        $name = $this->settings->get('app.name');

        return $this->views->response('home', ['name' => \is_string($name) ? $name : 'Raphp']);
    }
}
