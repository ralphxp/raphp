<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use Raphp\Core\App\Settings;
use Raphp\Http\Server\Request;
use Raphp\Http\Server\Response;

/** Made once by the container, which gives it the settings; shared by every request, so it keeps no request's state. */
final readonly class HomeController
{
    public function __construct(private Settings $settings) {}

    public function index(Request $request): Response
    {
        $name = $this->settings->get('app.name');
        $name = htmlspecialchars(\is_string($name) ? $name : 'Raphp', ENT_QUOTES);

        return new Response(
            headers: ['content-type' => 'text/html; charset=utf-8'],
            body: "<!doctype html>\n<title>{$name}</title>\n<h1>{$name}</h1>\n<p>Edit <code>routes/web.php</code> to begin.</p>\n",
        );
    }
}
