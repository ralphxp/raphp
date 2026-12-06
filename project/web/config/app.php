<?php

/**
 * The application's settings, read as `$settings->get('app.name')`. `$env('KEY', default)` reads the environment,
 * then `.env`; the words true, false and null become those values.
 */

declare(strict_types=1);

/** @var Closure(string, mixed=): mixed $env */
return [
    'name' => $env('APP_NAME', 'Raphp'),
    'debug' => $env('APP_DEBUG', false),
    'listen' => $env('APP_LISTEN', '127.0.0.1:8080'),
    // the folder of the views, relative to the application or absolute; read once, when the application starts
    'views' => $env('APP_VIEWS', 'resources/views'),
    // a token Prometheus sends (Authorization: Bearer ...) to read /metrics from another machine; none: this machine only
    'metrics_token' => $env('METRICS_TOKEN'),
];
