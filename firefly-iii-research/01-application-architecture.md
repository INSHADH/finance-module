# Firefly III: Application Architecture

> Research input for the Finance Module design.
> Source: shallow clone of `firefly-iii/firefly-iii` at commit `e1a90bf` (14 Nov 2026), app version **6.7.9** (`config/firefly.php`).
> All paths are relative to the repo root. Statements are based on code I read directly. Where something is an inference, the text says so.

---

## Executive summary

Firefly III is a **monolithic Laravel 13 / PHP 8.5 application**. One codebase serves both a server-rendered web UI and a JSON:API-style REST API (`/api/v1`). Its layering is conventional and easy to follow:

**Route → Middleware (auth, `Binder`) → Controller → FormRequest (validation + data normalisation) → Repository (interface) → Factory / Internal Service → Eloquent Model → Domain Event → Listeners (rules, webhooks, balances, statistics)**

Reads go through a large custom query builder (`GroupCollector`), then batch "Enrichments", then Fractal "Transformers".

What it does well:
- Strict money handling: string amounts, `bcmath` with `bcscale(12)`, and `decimal(32,12)` columns.
- A clean double-entry core (group → journal → two transactions).
- Repository interfaces bound in the container.
- Rich domain events that carry explicit flags.
- An unusually thorough set of **self-healing console commands** (`upgrade:*`, `correction:*`, `firefly-iii:report-integrity`) that run on every update.

Main weaknesses:
- **No database transactions.** Multi-row writes are undone by hand with compensating deletes.
- Heavy **service-locator style** (`app(...)`: about 1,100 call sites) and implicit `auth()` coupling inside repositories, helpers and listeners.
- "God" helpers (`Steam`, `Navigation`, `GroupCollector`).
- Pagination done in PHP memory.
- Listeners marked `ShouldQueue` that only behave correctly on the default **sync** queue.
- Very thin automated tests (46 test files for about 1,200 app classes). CI runs static analysis but not tests.

The frontend just migrated from Twig to Blade with a new "v3" Alpine.js/AdminLTE 4 layout (Sept 2026). About 50 Blade views still load legacy jQuery scripts from `public/v1`.

**Lessons for us:**
- Copy the domain model shape, the event + flags design, the repository/factory split, and the upgrade/correction/integrity command suite.
- Do differently: wrap every write in a DB transaction, use constructor injection with an explicit tenant context, paginate in SQL, use real async jobs that carry their own context, and make tests a release gate.

---

## 1. Tech stack and versions

### 1.1 Backend (`composer.json`)

| Concern | Choice | Notes |
|---|---|---|
| Language | PHP `>=8.5` (platform pinned to 8.5) | Uses 8.4/8.5 features such as asymmetric visibility (`public protected(set)` in `app/Http/Controllers/Controller.php`) and the `#[Override]` / `#[Deprecated]` attributes |
| Framework | `laravel/framework ^13` | New-style `bootstrap/app.php` (`Application::configure()->withRouting()->withMiddleware()->withEvents()`) |
| API auth | `laravel/passport ^13` | `api` guard uses driver `passport` (`config/auth.php`). The web UI gets an API cookie through `CreateFreshApiToken` in the `web` middleware group |
| MFA | `pragmarx/google2fa`, `jc5/google2fa-laravel`, `jc5/recovery` | `MFAMiddleware` is in the `user-full-auth` group |
| API serialization | `league/fractal 0.*` with `JsonApiSerializer` | Responses use `application/vnd.api+json` |
| Money maths | `ext-bcmath` (required) | `bcscale(12)` is set globally in `bootstrap/app.php`. About 600 `bcadd/bcsub/bcmul/bcdiv/bccomp` calls in `app/` |
| Safety | `thecodingmachine/safe` | Exception-throwing wrappers for PHP built-ins (`use function Safe\json_encode`) |
| Other | `league/csv`, `league/commonmark`, `spatie/period`, `symfony/expression-language` (rule "expression engine"), `gdbots/query-parser` (search), `predis/predis`, Slack/Pushover/Mailgun/MailerSend channels | |
| Dev/QA | `phpunit ^13`, `larastan ^3`, `phpstan ^2` (+ strict, deprecation, ergebnis, safe rules), `rector`, `carthage-software/mago`, `magentron/laravel-blade-lint`, `fruitcake/laravel-debugbar`, `barryvdh/laravel-ide-helper`, `mockery` | See section 8 |

Odd detail: `composer.json` autoloads `"Domain\\": "domain/"`, but no `domain/` directory exists. `bootstrap/app.php` also has a commented-out `withEvents(discover: [__DIR__.'/../app/Domain/Orders/Listeners'])`. This *suggests* a planned move toward domain-oriented modules that has not started yet (inference).

### 1.2 Frontend

| Generation | Location | Tech | Status |
|---|---|---|---|
| **v1 (legacy JS)** | `public/v1/js/ff/**`, `public/v1/js/lib/**` (pre-built, committed) | jQuery-era scripts, Chart.js 2 bundle, moment, accounting.js | Still loaded with `<script src="v1/js/...">` from **50** Blade views (e.g. `resources/views/accounts/show.blade.php`, `resources/views/accounts/reconcile/index.blade.php`) and from the main layout `resources/views/layout/v3/session.blade.php` |
| **v2 (Vue)** | removed | — | No longer in the tree. `changelog.md` 6.7.x says "References to layout `v2` will no longer break Firefly III" |
| **v3 (current)** | `resources/assets/v3/` (npm workspace), Blade views in `resources/views/**` | Alpine.js (`@alpinejs/csp`, CSP-safe build), AdminLTE 4, Bootstrap 5, Bootstrap Icons, Chart.js 4, i18next, date-fns, Leaflet, FullCalendar, Shepherd; built with **Vite 8** + `laravel-vite-plugin` + `vite-plugin-manifest-sri` (subresource integrity), Sass, Tailwind 4 (dev dep) | **119** Blade views use `@vite([...])`. Per-page entry points are listed in `resources/assets/v3/vite.config.js` (e.g. `js/pages/transactions/create.js`) and output to `public/build` |

