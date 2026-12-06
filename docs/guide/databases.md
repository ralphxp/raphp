# Databases

Raphp talks to PostgreSQL through a pool of **database workers** (D102). The master, which runs the HTTP server, never
calls PDO itself: a PDO query blocks the whole process until the database answers, and in the master that would stop
every other request. Each database worker holds one connection and runs one query at a time. The master hands it the
SQL and waits for the answer the way it waits for any worker, so the server goes on serving while a query runs.

## Turning it on

In an application made from the template, call `withDatabase()` in `bootstrap/app.php`:

```php
return App::configure(dirname(__DIR__))
    ->withRoutes('routes/web.php')
    ->withDatabase()
    ->create();
```

and give the database in `.env`:

```sh
DATABASE_URL=postgresql://app:secret@127.0.0.1:5432/app
```

`config/database.php` (in the template) reads it:

```php
return [
    'url' => $env('DATABASE_URL'),       // postgresql://user:password@host:5432/name, or a PDO DSN
    'workers' => $env('DB_WORKERS', 2),  // how many queries can run at once
    'timeout' => $env('DB_TIMEOUT', 30), // seconds a query may take (null: no limit)
    'migrations' => $env('DB_MIGRATIONS', 'database/migrations'), // raphp migrate's folder
];
```

- **The URL.** `postgresql://` or `postgres://`. Percent-encode a user name or password that holds `@`, `:`, `/` or `%`.
  `?host=/run/postgresql` connects through the socket in that folder. `sslmode`, `connect_timeout` and
  `application_name` are passed on; any other parameter is refused.
- **A PDO DSN instead.** `pgsql:host=...;dbname=...` is taken as it is. Put the credentials in `username` and
  `password` beside it.
- **Mistakes stop the start.** A missing or malformed URL stops `raphp serve` with `Invalid configuration
  (database.url)` before anything listens. The message never repeats the URL, because it may hold a password.

`withDatabase()` declares a worker pool named `db` (`withDatabase('store')` names it otherwise) and puts a
`Raphp\Database\Database` in the container. Your routes, controllers and services ask for it by type. A worker opens
its connection on its first query, so the workers start even while the database is down.

The schema comes from migrations, SQL files that `raphp migrate` applies ([Migrations](migrations.md)).

PHP needs the `pdo_pgsql` extension. The managed PHP inside single executables does not have it yet (3bl), so a
database application runs from source or as a phar for now ([Deployment](deployment.md)).

## Queries

```php
use Raphp\Database\Database;

return static function (Routes $routes, Database $db): void {
    $routes->get('/notes', static function () use ($db): Response {
        $notes = $db->query('SELECT id, title FROM notes WHERE owner = ? ORDER BY id', [42]);

        return new Response(HttpStatus::OK, ['content-type' => 'application/json'], json_encode($notes, JSON_THROW_ON_ERROR));
    });
};
```

| Method | Gives |
|---|---|
| `query($sql, $params)` | every row, each an array keyed by column name |
| `first($sql, $params)` | the first row, or `null` |
| `value($sql, $params)` | the first column of the first row, or `null` |
| `execute($sql, $params)` | how many rows an `INSERT`, `UPDATE` or `DELETE` changed |

- **Parameters are always bound, never pasted into the SQL.** `?` placeholders take a list (`[42, 'ada']`); `:name`
  placeholders take a map (`['id' => 42]`). A value is `null`, a boolean, an integer, a float or a string. Anything
  else throws `InvalidArgumentException` before the query is sent.
- **Types come back as PHP types.** An `integer` column comes back as an `int`, `boolean` as a `bool`, `float8` as a
  `float`. `numeric` comes back as a string, so that no digit is lost.
- **`RETURNING` works with `value()`.** `$db->value('INSERT INTO notes (title) VALUES (?) RETURNING id', [$title])`
  gives the new id.
- **Statements are prepared once.** Each worker keeps up to 128 prepared statements, so the same SQL is not parsed
  again.

## Transactions

```php
$db->transaction(static function (Transaction $tx) use ($from, $to, $amount): void {
    $tx->execute('UPDATE accounts SET balance = balance - ? WHERE id = ?', [$amount, $from]);
    $tx->execute('UPDATE accounts SET balance = balance + ? WHERE id = ?', [$amount, $to]);
});
```

- **One worker holds the transaction.** It is held from `BEGIN` to the end (a supervisor lease), and no other request's
  query reaches it meanwhile.
- **It commits or rolls back by itself.** It commits when the closure returns, and the closure's return value is
  `transaction()`'s. It rolls back when the closure throws, and the exception goes on.
- **Use `$tx` inside, not `$db`.** A query on `$db` inside the closure runs outside the transaction, on another
  worker. Once the transaction has ended, `$tx` refuses queries.
- **Keep transactions short.** A transaction holds one of the workers for as long as it lasts. With `workers` set to
  2, two long transactions leave no worker for anything else.
- **A dropped transaction is cleaned up.** If a transaction is left open (its caller went away between `BEGIN` and
  the end), the worker rolls it back before its next query.

## Errors

Every failure is a `Raphp\Database\DatabaseException`:

```php
try {
    $db->execute('INSERT INTO users (email) VALUES (?)', [$email]);
} catch (DatabaseException $e) {
    if ($e->sqlState() === '23505') { // unique_violation
        return $this->alreadyRegistered();
    }
    throw $e;
}
```

- **`sqlState()` is PostgreSQL's five-character code.** For example `23505` (a unique violation), `23514` (a failed
  `CHECK`), `42P01` (no such table) or `08006` (the connection was lost). It is `''` when the database workers could
  not answer at all: they are stopped, or the call timed out.
- **`isRetryable()` says whether running the transaction again may succeed.** That is true for a serialization failure
  (`40001`) and a deadlock (`40P01`).
- **The message never holds your data.** It is the server's first line only. PostgreSQL's `DETAIL` line (which names
  the values of a violated key), its `HINT` and its `CONTEXT` stay in the worker. In data errors (`22…`, such as
  `invalid input syntax for type integer`) the quoted input is masked as `"…"`.

## Lost connections

If the server restarts or the connection drops, the worker opens a new connection on its next query.

- **Outside a transaction, nothing is lost.** The query that found the connection gone runs again once on the new
  connection, and the caller sees no error.
- **Inside a transaction, the loss is reported.** The transaction cannot be continued on a new connection, so its
  next query fails with `08006`. Run the transaction again.

## What it costs

A query adds one message to a worker and one back, over a local socket, to the query's own time. The read-only
benchmark (plan P11.3) measures what that costs. In exchange, a slow query holds one database worker, never the server. While a one-second query runs,
other requests are answered at once (`php/tests/Database/DatabaseTest.php` measures it), as long as a worker is free.
Choose `workers` for how many queries you expect at once, and keep it below PostgreSQL's `max_connections` across all
your processes.
