# MOSH ERP Laravel backend

Start with SETUP.md. API_DOCUMENTATION.md describes every route and its frontend action.

This project starts from RonasIT/laravel-empty-project; see UPSTREAM.md for the pinned revision. It uses Laravel 13, PHP 8.5, standard cookie sessions, SQLite by default, Eloquent models and migrations. Business rules sit beside the controllers in app/Support. No JWT, repository, frontend framework or third-party permission package is needed.

The original Vanilla frontend is delivered separately. Its sole backend URL setting is config.js.

## API tests

The HR workflow suite uses a dedicated MySQL database named `mosherptest` and a MySQL user with the same name and permissions limited to that database. The suite recreates its tables.

Create a local `.env.testing` from `.env.testing.example`, fill in the test connection and generate its key with `php artisan key:generate --env=testing`. Run the HR workflow suite with `php vendor/bin/phpunit -c phpunit.mysql.xml`.

The remaining API tests use their existing `phpunit.xml` configuration. Tests use fake mail.