Templating: `changelog.md` v6.7.1 (2026-09-15) says "Switched from Twig template engine to Blade". There are 0 `.twig` files and 360 `.blade.php` files now. Reusable view pieces are Laravel Blade components in `app/View/Components/**` (Dashboard, Elements, Form, Lists, Transaction …) with templates in `resources/views/components/**`.

**Hybrid UI pattern.** Some web controllers only render a shell page. The Alpine.js page then talks to the **public REST API**. For example, `resources/views/transactions/create.blade.php` mounts `x-data="create"` and loads `js/pages/transactions/create.js`, which posts to `/api/v1/transactions` (`resources/assets/v3/js/api/model/transaction/post.js`). The axios instance uses `withCredentials: true` (`resources/assets/v3/js/boot/axios.js`), so the Passport `laravel_token` cookie authenticates the call. Other pages, such as categories, still use classic form POSTs to web controllers. The result is **two write paths** into the same repositories.

---

## 2. Directory layering and responsibilities

`app/` holds about 1,218 PHP files. Counts per top-level folder: Api 228, Http 184, Support 150, Console 88, Repositories 69, Events 50, Models 50, TransactionRules 38, Listeners 38, View 38, Rules 34, Services 32, Notifications 32, Transformers 26, Generator 24, Helpers 22, Providers 22, Handlers 21, Factory 18, Validation 14, Enums 11, Jobs 7.

### 2.1 Layer diagram

```mermaid
flowchart TD
    subgraph Entry["Entry points"]
        WEB["routes/web.php<br/>app/Http/Controllers/** (127 files)<br/>Blade views + Alpine v3"]
        API["routes/api.php<br/>app/Api/V1/Controllers/** (142 files)<br/>JSON:API via Fractal"]
        CLI["routes/console.php + app/Console/Commands/**<br/>upgrade / correction / integrity / cron"]
        CRONHTTP["GET /api/v1/cron/{cliToken}"]
    end

    MW["Middleware (bootstrap/app.php)<br/>auth:api / user-full-auth / MFA / Range<br/>Binder -> Model::routeBinder() (config/bindables.php)"]

    REQ["FormRequests<br/>app/Http/Requests, app/Api/V1/Requests<br/>traits: ChecksLogin, ConvertsDataTypes<br/>app/Validation/* (TransactionValidation, AccountValidator, FireflyValidator)<br/>app/Rules/*"]

    REPO["Repositories (interface + impl)<br/>app/Repositories/**<br/>UserGroupTrait: setUser / setUserGroup"]

    WRITE["Write side<br/>app/Factory/* (create)<br/>app/Services/Internal/Update/* & Destroy/*<br/>app/Services/Internal/Support/*Trait"]

    READ["Read side<br/>app/Helpers/Collector/GroupCollector (+ Extensions)<br/>app/Support/JsonApi/Enrichments/*<br/>app/Transformers/*"]

    MODELS["Eloquent models app/Models/* (50)<br/>Observers app/Handlers/Observer/* via #[ObservedBy]"]

    SUPPORT["Support helpers via Facades<br/>Steam, Amount, Balance, Navigation,<br/>Preferences, AppConfiguration, CacheProperties"]

    EVENTS["Domain events app/Events/**<br/>-> auto-discovered Listeners app/Listeners/**<br/>(rules engine, webhooks, running balance, credit, stats)"]

    JOBS["Jobs app/Jobs/* & Cronjobs app/Support/Cronjobs/*"]

    DB[("DB: MySQL / Postgres / SQLite<br/>decimal(32,12) amounts")]

    WEB --> MW
    API --> MW
    MW --> REQ --> REPO
    CLI --> REPO
    CRONHTTP --> JOBS
    CLI --> JOBS
    REPO --> WRITE --> MODELS
    REPO --> READ --> MODELS
    REPO -- "event()" --> EVENTS
    EVENTS --> REPO
    EVENTS --> JOBS
    JOBS --> REPO
    MODELS --> DB
    SUPPORT -.used everywhere.-> REPO
    SUPPORT -.-> WEB
    SUPPORT -.-> API
```

### 2.2 Responsibilities per layer

