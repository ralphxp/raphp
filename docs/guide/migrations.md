# Migrations

A migration is a change to the database's schema, kept as an SQL file beside your code. `raphp migrate` applies the
ones the database has not had yet, in order; `raphp migrate:rollback` undoes them. The database records which ones it
has, so every copy of the application (yours, a colleague's, production) can be brought to the same schema.

Migrations need the database turned on ([Databases](databases.md)).

## Writing one

Each migration is one `.sql` file in `database/migrations/`. Its name sets its place in the order: names are sorted as
text, so start them with the date and time.

```
database/migrations/
    2026_12_06_093000_create_notes.sql
    2026_12_06_101500_add_done_to_notes.sql
```

A file holds the change after a line `-- up`, and what undoes it after a line `-- down`:

```sql
-- up
CREATE TABLE notes (
    id bigserial PRIMARY KEY,
    title text NOT NULL,
    created_at timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX notes_created_at ON notes (created_at);

-- down
DROP TABLE notes;
```

- A part may hold several statements.
- Before `-- up` there may be only comments and blank lines.
- A `-- down` part is optional, but a migration without one cannot be rolled back.
- The markers are lines of their own, in any case. A `-- down` that ends a line of SQL is just a comment.

## Applying them

```
$ vendor/bin/raphp migrate
applied 2026_12_06_093000_create_notes (8.2 ms)
applied 2026_12_06_101500_add_done_to_notes (3.1 ms)
```

- **Each migration runs in a transaction of its own.** PostgreSQL changes its schema in transactions too, so a
  migration that fails leaves nothing half done. It is undone and reported, and the ones after it are not run:

  ```
  raphp migrate: 2026_12_06_101500_add_done_to_notes: column "done" of relation "notes" already exists
  ```

  The ones before it stay applied. Fix the file and run `raphp migrate` again.

  A statement that PostgreSQL refuses inside a transaction (`CREATE INDEX CONCURRENTLY`, `VACUUM`) cannot be in a
  migration.
- **A run is a batch.** The migrations one `raphp migrate` applies get the same batch number, which `migrate:rollback`
  uses.
- **Two runs at once wait for each other**, for example two machines deploying the same release. Each run holds a
  PostgreSQL advisory lock.
- **A migration added later than another that is already applied is still applied.** This happens when two branches
  are merged. Only the names on record count, not the order they were added in.

The record is the table `raphp_migrations` (`name`, `batch`, `applied_at`), made on the first run.

## Seeing where you are

```
$ vendor/bin/raphp migrate:status
MIGRATION                            BATCH  APPLIED (UTC)
2026_12_06_093000_create_notes       1      2026-12-06 09:30:12
2026_12_06_101500_add_done_to_notes  2      2026-12-06 10:15:40
2026_12_07_080000_create_tags               pending
```

A migration that is on record but whose file has gone is marked `its file is gone`. `--json` gives a list of
`{name, batch, appliedAt, file}`.

## Rolling back

```
$ vendor/bin/raphp migrate:rollback
rolled back 2026_12_06_101500_add_done_to_notes (2.4 ms)
```

- With no option, it undoes the last batch, newest first.
- `--steps=N` undoes the last N migrations instead, across batches.
- **Every migration to undo is checked first.** If one has no `-- down` part, or its file is gone, nothing is undone:

  ```
  raphp migrate:rollback: 2026_12_06_093000_create_notes has no "-- down" part, so it cannot be undone: nothing was rolled back
  ```

## The folder

The setting `database.migrations` (`DB_MIGRATIONS` in `.env`) names the folder, relative to the application or
absolute. The default is `database/migrations`.

## How it connects

`raphp migrate` connects to the database itself, with the same settings as the application, and only for the time of
the command. It needs no running server, and does not use the database workers. That is also why it can run several
statements in one part: a worker's queries are prepared, one statement each.

If the connection fails, the error never shows the URL or the password.

## See also

- [Databases](databases.md): turning the database on, queries, transactions.
- [`Migrations`](../api/Database.md#migrations) in the API reference.
