# `Raphp\Database`

Generated from the code; do not edit by hand ([index](README.md)).

## Database

`final class Raphp\Database\Database` implements `Raphp\Database\Queries`

A database for the master (plan P11.2, D102): every query runs in a pool of database workers (`PdoHandlers`),
so a slow query holds only the worker running it, never the server's event loop.

```php
$notes = $db->query('SELECT id, title FROM notes WHERE owner = ? ORDER BY id', [$userId]);
$count = $db->value('SELECT count(*) FROM notes');
$db->transaction(static function (Transaction $tx) use ($from, $to, $amount): void {
    $tx->execute('UPDATE accounts SET balance = balance - ? WHERE id = ?', [$amount, $from]);
    $tx->execute('UPDATE accounts SET balance = balance + ? WHERE id = ?', [$amount, $to]);
});
```

The queries of a transaction all reach one worker, held by a supervisor lease from `BEGIN` to the end.

### Database::__construct()

```php
public function __construct(
    private readonly Raphp\Supervisor\Supervisor $supervisor,
    private readonly string $pool = 'db',
    private readonly ?float $timeout = 30.0,
)
```

- `@param` string $pool the database workers' name, as declared to the supervisor
- `@param` float|null $timeout seconds a call may take once a worker has it; null: no limit

### Database::worker()

```php
public static function worker(Raphp\Database\DatabaseConfig $config, string $name = 'db'): Raphp\Core\App\AppWorker
```

The pool of database workers for an application, each running `PdoHandlers` on `$config`'s database.
`\Raphp\Core\App\AppBuilder::withDatabase()` declares it from `config/database.php`.

### Database::transaction()

```php
public function transaction(Closure $work): mixed
```

Runs `$work` in a transaction: committed when it returns, rolled back when it throws (the exception goes on).
Every query of `$work` must go through the transaction it is given.

- `@template` T
- `@param` Closure(Transaction): T $work
- `@return` T
- `@throws` DatabaseException when the transaction cannot begin or commit (a retryable failure says so: `DatabaseException::isRetryable()`)

### Database::query()

```php
public function query(string $sql, array $params = []): array
```

- `@param` Parameters $params
- `@return` list<Row>

### Database::first()

```php
public function first(string $sql, array $params = []): ?array
```

- `@param` Parameters $params
- `@return` Row|null

### Database::value()

```php
public function value(string $sql, array $params = []): mixed
```

- `@param` Parameters $params

### Database::execute()

```php
public function execute(string $sql, array $params = []): int
```

- `@param` Parameters $params

## DatabaseConfig

`final readonly class Raphp\Database\DatabaseConfig`

How an application reaches its database (plan P11.2c): read from `config/database.php` by
`\Raphp\Core\App\AppBuilder::withDatabase()`.

```php
return [
    'url' => $env('DATABASE_URL'),        // postgresql://user:password@host:5432/name, or a PDO DSN (pgsql:...)
    'workers' => $env('DB_WORKERS', 2),   // database workers: queries that can run at once
    'timeout' => $env('DB_TIMEOUT', 30),  // seconds a query may take
];
```

In a URL, the user name and the password are percent-encoded; `?host=/run/postgresql` names a socket folder, and
`sslmode`, `connect_timeout` and `application_name` are passed on. A PDO DSN is taken as it is, with `username` and
`password` beside it if it holds none. Nothing of the URL is ever put into an error message: it may hold a password.

### DatabaseConfig::__construct()

```php
public function __construct(
    public string $dsn,
    public ?string $user = NULL,
    public ?string $password = NULL,
    public int $workers = 2,
    public ?float $timeout = 30.0,
)
```

- `@param` int $workers how many database workers, so how many queries can run at once
- `@param` float|null $timeout seconds a query may take; null: no limit

### DatabaseConfig::fromSettings()

```php
public static function fromSettings(Raphp\Core\App\Settings $settings, string $key = 'database'): Raphp\Database\DatabaseConfig
```

Reads `{$key}.url` (with `.username` and `.password` for a DSN), `{$key}.workers` and `{$key}.timeout`.

- `@throws` InvalidConfigException when a value is missing or not valid; the message never holds the URL

## DatabaseException

`final class Raphp\Database\DatabaseException` extends `RuntimeException`

A database error (plan P11.2, D102): what the server refused, with its SQLSTATE (`23505` a unique violation,
`40001` a serialization failure, `08006` a lost connection), or what the database workers could not do.