| Layer | Location | Responsibility | Notable conventions |
|---|---|---|---|
| **Routing** | `routes/web.php` (1,476 lines), `routes/api.php` (878 lines), `routes/breadcrumbs.php` | Route groups with namespace, prefix and name (`api.v1.transactions.store`) | API cron route `v1/cron/{cliToken}` is excluded from `api` middleware |
| **Middleware** | `app/Http/Middleware/*`, groups defined in `bootstrap/app.php` | Groups: `web`, `api` (`AcceptHeaders`, `auth:api`, `Binder`, `CatchBlockedUsers`), `user-full-auth` (`Authenticate`, MFA, `Range`, `InterestingMessage`), `admin`, `api-admin`, `binders-only`, `user-not-logged-in` | `Binder` replaces Laravel implicit model binding. It looks up the param name in `config/bindables.php` and calls the model's static `routeBinder()`, e.g. `TransactionGroup::routeBinder()` loads through `$user->transactionGroups()` so foreign IDs return 404 |
| **Controllers: API** | `app/Api/V1/Controllers/Models/<Entity>/{Show,Store,Update,Destroy,List}Controller.php` | One class per action family. They resolve repositories in a constructor middleware closure (after auth is available) and render via Fractal | Base `app/Api/V1/Controllers/Controller.php`: Accept-header enforcement, `getManager()` with `JsonApiSerializer`, `jsonApiList()`/`jsonApiObject()`, `$acceptedRoles` checked by `ValidatesUserGroupTrait::validateUserGroup()` |
| **Controllers: Web** | `app/Http/Controllers/<Area>/{Create,Edit,Delete,Index,Show}Controller.php` | Render Blade, flash messages, redirects. Some just host Alpine pages that call the API | Base `app/Http/Controllers/Controller.php` shares many view globals (`FF_VERSION`, demo flags, date formats, primary currency) |
| **Requests / validation** | `app/Api/V1/Requests/**`, `app/Http/Requests/*`, `app/Validation/*`, `app/Rules/*` | `rules()` covers shape. `withValidator()` `after` hooks hold business validation (e.g. `validateAccountInformation`, `validateEqualAccounts`). `getAll()` normalises input to a plain array that downstream layers consume | Traits: `ChecksLogin` (authorize = logged in + optional role in group), `ConvertsDataTypes` (`convertString`, `convertIban`, …), `CurrencyValidation`, `GroupValidation`, `TransactionValidation`. A custom `FireflyValidator` is installed via `Validator::resolver` in `FireflyServiceProvider::boot()` |
| **Repositories** | `app/Repositories/<Entity>/<Entity>RepositoryInterface.php` + impl (22 domains) | Query and persistence façade per aggregate. Delegates creation to Factories and update/delete to Internal Services. **Fires domain events** | Implement `UserGroupInterface` and use `UserGroupTrait` (`setUser()`, `setUserGroup()`, `checkUserGroupAccess()`) for tenant scoping |
| **Factories** | `app/Factory/*` (18) | Create aggregates from normalised arrays: `TransactionGroupFactory` → `TransactionJournalFactory` → `TransactionFactory`, plus `AccountFactory`, `BillFactory`, `TagFactory`, `PiggyBankEventFactory` … | Find-or-create helpers (e.g. account by id/name/IBAN; cash account fallback) |
| **Internal services** | `app/Services/Internal/Update/*`, `Destroy/*`, `Support/*Trait`, `Recalculate/*` | Updating (`GroupUpdateService`, `JournalUpdateService`), deleting (`TransactionGroupDestroyService`, `JournalDestroyService`), shared logic (`JournalServiceTrait`, `CreditRecalculateService`) | Destroy services also fire events (`DestroyedSingleTransactionGroup`) |
| **Models** | `app/Models/*` (50) + `app/User.php` | Eloquent; 58 `SoftDeletes` usages; enums in `app/Enums/*` (`TransactionTypeEnum`, `AccountTypeEnum`, `UserRoleEnum` with 21 roles) | Amounts cast to `string` (`app/Models/Transaction.php` `casts()`); observers attached with `#[ObservedBy([...])]` |
| **Observers** | `app/Handlers/Observer/*` | Model lifecycle side effects. E.g. `TransactionObserver::created/updated` computes `native_amount` / `native_foreign_amount` via `ConvertsAmountToPrimaryAmount`; `Deleted*Observer` clean up children | Static `$recalculate` switch to disable during bulk ops |
| **Read model** | `app/Helpers/Collector/GroupCollector.php` (1,147 lines) + `Extensions/{Account,Amount,Attachment,Meta,Time}Collection.php` (about 2,700 lines) | Fluent builder over the transactions/journals/accounts join. Returns flat arrays per journal grouped by group | `getGroups()` runs `$this->query->get()` and then **slices pages in PHP** (`->slice($offset, $this->limit)`). `setLimit/setPage` never add SQL `LIMIT` |
| **Enrichment** | `app/Support/JsonApi/Enrichments/*` (`EnrichmentInterface::enrich(Collection)`) | Batch-load notes, tags, meta, locations, attachment counts for a whole page (avoids N+1) before transforming | Newer pattern being rolled out per entity |
| **Transformers** | `app/Transformers/*` (Fractal `TransformerAbstract`) | Map arrays/models to API attributes | `AbstractTransformer::setParameters()` is marked `#[Deprecated]`, so the API is mid-refactor |
| **Support helpers** | `app/Support/*` | `Steam` (986 lines: balances, formatting, locale, safe URLs, bc rounding), `Amount` (currency formatting, primary currency, convert-to-primary flag), `Balance`, `Navigation` (948 lines: period maths), `Preferences`, `AppConfiguration`, `CacheProperties`, `ExpandedForm` | Accessed via facades in `app/Support/Facades/*` whose accessor keys (`'steam'`, `'amount'`, `'preferences'` …) are bound in `FireflyServiceProvider::register()` |
| **Providers** | `app/Providers/*`, list in `bootstrap/providers.php` | One provider per domain (`AccountServiceProvider`, `JournalServiceProvider`, `BudgetServiceProvider` …) binds interface → closure that instantiates the impl and **calls `setUser(auth()->user())` if logged in** | `EventServiceProvider::$listen` is empty (all commented out). Listeners are auto-discovered |

---

## 3. Events, listeners, jobs, cron and console

### 3.1 Domain events

- **Discovery:** `bootstrap/app.php` → `->withEvents(discover: [__DIR__.'/../app/Listeners'])`. Laravel wires each listener to the event type in its `handle()` signature. There is no central map. `app/Providers/EventServiceProvider.php` holds only commented-out legacy mappings that point to the old `Handlers\Events\*` classes.
- **Events (50 files)** are grouped as `Events/Model/<Aggregate>/*` (e.g. `CreatedSingleTransactionGroup`, `UpdatedSingleTransactionGroup`, `DestroyedSingleTransactionGroup`, `CreatedBudgetLimit`, `UserGroupChangedPrimaryCurrency`), `Events/Security/{System,User}/*` (login, MFA, new IP, version check) and `Events/Test/*`.
- **Event payload design (worth copying).** Transaction events carry two DTOs:
  - `TransactionGroupEventFlags` (`app/Events/Model/TransactionGroup/TransactionGroupEventFlags.php`): `applyRules`, `fireWebhooks`, `batchSubmission`, `recalculateCredit`, `unifyOnly`. Callers (API flags `apply_rules`, `fire_webhooks`, `batch_submission`) control side effects explicitly.
  - `TransactionGroupEventObjects::collectFromTransactionGroup()` pre-collects every affected group, journal, account, budget, category and tag. Listeners then know what to invalidate without re-querying.
- **Main listener:** `app/Listeners/Model/TransactionGroup/ProcessesNewTransactionGroup.php` (with `SupportsGroupProcessingTrait`). In order:
  1. Skip if part of a batch (`batchSubmission` and `enable_batch_processing`).
  2. Merge the event's journals with `getAllUncompletedJournals()` (a "completed" flag acts as a safety net).
  3. Run the rule engine per journal (`RuleEngineInterface` → `SearchRuleEngine`).
  4. Recalculate liability credit (`CreditRecalculateService`).
  5. Create webhook messages.
  6. Delete affected `PeriodStatistic` cache rows.
  7. Recompute running balances from the earliest affected date (`AccountBalanceCalculator::optimizedCalculation`).
  8. `markAsCompleted()`.
