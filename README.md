# Finance Module

Double-entry finance management built on Laravel. "Finance Module" is a working name; the product will be renamed later.

The code is a fork of [Firefly III](https://github.com/firefly-iii/firefly-iii) (upstream commit `498b66c`, version 6.7.x) with its branding and links to upstream services removed. The architecture, database schema and screens are unchanged so far. See [NOTICE.md](NOTICE.md) for attribution and [docs/FORK.md](docs/FORK.md) for how the fork was assembled.

## Requirements

- PHP 8.5 with the `bcmath`, `curl`, `fileinfo`, `iconv`, `intl`, `mbstring`, `openssl`, `pdo` and `xml` extensions (see `composer.json` for the full list)
- Composer 2
- MySQL / MariaDB, PostgreSQL or SQLite
- Node.js and npm, only to rebuild the frontend assets in `resources/assets/v3`

## Install

```bash
composer install --no-dev
cp .env.example .env          # then set APP_URL and the DB_* values
# set APP_KEY to "base64:" + 32 random bytes in base64; `key:generate` cannot boot without one
php artisan firefly-iii:upgrade-database
php artisan firefly-iii:json-translations   # writes public/v3/i18n/*.json for the frontend
npm ci && npm run build --workspace=resources/assets/v3
```

For a quick local run, set `DB_CONNECTION=sqlite`, remove the other `DB_*` lines, create an empty `storage/database/database.sqlite`, and start `php artisan serve`.

Point the web server's document root at `public/`. `nginx_app.conf` and `public/.htaccess` hold working examples.

Schedule `php artisan firefly-iii:cron` once a day for recurring transactions, bill reminders and auto-budgets.

Keep real credentials out of git. Local secrets go in `secrets/` or `.env`, both ignored. Run the checklist in `.claude/skills/secrets-check/SKILL.md` before every push.

## Configuration that differs from Firefly III

| Variable | Default | Purpose |
| --- | --- | --- |
| `CER_DOWNLOAD_URL` | empty | Source for downloaded exchange rates. Left empty, no rates are downloaded |
| `SENTRY_LARAVEL_DSN` | empty | Error reporting target. Upstream hard-coded its own Sentry project |
| `UPDATE_ENDPOINT` | empty | Unused; the version check reads this repository's GitHub releases |
| `COOKIE_NAME` | `finance_module_session` | Session cookie name |

Internal identifiers still carry the upstream name: the `FireflyIII\` PHP namespace, the `firefly-iii:*` console commands and `config/firefly.php`. They change together with the final product name.

## Documentation

- `firefly-iii-research/` holds the code study of the upstream architecture: ledger, accounts, API, webhooks, rules, security and operations.
- `docs/FORK.md` describes the import order and the licence obligations.

## Licence

GNU Affero General Public License v3.0 or later, the same as Firefly III. See [LICENSE](LICENSE). Each source file keeps its original copyright header. If you run a modified version for users over a network, you must offer them its source code (AGPL section 13).
