<?php

declare(strict_types=1);

/** @var Closure(string, mixed=): mixed $env */
return [
    'name' => 'web-app',
    'listen' => $env('APP_LISTEN', '127.0.0.1:8080'),
    'key' => $env('APP_KEY'),
];