- **Batch API:** `POST /api/v1/batch/finish` (`BatchController@finishBatch`) emits `UserRequestedBatchProcessing`, which the same listener handles. This lets importers insert many journals cheaply and post-process once.
- **Webhooks:** the repository fires `WebhookMessagesRequestSending`. `app/Listeners/Model/Webhook/SendsWebhookMessages.php` picks up to 5 unsent messages (at most 2 prior attempts), marks them sent, and dispatches `SendWebhookMessage::dispatch($message)->afterResponse()`. It also purges sent messages older than 14 days. Payloads are signed by `Sha3SignatureGenerator` (`app/Helpers/Webhook`).

### 3.2 Queue reality check

38 listeners and jobs implement `ShouldQueue`, but `config/queue.php` defaults to `QUEUE_CONNECTION=sync`. With the default install, **all "queued" listeners run inline inside the HTTP request**. Some code depends on this:

- `SupportsGroupProcessingTrait::removePeriodStatistics()` returns early when `!auth()->check()`, which is always the case in a real worker.
- `JournalRepository::getAllUncompletedJournals()` falls back to *all users'* uncompleted journals when no user group is set. Inside an async worker the container binding would not call `setUser()`, because `JournalServiceProvider` only does that when `$app->auth->check()`.
- `StoreController::store()` returns HTTP **410** "Possibly, a rule deleted this transaction after its creation", which assumes the rules already ran synchronously.

The design looks async but is effectively synchronous. Our module should pick one model deliberately.

### 3.3 Jobs and cron

- `app/Jobs/*`: `CreateRecurringTransactions`, `CreateAutoBudgetLimits`, `DownloadExchangeRates`, `WarnAboutBills`, `SendWebhookMessage`, `MailError`.
- `app/Support/Cronjobs/*` (`AbstractCronjob` with `fire()`, `setForce()`, `setDate()`, `setUsers()`) wrap the jobs, throttle them, and **call `$job->handle()` directly**. They do not dispatch to a queue. Example: `RecurringCronjob` keeps a per-user last-run timestamp in the configuration table (`last_rt_job_{userId}`) and skips runs closer than 43,200 s (12 h) unless forced by an `owner`.
- Triggers: CLI `firefly-iii:cron` (`app/Console/Commands/Tools/Cron.php`, options `--force`, `--date=` for time travel, `--create-recurring`, `--download-cer`, …) or the HTTP endpoint `GET /api/v1/cron/{cliToken}`. That lets containerised installs use an external pinger instead of system cron.

### 3.4 Console commands: the self-healing toolkit

`app/Console/Commands` contains 88 files in these folders:

