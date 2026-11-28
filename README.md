# FinSphere

FinSphere is double-entry finance management built on Laravel: accounts, a split-capable ledger, budgets, recurring transactions, rules, webhooks, reports and a REST API (`/api/v1`). Licence and attribution are in [NOTICE.md](NOTICE.md).

## Requirements

- PHP 8.5 with the `bcmath`, `curl`, `fileinfo`, `iconv`, `intl`, `mbstring`, `openssl`, `pdo` and `xml` extensions (see `composer.json` for the full list)
- Composer 2
- MySQL / MariaDB, PostgreSQL or SQLite
- Node.js and npm, to build the frontend assets in `resources/assets/v3`

## Install

```bash
composer install --no-dev
cp .env.example .env          # then set APP_URL and the DB_* values
# set APP_KEY to "base64:" + 32 random bytes in base64; `key:generate` cannot boot without one
php artisan finsphere:upgrade-database
php artisan finsphere:json-translations   # writes public/v3/i18n/*.json for the frontend
npm ci && npm run build --workspace=resources/assets/v3
```

For a quick local run, set `DB_CONNECTION=sqlite`, remove the other `DB_*` lines, create an empty `storage/database/database.sqlite`, and start `php artisan serve`.

Point the web server's document root at `public/`. `nginx_app.conf` and `public/.htaccess` hold working examples.

Schedule `php artisan finsphere:cron` once a day for recurring transactions, bill reminders and auto-budgets.

Keep real credentials out of git. Local secrets go in `secrets/` or `.env`, both ignored. Run the checklist in `.claude/skills/secrets-check/SKILL.md` before every push.

## Configuration

| Variable | Default | Purpose |
| --- | --- | --- |
| `CER_DOWNLOAD_URL` | empty | Source for downloaded exchange rates. Left empty, no rates are downloaded |
| `SENTRY_LARAVEL_DSN` | empty | Error reporting target; nothing is sent while empty |
| `UPDATE_ENDPOINT` | empty | Unused; the version check reads this repository's GitHub releases |
| `COOKIE_NAME` | `finsphere_session` | Session cookie name |

## Tests

```bash
vendor/bin/phpunit
```

Tests run on an in-memory SQLite database. 56 API integration tests currently fail because they authenticate with the web guard instead of the Passport `api` guard.

## Licence

GNU Affero General Public License v3.0 or later. See [LICENSE](LICENSE) and [NOTICE.md](NOTICE.md). Each source file keeps its original copyright header. If you run a modified version for users over a network, you must offer them its source code (AGPL section 13).
