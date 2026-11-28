# Finance Module: fork plan

## Requirement

Build the Finance Module from the Firefly III source code instead of writing it from scratch.

- Start from the upstream Firefly III repository (`firefly-iii/firefly-iii`, `main` at commit `498b66c`, 27 Nov 2026).
- Keep the code and the current design. Change only what the rebrand or our module needs.
- Remove the Firefly III trademark: product name, logos, icons, links to firefly-iii.org, donation and sponsor pages, and calls to Firefly-hosted services.
- Use the working name **Finance Module** for now. The final product name comes later.
- Bring the code in as vertical slices (one business domain per commit, from data model to screen) instead of one bulk import, and push each step to GitHub.

## What stays, and why

Firefly III is licensed under the GNU Affero General Public License v3 (AGPL-3.0). The fork keeps:

- `LICENSE` and `COPYING` (the AGPL text).
- The copyright header at the top of every source file (`Copyright (c) … james@firefly-iii.org`, `This file is part of Firefly III`). The licence does not allow removing these notices; they are attribution, not branding.
- A `NOTICE.md` that says the Finance Module is a modified version of Firefly III, with the date the changes started.
- The source-code link in the running app, because AGPL section 13 requires network users to be offered the source.

The PHP namespace `FireflyIII\`, the `firefly-iii:*` console commands and the `config/firefly.php` key are internal code identifiers. They stay for now and are renamed later, together with the final product name.

## Import order

| Step | Slice | Contents |
| --- | --- | --- |
| 1 | Foundation | Laravel skeleton, bootstrap, config, public entry point, storage layout, licence, notice |
| 2 | Database schema | Migrations, seeders, factories |
| 3 | Core services | Providers, middleware, support helpers, exceptions, shared enums |
| 4 | Identity and security | Users, administrations, roles, login, MFA, profile, admin, notifications |
| 5 | Currencies | Currencies and exchange rates |
| 6 | Accounts | Accounts, account types, object groups, attachments, notes, locations |
| 7 | Ledger | Transaction groups, journals, transactions, links, reconciliation |
| 8 | Classification | Budgets, categories, tags |
| 9 | Planning | Bills (subscriptions), piggy banks, recurring transactions |
| 10 | Automation | Rules engine, search, cron jobs |
| 11 | Webhooks | Webhook models, delivery, API |
| 12 | Reporting | Reports, charts, insight and summary API, export |
| 13 | Frontend | Layouts, shared views, Vite build, legacy scripts, translations |
| 14 | Routes and tests | Web, API and console routes; test suite; tooling |
| 15+ | Rebrand | Name, logos, links, upstream services, readme |

Each slice brings that domain's models, repositories, factories, services, controllers, requests, transformers, views and tests together. The application only boots once step 14 lands, because the route files and service providers reference every domain.