The message is the server's primary message only. What PostgreSQL adds below it (`DETAIL`, which names the values
of a violated key, `HINT`, `CONTEXT`) is never sent from the worker, and in data errors (SQLSTATE class 22) the
quoted input is masked: a value may be a secret.

Constants:

- `NO_SQLSTATE = ''`: The SQLSTATE of errors that are not the server's (a pool that is not there, a call that timed out).

### DatabaseException::__construct()

```php
public function __construct(
    string $message,
    private readonly string $sqlState = self::NO_SQLSTATE,
    ?Throwable $previous = NULL,
)
```

### DatabaseException::sqlState()

```php
public function sqlState(): string
```

The five-character SQLSTATE, or `''` when the error is not the server's.

### DatabaseException::isRetryable()

```php
public function isRetryable(): bool
```

Whether running the transaction again may succeed: a serialization failure or a deadlock.

## MigrationException

`final class Raphp\Database\MigrationException` extends `RuntimeException`

A mistake in the migrations (plan P11.8), found before the database is changed: a file that is not a migration, a
folder that is not there, a migration to undo with no file or no `-- down` part.

## Migrations

`final class Raphp\Database\Migrations`

Migrations (plan P11.8): the changes to a database's schema, as SQL files run in order and recorded in the database.
`raphp migrate`, `raphp migrate:status` and `raphp migrate:rollback` use it.

A migration is one file in the migrations folder (`database/migrations/` in the template), named so that the order of
the names is the order to run them in (`2026_12_06_093000_create_notes.sql`). It holds the change and what undoes it:

```sql
-- up
CREATE TABLE notes (id bigserial PRIMARY KEY, title text NOT NULL);
CREATE INDEX notes_title ON notes (title);

-- down
DROP TABLE notes;
```

- Each migration runs in a transaction of its own, recorded in the same transaction in the table `raphp_migrations`
  (name, batch, when): it is applied whole or not at all. (So a statement PostgreSQL refuses in a transaction, such
  as `CREATE INDEX CONCURRENTLY`, cannot be in a migration.)
- `self::migrate()` applies every migration not yet recorded, in the order of the names, as one batch;
  `self::rollback()` undoes the last batch, or the last few migrations, newest first.
- Two runs at once, from two machines, wait for each other: the runs hold a PostgreSQL advisory lock.

It connects by itself, once, for the time of the command; the server and its database workers have no part in it.

Constants:

- `TABLE = 'raphp_migrations'`: The table that records the migrations applied.

### Migrations::__construct()

```php
public function __construct(private readonly Closure $connect, public readonly string $directory)
```

- `@param` Closure(): PDO $connect opens the connection, when it is first needed
- `@param` string $directory the folder of the migrations

### Migrations::of()

```php
public static function of(Raphp\Database\DatabaseConfig $config, string $directory): Raphp\Database\Migrations
```

The migrations of `$directory`, on the database `$config` names.

### Migrations::migrate()

```php
public function migrate(?Closure $applied = NULL): array
```

Applies the migrations not yet applied, in the order of their names, as one batch.

- `@param` (Closure(string, float): void)|null $applied told each migration's name, and the seconds it took, once it is applied
- `@return` list<string> the migrations applied, in order; none when the database is up to date
- `@throws` DatabaseException when a migration fails (it is undone; the ones before it stay applied), or the database cannot be reached
- `@throws` MigrationException when a file is not a migration

### Migrations::rollback()

```php
public function rollback(?int $steps = NULL, ?Closure $undone = NULL): array
```

Undoes the last batch, or the last `$steps` migrations, newest first.

- `@param` int|null $steps how many migrations to undo; null: the last batch
- `@param` (Closure(string, float): void)|null $undone told each migration's name, and the seconds it took, once it is undone
- `@return` list<string> the migrations undone, in the order they were undone
- `@throws` DatabaseException when undoing one fails (it stays applied; the ones before it stay undone)
- `@throws` MigrationException when a migration to undo has no file, or no `-- down` part; nothing is undone then

### Migrations::status()

```php
public function status(): array
```

Every migration, of the folder and of the database, in the order of their names.

- `@return` list<array{name: string, batch: ?int, appliedAt: ?string, file: bool}> `batch` and `appliedAt` (UTC, `YYYY-MM-DD HH:MM:SS`) null for one not applied; `file` false for one applied whose file is gone
- `@throws` DatabaseException when the database cannot be reached
- `@throws` MigrationException when the folder cannot be read

