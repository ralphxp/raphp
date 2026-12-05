<?php

declare(strict_types=1);

/** @var Closure(string, mixed=): mixed $env */
return [
    'name' => $env('APP_NAME', 'nameless'),
    'debug' => $env('APP_DEBUG', false),
    'listen' => '127.0.0.1:0',
];
