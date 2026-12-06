<?php

/**
 * The database, used once `bootstrap/app.php` calls `->withDatabase()`: queries run in a pool of database workers, and
 * `Raphp\Database\Database` is in the container. Read as `$settings->get('database.url')`.
 * `raphp migrate` applies the migrations of `database/migrations/`.
 */

declare(strict_types=1);

/** @var Closure(string, mixed=): mixed $env */
return [
    // postgresql://user:password@host:5432/name (the user name and the password percent-encoded), or a PDO DSN
    'url' => $env('DATABASE_URL'),
    // how many database workers, so how many queries can run at once
    'workers' => $env('DB_WORKERS', 2),
    // seconds a query may take
    'timeout' => $env('DB_TIMEOUT', 30),
    // the folder of the migrations (raphp migrate), relative to the application or absolute
    'migrations' => $env('DB_MIGRATIONS', 'database/migrations'),
];
