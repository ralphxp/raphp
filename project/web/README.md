# A Raphp web application

    composer install
    vendor/bin/raphp serve          # http://127.0.0.1:8080 (APP_LISTEN in .env, or --listen=HOST:PORT)
    vendor/bin/raphp routes         # the routes; raphp config: the settings, secrets masked
    vendor/bin/raphp migrate        # once ->withDatabase() is on: database/migrations/*.sql
    vendor/bin/raphp help

- `bootstrap/app.php`: the application (routes, workers, services, commands).
- `routes/web.php`: the routes.
- `config/*.php`: the settings; `.env` holds this machine's values and is not committed.
- `app/`: your code, autoloaded as `App\`.

The guide: [First application](https://github.com/ralphxp/raphp/blob/master/docs/guide/first-application.md).
