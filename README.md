# Eòlas

Eòlas is the Phase 1 foundation of Riviera Insurance Group's insurance operating platform. It is a Laravel application using Blade, CSS and JavaScript. React, Vue and Inertia are not used.

Local development runs on this machine and stores data in the dedicated MySQL database named in `.env`. UAT and production use separate environment files and separate databases. Copy `.env.uat.example` or `.env.production.example` outside source control and fill in the secrets there. Do not put credentials in PHP files, and do not run `migrate:fresh` against a shared database.

## Run locally

```bash
composer install
cp .env.example .env
php artisan key:generate
php artisan migrate
npm install
npm run build
php artisan serve
```

`php artisan db:seed` loads fictitious demonstration records only when `APP_ENV` is `local` or `testing`. It does not run for UAT or production.

The queue connection is `sync` locally, so activity is recorded in the request. UAT and production use the database queue. Run `php artisan queue:work` there, and schedule `php artisan schedule:run` for the daily renewal horizon.

Demonstration staff use `@eolas.test` addresses. Those accounts can sign in only while the application environment is local or testing, and the sign-in page does not show their passwords. Replace them before any public address uses this database.

| Email | Role | Brands |
| --- | --- | --- |
| alex.morgan@eolas.test | Super Administrator | All |
| rita.shaw@eolas.test | Group Administrator | Riviera Insurance, All Sport Insurance |
| jordan.lee@eolas.test | Branch Manager | Riviera Insurance |
| sam.patel@eolas.test | Sales Agent | Riviera Insurance |
| casey.brooks@eolas.test | Renewals Agent | All Sport Insurance |
| priya.nair@eolas.test | Read Only | Riviera Insurance |

The seeded customers, quotations and policies are demonstration records. No insurer, Open GI, email or telephony provider is contacted.

## Roadmap

Later commercial work is recorded in [docs/development-roadmap.md](docs/development-roadmap.md). The Commercial Rules Engine stage is closed. Those later items are not implemented.

## Tests

Automated tests use an in-memory SQLite database. They do not connect to MySQL.

```bash
php artisan test
```
