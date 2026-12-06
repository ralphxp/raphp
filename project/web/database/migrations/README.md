# Migrations

One `.sql` file a change, named so that their order is the order to run them in
(`2026_12_06_093000_create_notes.sql`):

```sql
-- up
CREATE TABLE notes (id bigserial PRIMARY KEY, title text NOT NULL);

-- down
DROP TABLE notes;
```

    vendor/bin/raphp migrate              # apply the ones not yet applied
    vendor/bin/raphp migrate:status
    vendor/bin/raphp migrate:rollback     # undo the last batch (--steps=N: the last N)

Each runs in a transaction of its own. The folder is the setting `database.migrations` (`DB_MIGRATIONS` in `.env`).
Guide: [Migrations](https://github.com/ralphxp/raphp/blob/master/docs/guide/migrations.md).