### Migrations::parse()

```php
public static function parse(string $file): array
```

The SQL of a migration file: the part after `-- up`, and the part after `-- down` (null when there is none, or
it holds nothing). Before `-- up`, only comments and blank lines.

- `@return` array{string, ?string}
- `@throws` MigrationException when the file cannot be read, has no `-- up` part, or has them out of order

### Migrations::files()

```php
public function files(): array
```

The migration files by name, in the order of the names.

- `@return` array<array-key, string> a name of digits (`10.sql`) is an integer key, as PHP makes it
- `@throws` MigrationException when the folder is not there

## PdoHandlers

`final class Raphp\Database\PdoHandlers`

The database worker's side (plan P11.2, D102): one PDO connection, opened when first needed, and the methods the
master's `Database` calls. The worker runs one call at a time, so its event loop waiting on PDO holds nobody
else: the master and the other workers go on.

- Statements are prepared by the server (no emulation) and kept, up to `self::STATEMENTS`, for the next call
  with the same SQL. Values keep their types (`int`, `bool`, `float`; `numeric` as a string).
- A connection that is lost is opened again, and a call outside a transaction is run once more on it; inside a
  transaction the transaction is lost, and said so (SQLSTATE `08006`).
- Each call says which transaction it belongs to. A call outside any while this connection is still in one (its
  caller went away without a commit or a rollback) rolls that one back first, so nobody inherits it.
- Errors go back as `E_APP_DATABASE` with the SQLSTATE: the server's primary message only (see
  `DatabaseException`).

Constants:

- `STATEMENTS = 128`: How many prepared statements a connection keeps.
- `ERROR = 'E_APP_DATABASE'`: The application error code of database errors.

### PdoHandlers::__construct()

```php
public function __construct(
    private readonly string $dsn,
    private readonly ?string $user = NULL,
    private readonly ?string $password = NULL,
    private readonly array $options = [],
    private readonly ?Closure $connect = NULL,
)
```

- `@param` array<int, mixed> $options PDO attributes added to Raphp's (errors as exceptions, no emulated prepares, values not turned into strings)
- `@param` (Closure(): PDO)|null $connect how to open the connection instead (tests)

### PdoHandlers::register()

```php
public function register(Raphp\Rpc\HandlerRegistry $handlers): void
```

Adds `db.query`, `db.execute`, `db.begin`, `db.commit` and `db.rollback` to a worker's handlers.

## Queries

`interface Raphp\Database\Queries`

What both a `Database` and a `Transaction` answer. Parameters are always bound, never put into the SQL:
`?` placeholders take a list (`[42, 'ada']`), `:name` placeholders a map (`['id' => 42]`). A value is null, a
boolean, an integer, a float or a string. A row is keyed by column name; PHP makes a name of digits (`"1"`) an
integer key.

### Queries::query()

```php
abstract public function query(string $sql, array $params = []): array
```

The rows a query gives, each a map of column to value.

- `@param` Parameters $params
- `@return` list<Row>
- `@throws` DatabaseException

### Queries::first()

```php
abstract public function first(string $sql, array $params = []): ?array
```

The first row, or null when there is none.

- `@param` Parameters $params
- `@return` Row|null
- `@throws` DatabaseException

### Queries::value()

```php
abstract public function value(string $sql, array $params = []): mixed
```

The first column of the first row, or null when there is no row.

- `@param` Parameters $params
- `@throws` DatabaseException

### Queries::execute()

```php
abstract public function execute(string $sql, array $params = []): int
```

Runs a statement that changes rows; returns how many it changed.

- `@param` Parameters $params
- `@throws` DatabaseException

## Transaction

`final class Raphp\Database\Transaction` implements `Raphp\Database\Queries`

The queries of one transaction, given to the closure of `Database::transaction()`: they all reach the worker
the transaction holds. It ends when the closure does; using it after that fails.

### Transaction::query()

```php
public function query(string $sql, array $params = []): array
```

- `@param` Parameters $params
- `@return` list<Row>

### Transaction::first()

```php
public function first(string $sql, array $params = []): ?array
```

- `@param` Parameters $params
- `@return` Row|null

### Transaction::value()

```php
public function value(string $sql, array $params = []): mixed
```

- `@param` Parameters $params

### Transaction::execute()

```php
public function execute(string $sql, array $params = []): int
```

- `@param` Parameters $params
