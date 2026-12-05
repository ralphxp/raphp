<?php

// The routes of the template database test (P11.2c): copied over the template's routes/web.php.

declare(strict_types=1);

use Raphp\Database\Database;
use Raphp\Database\DatabaseException;
use Raphp\Http\HttpStatus;
use Raphp\Http\Routes;
use Raphp\Http\Server\Request;
use Raphp\Http\Server\Response;

return static function (Routes $routes, Database $db): void {
    $json = static fn(int $status, mixed $value): Response => new Response($status, ['content-type' => 'application/json'], json_encode($value, JSON_THROW_ON_ERROR));

    $routes->post('/notes', static function (Request $request) use ($db, $json): Response {
        try {
            return $json(HttpStatus::CREATED, ['id' => $db->value('INSERT INTO notes (title) VALUES (?) RETURNING id', [$request->getBody()->buffer()])]);
        } catch (DatabaseException $e) {
            return $json(HttpStatus::BAD_REQUEST, ['error' => $e->getMessage(), 'sqlstate' => $e->sqlState()]);
        }
    });
    $routes->get('/notes', static fn(): Response => $json(HttpStatus::OK, $db->query('SELECT id, title FROM notes ORDER BY id')));
    $routes->get('/slow', static fn(): Response => new Response(body: (string) json_encode($db->value('SELECT 1 FROM pg_sleep(1)'))));
};