| Folder | Purpose | Examples |
|---|---|---|
| `Upgrade/` | One-off, versioned data migrations beyond schema changes. Each records completion in the `configuration` table (`isExecuted()` / `markAsExecuted()` via `AppConfiguration`, e.g. `UpgradesLiabilitiesEight.php`) | `upgrade:600-liabilities`, `upgrade:610-account-balance`, `upgrade:620-pc-amounts`, `upgrade:640-upgrade-webhooks`. Older 4.8–5.6 steps are commented out in `UpgradesDatabase.php` (retired) |
| `Correction/` | Idempotent repair passes, safe to run any time | `CorrectsUnevenAmount` (both legs of a journal must net to zero), `RemovesOrphanedTransactions`, `RemovesEmptyJournals`, `RemovesEmptyGroups`, `CorrectsTransferBudgets`, `CorrectsCurrencies`, `CorrectsOpeningBalanceCurrencies`, `CorrectsPrimaryCurrencyAmounts`, `CorrectsTimezoneInformation`, `TriggersCreditCalculation` |
| `Integrity/` | Read-only reports | `ReportsIntegrity`, `ReportsSums`, `ReportsEmptyObjects`, `ValidatesEnvironmentVariables`, `ValidatesFilePermissions` |
| `System/` | Ops | `ForcesDecimalSize` (re-rounds amounts to each currency's `decimal_places`), `RecalculatesRunningBalance`, `CreatesFirstUser`, `ScansAttachments`, `VerifySecurityAlerts` |
| `Tools/`, `Export/`, `Explain/` | Cron, `ApplyRules`, CSV export, `ExplainAvailableBudget` | |

Orchestration:
- `firefly-iii:upgrade-database` (`Upgrade/UpgradesDatabase.php`) runs the active `upgrade:*` list and then `firefly-iii:correct-database`.
- `firefly-iii:correct-database` (`Correction/CorrectsDatabase.php`) runs about 32 `correction:*` commands and ends with `firefly-iii:report-integrity`. `correction:transaction-types` is disabled as "resource heavy".
- `composer.json` `post-update-cmd` calls `firefly-iii:upgrade-database`, so **every update repairs the ledger**. This is one of the most transferable ideas in the codebase.

---

## 4. Configuration, preferences and caching

### 4.1 Configuration layers

| Layer | Storage | Access | Purpose |
|---|---|---|---|
| Env / Laravel config | `.env`, `config/*.php` (35 files) | `config()` | Infra settings. `config/firefly.php` is marked "DO NOT EDIT … AUTO GENERATED" and holds `version` (6.7.9), `build_time`, `feature_flags` (`export`, `webhooks`, `handle_debts`, `expression_engine`, `running_balance_column`) |
| **Domain rule tables in config** | `config/firefly.php` | `config('firefly.expected_source_types')` etc. | Accounting rules as data: `expected_source_types`, `allowed_opposing_types`, `allowed_transaction_types`, `account_to_transaction`, `source_dests`, `journal_meta_fields`, `valid_liabilities`, `can_have_opening_balance`, `dynamic_creation_allowed`. Validators and factories read these matrices instead of hard-coding them |
| App configuration (global, runtime) | `configuration` table (`app/Models/Configuration.php`) | `AppConfiguration::get/set/getEncrypted` facade (`app/Support/AppConfiguration.php`) | Admin-editable switches (`single_user_mode`, `is_demo_site`, `allow_webhooks`, `use_running_balance`, `utc`, `enable_batch_processing`), plus upgrade markers and cron timestamps. Cached forever under `ff3-config-{name}` |
| User preferences | `preferences` table (`user_id`, optional `user_group_id`) | `Preferences` facade (`app/Support/Preferences.php`) | Language, locale, view range, frontpage accounts, `lastActivity` … Some keys are group-scoped (`getUserGroupId()`). `system_preference_keys` cannot be set through `set()` unless `overrule` is passed. Supports encrypted prefs. Memoised per request via `app/Support/Singleton/PreferencesSingleton.php` |

### 4.2 Caching strategy

1. **`CacheProperties`** (`app/Support/CacheProperties.php`, 54 usages). Callers add properties (dates, flags, a string key). The constructor automatically adds **user id + `Preferences::lastActivity()` + `Steam::anonymous()`**. The key is the first 16 hex characters of the sha256 of the JSON-encoded list, stored with `Cache::forever`. Disabled when `app.env === 'testing'`.
   **Invalidation is generational:** any write calls `Preferences::mark()`, which sets `lastActivity = microtime()`. From then on every cache key for that user is different. Old entries are never deleted; they just become unreachable. Example: `app/Http/Controllers/Chart/AccountController.php`.
   - Pros: simple and always correct.
   - Cons: unbounded cache growth on the `file` store (default `CACHE_STORE=file`), and one transaction anywhere invalidates every cached chart.
2. **`PeriodStatistic`** model/table: a persisted cache of per-period aggregates per object type (Account, Budget, Category, Tag, `all_*`, `no_budget`…). Rows for affected objects and dates are deleted precisely by the transaction listeners (`removePeriodStatistics()`). This is finer-grained than (1).
3. **Denormalised running balance**: a running-balance column on transactions, recomputed by `AccountBalanceCalculator` from the earliest affected date (feature-flagged with `use_running_balance`).
4. **Primary-currency amounts**: `native_amount` / `native_foreign_amount` columns are kept up to date by `TransactionObserver`. `UserGroupChangedPrimaryCurrency` triggers `RecalculatesPrimaryCurrencyAmounts`.
5. `config/laravel-model-caching.php` exists, but no model-caching package is in `composer.json`. It looks like a leftover.

---

## 5. End-to-end trace: `POST /api/v1/transactions`

**Route:** `routes/api.php` group `prefix => 'v1/transactions'` → `Route::post('', 'StoreController@store')`, name `api.v1.transactions.store`. The group sits under the `api` middleware group defined in `bootstrap/app.php`.

**Steps:**

1. **Global middleware**: `TrustProxies`, `HandleCors`, `ValidatePostSize`, `TrimStrings`, `ConvertEmptyStringsToNull`, `SecureHeaders`.
2. **`api` group**: `AcceptHeaders` → `auth:api` (Passport bearer token or `laravel_token` cookie) → `Binder` → `CatchBlockedUsers`.
3. **Controller constructor middleware** (`app/Api/V1/Controllers/Controller.php`): builds `$this->parameters`, sets locale, `convertToPrimary`, primary currency, and rejects unsupported `Accept` headers.
4. **`StoreController` constructor middleware** (`app/Api/V1/Controllers/Models/Transaction/StoreController.php`): `validateUserGroup($request)` (`ValidatesUserGroupTrait`) resolves `user_group_id` (or the user's default), checks membership and requires `UserRoleEnum::MANAGE_TRANSACTIONS` (`$acceptedRoles`). It then resolves `TransactionGroupRepositoryInterface` from the container and calls `setUser()` / `setUserGroup()`.
5. **FormRequest** `app/Api/V1/Requests/Models/Transaction/StoreRequest.php`:
   - `authorize()` via `ChecksLogin`. Its `$acceptedRoles = []`, so this only checks login; the role check happened in step 4.
   - `rules()` covers field shapes (`transactions.*.type in:withdrawal,deposit,…`, `IsValidPositiveAmount`, currency `exists:` checks, …).
   - `withValidator()` adds `after` hooks for cross-field rules (one transaction minimum, same type across splits, account validity per type via `AccountValidator` and the config matrices, equal-account checks, group title required for splits). Failures are logged to the `audit` channel.
6. `store()` calls `$request->getAll()` → normalised array (`group_title`, `error_if_duplicate_hash`, `batch_submission`, `apply_rules`, `fire_webhooks`, `transactions[]`), then adds `user` and `user_group`.
7. **Repository** `TransactionGroupRepository::store()` (`app/Repositories/TransactionGroup/TransactionGroupRepository.php`) → `TransactionGroupFactory::create()`.
8. **`TransactionGroupFactory::create()`** → `TransactionJournalFactory::create()` loops over splits → `createJournal()` per split:
   - computes `import_hash_v2` and calls `errorIfDuplicate()`. Throws `DuplicateTransactionException` only when the client asked via `error_if_duplicate_hash`.
   - resolves type, currency, foreign currency and bill. Timezone handling: if the `utc` config is set, the date is stored as UTC.
   - `validateAccounts()`, then find-or-create source/destination accounts (`getAccount()`, cash-account fallback), with a reconciliation sanity check.
   - `TransactionJournal::create([...])` with `completed = !batch_submission`.
   - `TransactionFactory::createNegative()` (source leg) and `createPositive()` (destination leg). For multi-currency transfers, primary and foreign amounts are swapped so each asset account sees its own currency.
   - stores budget, category, notes, piggy event, tags, meta fields and location.
   - `TransactionObserver::created` fires per leg and fills `native_amount`.
   - Then the group factory creates the `TransactionGroup` and `saveMany()`s the journals.
9. **Failure handling:** there is **no DB transaction**. If a step throws, `forceDeleteOnError()` calls `JournalDestroyService::destroy()` on journals created so far (`forceTrDelete()` for a dangling leg).
10. Back in the repository: `Preferences::mark()` (bumps cache generation), then `event(new CreatedSingleTransactionGroup($flags, $objects))` and `event(new WebhookMessagesRequestSending())`.
11. **Listeners** (inline under the sync queue): `ProcessesNewTransactionGroup` runs rules, credit, webhook messages, statistics purge, running balance and `markAsCompleted`. `SendsWebhookMessages` dispatches `SendWebhookMessage` `afterResponse()`. Audit logging is a separate flow: `StoresAuditLogEntry` listens to `TransactionGroupRequestsAuditLogEntry`, not to the create event.
12. **Read back for the response:** a `GroupCollector` filtered by group `withAPIInformation()` → `getGroups()->first()`. If null, the controller returns **410** (a rule deleted it). Otherwise `TransactionGroupEnrichment::enrichSingle()` → `TransactionGroupTransformer` → Fractal `Item` with `JsonApiSerializer` → `200` JSON with `Content-Type: application/vnd.api+json`.
13. **Error mapping:** `DuplicateTransactionException` and *any* `FireflyException` are converted into a `ValidationException` on `transactions.0.description` (422). Internal errors therefore surface as validation messages ("Internal exception: …").

```mermaid
sequenceDiagram
    autonumber
    participant C as Client (Alpine v3 page / API user)
    participant MW as Middleware (api group)
    participant SC as Api\V1\...\Transaction\StoreController
    participant RQ as StoreRequest (FormRequest)
    participant R as TransactionGroupRepository
    participant GF as TransactionGroupFactory
    participant JF as TransactionJournalFactory
    participant TF as TransactionFactory
    participant M as Eloquent models + TransactionObserver
    participant EV as Event dispatcher
    participant L as ProcessesNewTransactionGroup / SendsWebhookMessages
    participant GC as GroupCollector + Enrichment + Transformer

    C->>MW: POST /api/v1/transactions (Bearer or laravel_token cookie)
    MW->>MW: AcceptHeaders, auth:api (Passport), Binder, CatchBlockedUsers
    MW->>SC: constructor middleware
    SC->>SC: validateUserGroup() requires MANAGE_TRANSACTIONS
    SC->>R: app(TransactionGroupRepositoryInterface) setUser/setUserGroup
    SC->>RQ: resolve + authorize() (ChecksLogin) + rules() + withValidator() after-hooks
    alt validation fails
        RQ-->>C: 422 JSON errors (logged to audit channel)
    end
    SC->>RQ: getAll() -> normalised array
    SC->>R: store(data)
    R->>GF: create(data)
    GF->>JF: create(data)
    loop each split in transactions[]
        JF->>JF: hash, errorIfDuplicate(), resolve type/currency/bill
        JF->>JF: validateAccounts(), getAccount() find-or-create
        JF->>M: TransactionJournal::create()
        JF->>TF: createNegative(amount) source leg
        TF->>M: Transaction insert (observer sets native_amount)
        JF->>TF: createPositive(amount) destination leg
        TF->>M: Transaction insert
        JF->>M: budget, category, notes, tags, meta, location, piggy event
    end
    Note over JF,M: No DB transaction. On error forceDeleteOnError() compensates
    GF->>M: TransactionGroup save + saveMany(journals)
    R->>R: Preferences::mark() (new cache generation)
    R->>EV: CreatedSingleTransactionGroup(flags, objects)
    EV->>L: handle() (inline: QUEUE_CONNECTION=sync)
    L->>L: rule engine, credit recalc, webhook messages, purge PeriodStatistic, running balance, markAsCompleted
    R->>EV: WebhookMessagesRequestSending
    EV->>L: SendsWebhookMessages: dispatch SendWebhookMessage afterResponse()
    R-->>SC: TransactionGroup
    SC->>GC: collector.setTransactionGroup().withAPIInformation().getGroups()
    alt rule deleted the group
        GC-->>C: 410 Gone
    end
    GC->>GC: TransactionGroupEnrichment.enrichSingle() then TransactionGroupTransformer
    GC-->>C: 200 application/vnd.api+json
```

---

## 6. Multi-tenancy and authorization (architectural view)

- **Tenant = `UserGroup`** ("administration"). Users belong to groups via `GroupMembership` with a `UserRole` (`app/Enums/UserRoleEnum.php`: `ro`, `mng_trx`, `mng_meta`, `read_*`, `mng_*`, `view_reports`, `view_memberships`, `full`, `owner`). Most financial tables carry both `user_id` and `user_group_id` (e.g. the `TransactionJournal::create` call above).
- Access is checked in **three places**:
  - `ValidatesUserGroupTrait::validateUserGroup()` in API controllers;
  - `ChecksLogin::authorize()` in requests (role list often empty);
  - `UserGroupTrait::checkUserGroupAccess()` in repositories.
- Route binding is scoped differently again. For example, `TransactionGroup::routeBinder()` scopes through `$user->transactionGroups()`, a `hasMany` on `user_id`, rather than through the group.
- Repositories are made "safe by default" through container closures that call `setUser(auth()->user())` (`app/Providers/AccountServiceProvider.php` and others). This is convenient in HTTP, but outside a request (CLI, worker) an unscoped repository can be resolved silently (see section 3.2).

---

## 7. Cross-cutting conventions observed

- `declare(strict_types=1)` and AGPL headers everywhere. `final` classes are used in newer code (`StoreController`, tests).
- **Money as strings** end-to-end: `IsValidPositiveAmount` rule, string casts on models, `Steam::bcround/positive/negative/opposite`, and `ForcesDecimalSize` to normalise stored precision per currency.
- **Logging is extremely verbose**: about 2,400 `Log::debug` calls, plus a separate `audit` channel for validation failures and security-relevant actions.
- **Service locator**: about 1,100 `= app(...)` assignments. Constructors resolve their collaborators (e.g. `TransactionJournalFactory::__construct()` pulls 10 repositories/factories). Explicit constructor injection is rare.
- 128 `TODO` markers in `app/`. Several `#[Deprecated]` annotations mark mid-flight refactors (parameter bags in controllers and transformers).

---

## 8. Testing and code quality

### 8.1 Tests (`tests/`, `phpunit.xml`)

| Suite | Files | Content |
|---|---|---|
| `tests/unit` | 22 | Pure logic: `Navigation*Test` (period start/end/format), `Support/Calendar/Periodicity/*` (daily … yearly), the search `QueryParser` |
| `tests/integration` | 23 (incl. base classes/traits) | Laravel HTTP tests against SQLite with `RefreshDatabase` + seeders (`$seed = true`): API autocomplete, charts, `Models/Account/{List,Show}ControllerTest`, `System/AboutControllerTest`, `BillDateCalculatorTest` |
| `tests/feature` | 1 | Only `TestCase.php`; no tests |

- Config: `phpunit.xml` uses `APP_ENV=testing`, `DB_CONNECTION=sqlite`, `stopOnFailure`, `failOnRisky`, `failOnWarning`.
- Composer scripts: `unit-test`, `integration-test`, `coverage`.
- `database/factories` contains only `AccountFactory.php`. Tests build users and groups by hand (`createAuthenticatedUser()`).
- There is **no test for transaction storing, the factories, the rule engine, the balance calculation or the correction commands**, which are the riskiest parts.

### 8.2 Static analysis and style (`.ci/`, `mago.toml`)

- **PHPStan level 6** (`.ci/phpstan.neon`, comment: "7 is more than enough") with Larastan, strict rules, deprecation rules, ergebnis rules and the Safe rule. About 15 error identifiers are globally ignored (`argument.type`, `method.notFound`, `property.notFound`, `missingType.generics`, …).
- **Mago** (formatter + linter, Laravel/PHPUnit integrations). Thresholds have been raised to near-disabled, e.g. `cyclomatic-complexity` threshold 255 with comment "way too high".
- Also: Rector (`.ci/rector.php`), PHPMD, PHP-CS-Fixer (`.ci/firefly-iii-standard.yml`), `blade:lint`, ESLint + Prettier for JS.
- **CI:** `.github/workflows/release.yml` runs Mago format, PHP-CS, Mago lint, PHPStan and Blade lint before packaging. **It does not run PHPUnit.** No other workflow in `.github/workflows/` runs tests.

---

## 9. Assessment

### 9.1 Strengths

1. **Sound accounting core.** The group → journal → two transactions (negative source, positive destination) structure gives real double-entry semantics. Splits are first-class. The `correction:uneven-amounts` command enforces the zero-sum invariant.
2. **Correct money handling.** No floats: string amounts, bcmath at scale 12, `decimal(32,12)` columns, and per-currency decimal normalisation (`ForcesDecimalSize`). Foreign/primary amounts are stored alongside the original.
3. **Clear layering with predictable naming.** Each aggregate has a Repository + Interface, a Factory, Update/Destroy services, a Transformer, an Enrichment, an API controller set and a provider. New contributors can find things.
4. **Explicit side-effect control.** Event flags (`applyRules`, `fireWebhooks`, `batchSubmission`) plus `TransactionGroupEventObjects`, a batch mode with a "completed" flag as a safety net, and an explicit batch-finish endpoint for bulk imports.
5. **Business rules as data.** The account-type ↔ transaction-type matrices in `config/firefly.php` keep validation and factories consistent.
6. **Operational robustness.** Versioned upgrade commands with run markers, idempotent corrections and integrity reports that run on every `composer update`. The cron is reachable via CLI or a token URL. `--date` allows time-travel testing of recurring logic.
7. **API-first direction.** The new UI consumes the same `/api/v1` that third parties use, with JSON:API-style output, SRI on built assets and a CSP-safe Alpine build.
8. **Derived data is precomputed** (running balances, native amounts, period statistics) and invalidated by targeted listeners.

### 9.2 Weaknesses and tech debt

1. **No transactional integrity.** The only `DB::commit` in `app/` is in `ForcesMigrations`. Multi-table writes depend on hand-written compensation (`forceDeleteOnError`), and listener work (rules, balances) is not atomic with the write. A crash mid-request leaves partial state, and the correction commands exist partly to clean that up.
2. **Implicit ambient context.** `auth()` is read inside repositories' container bindings, `CacheProperties`, `Steam`, `Preferences` and listeners. Combined with the service-locator style, behaviour differs between HTTP, CLI and workers, and unit testing is hard.
3. **Fake async.** `ShouldQueue` listeners only work correctly with the sync queue (section 3.2). Cronjobs call `handle()` inline.
4. **God objects.** `Steam` mixes balance queries, formatting, locale, URL safety and IP lookups. `Navigation` is 948 lines. `GroupCollector` plus its traits is about 3,800 lines, with in-PHP pagination that loads every matching row.
5. **Coarse cache invalidation.** `CacheProperties` generations are user-wide, keys are never evicted (`Cache::forever`), and the default store is `file`.
6. **Scattered authorization.** Role checks live in the controller, the request and the repository, and route binders scope by user rather than tenant. It is easy to miss one.
7. **Error semantics.** Internal `FireflyException`s are returned as 422 validation errors on `transactions.0.description`.
8. **Two frontends at once.** About 50 views still pull `public/v1` jQuery scripts next to Vite/Alpine bundles. Both web-form and API write paths exist. The UI rewrite shipped in Sept 2026 with known issues (`changelog.md` 6.7.1).
9. **Thin test safety net.** About 46 test files, none on the money-moving write path, and tests are not part of CI. Static analysis is relaxed (level 6, many ignores, inflated complexity thresholds).
10. **Leftovers.** The `Domain\` autoload with no folder, an empty `EventServiceProvider`, the unused `config/laravel-model-caching.php`, fields commented "no longer used" in `config/firefly.php`, and many commented-out routes.

---

## 10. Lessons for our Finance Module

### Copy

| # | Idea | Firefly reference |
|---|---|---|
| 1 | Ledger structure: **Group (user-facing transaction) → Journal (split) → exactly two Postings** that sum to zero; store original and foreign amounts plus a precomputed base/"native" amount | `TransactionJournalFactory::createJournal()`, `TransactionObserver` |
| 2 | Money as decimal strings with an arbitrary-precision library; DB `DECIMAL(32,12)`; per-currency rounding on output | `bootstrap/app.php` `bcscale(12)`, `ForcesDecimalSize` |
| 3 | Request objects that both validate **and normalise** to a typed DTO (`getAll()`), with cross-field rules in `after` hooks | `StoreRequest`, `app/Validation/*` |
| 4 | Repository interface + Factory (create) + Update/Destroy services | `app/Repositories`, `app/Factory`, `app/Services/Internal` |
| 5 | Domain events with an **explicit flags DTO** and a **pre-collected "affected objects" DTO** so listeners invalidate precisely | `TransactionGroupEventFlags`, `TransactionGroupEventObjects` |
| 6 | Batch-import mode: write with `completed=false`, post-process once on "batch finish", and sweep uncompleted rows as a safety net | `ProcessesNewTransactionGroup`, `BatchController@finishBatch` |
| 7 | Accounting rule matrices (which account types may be source/destination for which transaction type) as declarative config, shared by validation and factories | `config/firefly.php` `expected_source_types`, `account_to_transaction` |
| 8 | **Versioned data-upgrade commands with run markers + idempotent correction commands + integrity report**, run automatically on deploy | `UpgradesDatabase`, `CorrectsDatabase`, `ReportsIntegrity` |
| 9 | Batch enrichment before serialisation to kill N+1 | `app/Support/JsonApi/Enrichments/*` |
| 10 | Duplicate detection via a content hash stored with the journal, opt-in per request | `import_hash_v2`, `error_if_duplicate_hash` |
| 11 | Signed, retried, auto-pruned webhooks driven by domain events | `SendsWebhookMessages`, `Sha3SignatureGenerator` |
| 12 | Cron that can be triggered by CLI or a token URL, with a `--date` override for testing time-dependent logic | `firefly-iii:cron`, `/api/v1/cron/{cliToken}` |

### Do differently

| # | Change | Why (Firefly evidence) |
|---|---|---|
| 1 | **Wrap every aggregate write in one DB transaction** (unit of work). Run post-commit side effects through an outbox or `afterCommit` | Firefly has zero `DB::transaction` in the write path and relies on `forceDeleteOnError` plus correction commands |
| 2 | **Explicit tenant/actor context object** passed into services (constructor injection). No `auth()` inside domain code | Behaviour differs between HTTP, CLI and worker; unscoped fallbacks such as `getAllUncompletedJournals()` |
| 3 | **Decide sync vs. async on purpose.** If async, jobs must carry tenant ID, be idempotent and never depend on request state | `ShouldQueue` listeners that only work on the `sync` driver |
| 4 | **One authorization mechanism** (policies/guards at the application-service boundary), and tenant-scoped route binding | Role checks spread across controller, request and repository; binder scoped by `user_id` |
| 5 | Paginate and aggregate **in SQL**. Keep the read model as small composable query objects, not one 3,800-line collector | `GroupCollector::getGroups()` slices in PHP |
| 6 | Use explicit cache tags/keys per aggregate and period with TTLs, on Redis. Prefer persisted projections (like `PeriodStatistic`) with targeted invalidation | `CacheProperties` user-wide generations with `Cache::forever` on file cache |
| 7 | Split helpers by responsibility (formatting, balance queries, period maths, locale) | `Steam`, `Navigation` god classes |
| 8 | Map errors precisely: domain/validation errors → 422, conflicts/duplicates → 409, internal → 500 with a correlation ID | Internal exceptions returned as `transactions.0.description` validation errors |
| 9 | **Tests on the money path are a release gate**: factory/service tests for every transaction type, currency combination and split case, property tests for zero-sum, and tests for the correction commands. Higher static-analysis level with few ignores | 46 test files, none on transaction storage; CI skips PHPUnit |
| 10 | Single frontend architecture from day one (API-first SPA or server-rendered, not both), with one write path per use case | Coexisting `public/v1` jQuery, Vite/Alpine v3, form posts and API posts |
| 11 | Keep logging structured and leveled. Use tracing for flows instead of thousands of debug lines | About 2,400 `Log::debug` calls |

---

## Appendix: key files

- Bootstrap and wiring: `bootstrap/app.php`, `bootstrap/providers.php`, `app/Providers/FireflyServiceProvider.php`, `app/Providers/AccountServiceProvider.php`, `app/Providers/JournalServiceProvider.php`
- Routing and binding: `routes/api.php`, `routes/web.php`, `config/bindables.php`, `app/Http/Middleware/Binder.php`
- API base: `app/Api/V1/Controllers/Controller.php`, `app/Support/Http/Api/ValidatesUserGroupTrait.php`, `app/Support/Request/ChecksLogin.php`
- Transaction write path: `app/Api/V1/Controllers/Models/Transaction/StoreController.php`, `app/Api/V1/Requests/Models/Transaction/StoreRequest.php`, `app/Repositories/TransactionGroup/TransactionGroupRepository.php`, `app/Factory/TransactionGroupFactory.php`, `app/Factory/TransactionJournalFactory.php`, `app/Factory/TransactionFactory.php`, `app/Handlers/Observer/TransactionObserver.php`
- Events: `app/Events/Model/TransactionGroup/*`, `app/Listeners/Model/TransactionGroup/ProcessesNewTransactionGroup.php`, `app/Listeners/Model/TransactionGroup/SupportsGroupProcessingTrait.php`, `app/Listeners/Model/Webhook/SendsWebhookMessages.php`
- Read path: `app/Helpers/Collector/GroupCollector.php`, `app/Support/JsonApi/Enrichments/TransactionGroupEnrichment.php`, `app/Transformers/TransactionGroupTransformer.php`
- Support: `app/Support/Steam.php`, `app/Support/Amount.php`, `app/Support/Balance.php`, `app/Support/CacheProperties.php`, `app/Support/Preferences.php`, `app/Support/AppConfiguration.php`, `app/Support/Models/AccountBalanceCalculator.php`
- Ops: `app/Console/Commands/Upgrade/UpgradesDatabase.php`, `app/Console/Commands/Correction/CorrectsDatabase.php`, `app/Console/Commands/Tools/Cron.php`, `app/Support/Cronjobs/*`
- Config: `config/firefly.php`, `config/queue.php`, `config/cache.php`, `config/auth.php`
- Frontend: `resources/assets/v3/package.json`, `resources/assets/v3/vite.config.js`, `resources/views/layout/v3/session.blade.php`
- QA: `phpunit.xml`, `.ci/phpstan.neon`, `mago.toml`, `.github/workflows/release.yml`
