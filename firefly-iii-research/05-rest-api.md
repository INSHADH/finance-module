# Firefly III: REST API and Integrations

> Research source: Firefly III shallow clone at commit `e1a90bf` (version string `6.7.9` in `config/firefly.php`). Every statement below was checked against the code in that clone. Paths are relative to the repo root. Where something comes from a third-party library's documented behaviour and not from this repo (for example, the exact Fractal serializer output), the text says so.

---

## 1. Executive summary

- **One API version, served under `/api/v1`.** Every API route is in `routes/api.php` (878 lines) and every controller is under `app/Api/V1/Controllers`. The repo has no `app/Api/V2`, and `routes/api.php` defines no `v2` routes. `config/firefly.php` still has `'api_version' => '2.1.0'`, but the comment on that line says the field "is no longer used". The `v2/...` paths in `routes/web.php` are internal JavaScript helper routes, not a public API.
- **The API uses JSON:API conventions but only partly follows the spec.** Model endpoints (accounts, transactions, budgets, webhooks and so on) serialize Eloquent models through `app/Transformers/*` with League Fractal's `JsonApiSerializer`. Responses get `data.type`/`id`/`attributes`/`links`, plus `meta.pagination` on lists. Responses are tagged `Content-Type: application/vnd.api+json`. Dashboard-style endpoints (autocomplete, charts, insight, summary, search count, cron) return plain JSON arrays instead.
- **Authentication uses Laravel Passport (OAuth2).** The `api` guard uses the `passport` driver (`config/auth.php`), and every API route has the `auth:api` middleware (`bootstrap/app.php`). Users create Personal Access Tokens (PATs) and OAuth clients (auth-code grant, with or without a secret) in their profile (`app/Http/Controllers/Profile/OAuthController.php`). Sanctum's config file and `personal_access_tokens` table exist, but nothing in `app/` uses Sanctum. A `remote_user_guard` (header-based SSO) protects the **web** UI only. The API is still Passport-only, and the web UI reaches the API through Passport's `CreateFreshApiToken` cookie.
- **Authorization works at two levels.**
  1. Route-model binding is limited to the user's own records (the `Binder` middleware plus `routeBinder()` on every model).
  2. Newer endpoints also check role-based access per **user group**. `ValidatesUserGroupTrait` reads an optional `user_group_id` parameter and checks `$acceptedRoles` such as `MANAGE_TRANSACTIONS`, `READ_ONLY` and `FULL`. 27 of 142 API controller files use this check.
  3. Admin-only endpoints use the `api-admin` middleware (`IsAdminApi`, which requires the `owner` role).
- **Several things are missing:**
  - **Rate limiting:** no `throttle` middleware on the API group.
  - **CORS:** fully open (`allowed_origins: ['*']`).
  - **Idempotency:** there are no idempotency keys. Duplicate protection is **opt-in** with `error_if_duplicate_hash: true`. Each split is hashed with SHA-256 and stored as `import_hash_v2` journal meta, and a matching hash makes the request fail with 422.
- **The transaction write model is built around splits.** A `POST /api/v1/transactions` body is a *transaction group*: an optional `group_title` plus an array of `transactions[]` ("splits"/journals). All splits must have the same type, and the group needs a title when there is more than one split. Flags on the request control side effects: `apply_rules`, `fire_webhooks` and `batch_submission`. `batch_submission` defers rules and webhooks until `POST /api/v1/batch/finish` is called.
- **Integration surface:**
  - Autocomplete endpoints, and insight/summary/chart endpoints for dashboards.
  - CSV export endpoints.
  - A bulk "move all transactions between accounts" endpoint.
  - Destroy/purge endpoints.
  - A token-protected **cron endpoint** `GET /api/v1/cron/{cliToken}` that runs recurring transactions, auto-budgets, exchange rates, bill reminders and webhook sending.
  - A search `count` endpoint (by `external_identifier`, `internal_reference` and so on) that an importer can use to check for duplicates.
- **Ecosystem:** the repo only references external tools: the Firefly III Data Importer, Home Assistant, "AI-agents", SimpleFIN, Spectre, bunq. They connect over this public API with PATs or OAuth clients. The repo has no bank-sync code. What remains are data fields such as `external_id`, `bunq_payment_id`, the SEPA fields and `original_source`, plus UI text.

---

## 2. API layout

### 2.1 Routing and middleware pipeline

`bootstrap/app.php` registers `routes/api.php` through Laravel's `withRouting(api: ...)`, which adds the `/api` prefix. Every route group in `routes/api.php` then adds `v1/...`. The `api` middleware group is replaced:

```php
// bootstrap/app.php
$middleware->group('api', [
    AcceptHeaders::class,   // Accept / Content-Type / X-Trace-Id checks
    'auth:api',             // Passport guard
    Binder::class,          // per-user route-model binding
    CatchBlockedUsers::class,
]);
$middleware->appendToGroup('api-admin', [IsAdminApi::class]);
```

Global middleware: `TrustProxies`, `HandleCors`, maintenance mode, `ValidatePostSize`, `TrimStrings`, `ConvertEmptyStringsToNull`, and Firefly's `SecureHeaders`.

```mermaid
flowchart LR
    C[Client] -->|Bearer token| G[Global MW<br/>CORS, TrimStrings, SecureHeaders]
    G --> A[AcceptHeaders<br/>Accept/Content-Type/X-Trace-Id]
    A --> P["auth:api (Passport)"]
    P --> B["Binder<br/>Model::routeBinder() scoped to user"]
    B --> CB[CatchBlockedUsers]
    CB --> ADM{"api-admin?<br/>IsAdminApi (owner role)"}
    ADM --> CTRL["V1 Controller<br/>ctor middleware: locale, currency,<br/>Accept filter, validateUserGroup()"]
    CTRL --> FR["FormRequest<br/>(rules + withValidator)"]
    FR --> REPO[Repository / Factory]
    REPO --> T["Enrichment + Transformer<br/>Fractal JsonApiSerializer"]
    T --> R["JSON response<br/>application/vnd.api+json"]
```

**Content negotiation** (`app/Http/Middleware/AcceptHeaders.php`):
- **`Accept`** must allow one of `application/x-www-form-urlencoded`, `application/json`, `application/vnd.api+json`, `application/octet-stream` or `*/*`.
- **POST/PUT `Content-Type`** must be present and one of the same types. Two routes are exempt: `api.v1.data.bulk.transactions` and `api.v1.attachments.upload`. A missing or unsupported Content-Type returns **415**.
- **`X-Trace-Id`** is optional. If sent, it must look like a UUID, otherwise the response is 400. The `response()->api()` macro in `app/Providers/AppServiceProvider.php` echoes it back and also sets `Cache-Control: no-store`.

Each controller then narrows `Accept` further through `$accepts = ['application/json', 'application/vnd.api+json']` in `app/Api/V1/Controllers/Controller.php`.

### 2.2 Controller folders (`app/Api/V1/Controllers`)

| Folder | Purpose | Examples (route prefix under `/api/v1`) |
|---|---|---|
| `Models/*` | CRUD per domain model, split into one class per action (`ShowController`, `StoreController`, `UpdateController`, `DestroyController`, `ListController`, sometimes `TriggerController`) | `accounts`, `attachments`, `bills` / `subscriptions` (aliases), `available-budgets`, `budgets` (+ nested `limits`), `budget-limits`, `categories`, `object-groups`, `piggy-banks`, `recurrences`, `rules`, `rule-groups`, `tags`, `transactions`, `transaction-journals`, `currencies`, `exchange-rates`, `transaction-links`, `link-types`, `user-groups` |
| `Autocomplete` | Lightweight lookup lists for type-ahead | `autocomplete/accounts`, `.../transactions-with-meta`, `.../tags` and others |
| `Chart` | Pre-shaped chart series | `chart/account/overview`, `chart/balance/balance`, `chart/budget/overview`, `chart/budget/overview-with-limits`, `chart/category/overview` |
| `Data` | Bulk, export, destroy and purge | `data/export/{accounts,bills,subscriptions,budgets,categories,piggy-banks,recurring,rules,tags,transactions}`, `data/bulk/transactions`, `data/destroy`, `data/purge` |
| `Insight` | Aggregations for reports, in three groups: Expense, Income, Transfer | `insight/expense/{expense,asset,total,bill,no-bill,subscription,no-subscription,budget,no-budget,category,no-category,tag,no-tag}`, `insight/income/...`, `insight/transfer/...` |
| `Search` | Query-language search and duplicate counting | `search/transactions`, `search/transactions/count`, `search/accounts` |
| `Summary` | Dashboard boxes | `summary/basic` |
| `System` | About, configuration, users (admin), cron, batch, release notes | `about`, `about/user`, `configuration`, `users`, `cron/{cliToken}`, `batch/finish`, `release-notes/{version?}` |
| `User` | Preferences | `preferences`, `preferences-list/{list}` |
| `Webhook` | Webhook management and diagnostics | `webhooks`, `.../messages`, `.../attempts`, `.../submit`, `.../trigger-transaction/{group}` (see `06-webhooks.md`) |

Routes use names like `api.v1.<resource>.<action>`, and controllers build pagination links from those names (for example `route('api.v1.accounts.index')`).

### 2.3 Admin-only routes (`api-admin` middleware)

`routes/api.php` puts these behind `IsAdminApi` (`app/Http/Middleware/IsAdminApi.php`, which requires the `owner` role):

- `POST/DELETE /v1/currencies...` (create/delete currency)
- `POST/PUT/DELETE /v1/link-types...`
- `PUT /v1/configuration/{dynamicConfigKey}` (for example `configuration.allow_webhooks`)
- `/v1/users` CRUD

---

## 3. Response format (Transformers, Fractal, JSON:API)

### 3.1 Serialization pipeline

1. **Repository/collector** fetches data scoped to the user and user group.
2. **Enrichment** (`app/Support/JsonApi/Enrichments/*Enrichment.php`, for example `AccountEnrichment`, `TransactionGroupEnrichment`, `WebhookEnrichment`) batch-loads computed fields such as balances, meta and notes for a whole page in one go. This avoids N+1 queries.
3. **Transformer** (`app/Transformers/*Transformer.php`, extending `AbstractTransformer` → `League\Fractal\TransformerAbstract`) maps each object to an attribute array.
4. **Serializer:** `Controller::getManager()` creates a Fractal `Manager` with `JsonApiSerializer($baseUrl)`, where the base URL is `{scheme}://{host}/api/v1`. Lists are wrapped in `FractalCollection` + `IlluminatePaginatorAdapter`. Single objects are wrapped in `Item`.
5. The response is returned with `->header('Content-Type', 'application/vnd.api+json')`. About 143 call sites use `CONTENT_TYPE)`.

The repo pins Fractal `0.21` (`composer.lock`). Based on that library's `JsonApiSerializer`, a single resource looks roughly like the block below. The `vendor/` folder is not in the clone, so this shape is library behaviour, not repo code. The tests and frontend do confirm it: `tests/integration/Api/Models/Account/ShowControllerTest.php` asserts `data[].attributes` and `meta.pagination.total`, and `resources/assets/v3/js` reads `response.data.meta.pagination.total_pages`.

```json
{
  "data": {
    "type": "accounts",
    "id": "12",
    "attributes": { "...transformer fields minus id..." },
    "links": { "self": "https://host/api/v1/accounts/12" }
  }
}
```

Lists add the following (field names from Fractal's paginator adapter):

```json
"meta":  { "pagination": { "total": 5, "count": 2, "per_page": 2, "current_page": 1, "total_pages": 3 } },
"links": { "self": "...?page=1", "first": "...", "next": "...", "last": "..." }
```

### 3.2 Includes

JSON:API `include` is barely used. Only `BudgetLimitTransformer` declares `$availableIncludes = ['budget']`, and `Models/BudgetLimit/ShowController` forces it with `$manager->parseIncludes('budget')`. Related data is denormalized into attributes instead. For example, a transaction split includes `source_name`, `budget_name`, `category_name`, `tags` and currency symbol/decimals.

### 3.3 Non-JSON:API endpoints

These endpoints return plain arrays through `response()->json()` or `response()->api()`:

- **Autocomplete:** for example `Autocomplete/AccountController` returns `[{id, name, name_with_balance, active, type, currency_*...}]`.
- **Insight:** entries like `[{id, name, difference, difference_float, currency_id, currency_code}]`. The float is marked `// intentional float`.
- **Summary:** `summary/basic` returns an object keyed like `balance-in-EUR`, `spent-in-EUR`, `earned-in-EUR`, `left-to-spend-in-EUR`, `net-worth-in-EUR`, `bills-paid-in-EUR`, `bills-unpaid-in-EUR`. Each entry has `monetary_value`, `currency_*`, `value_parsed` and `sub_title`.
- **Charts:** chart-series arrays.
- **Search:** `search/transactions/count` returns `{count}`.
- **Cron:** a per-job result object.
- **Export:** a CSV attachment (`application/octet-stream`, `Content-Disposition: attachment; filename=YYYY-mm-dd-HH-ii-ss-export-<key>.csv`).

---

## 4. Requests: validation, pagination, sorting, filtering, dates

### 4.1 FormRequest classes

All input validation is in Laravel `FormRequest` classes under `app/Api/V1/Requests` (folders `Models/*`, `Autocomplete`, `Chart`, `Data`, `Generic`, `Insight`, `Search`, `Summary`, `System`, `User`). Common traits:

- `ChecksLogin`: authorizes the request when the user is logged in.
- `ConvertsDataTypes`: `convertString`, `convertBoolean`, `dateFromValue`, `clearString`, `clearIban`, `convertSortParameters`, `convertFilterParameters` and others.
- `withValidator()` hooks: cross-field business rules (`TransactionValidation`, `GroupValidation`, `CurrencyValidation`, `ValidatesWebhooks`).

**Composable request validation.** `AggregateFormRequest` (`app/Api/V1/Requests/AggregateFormRequest.php`) lets one request combine several sub-requests. It merges their `rules()`, registers each one's `withValidator()`, and shares the same `attributes` bag. For example, `Models/Account/ShowRequest` is made of:

```php
[PaginationRequest::class, 'sort_class' => Account::class],
DateRangeRequest::class, ActiveObjectRequest::class, DateRequest::class, AccountTypeApiRequest::class
```

The controller then reads normalized values from `$request->attributes` (`page`, `limit`, `offset`, `sort`, `filter`, `start`, `end`, `date`, `types`, `active`).

### 4.2 Pagination

- **`PaginationRequest`:**
  - `limit` and `page` are numeric, from 1 to 131337.
  - If `limit` is missing, it defaults to the user's `listPageSize` preference (default 50).
  - `page` is clamped to 1 – 65536.
  - `offset = (page-1)*limit` is computed.
- **Older code path.** `Controller::getParameters()` is marked `#[Deprecated]` but still used by several controllers. It reads `page`, `limit`, `start`, `end` and `date` from the query string. Invalid dates are ignored, not rejected.
- **Paging happens in memory.** Many controllers load the whole collection and then `slice()` it, for example `Webhook/ShowController::index` and `Models/Account/ShowController::index`. Accounts slice before enrichment only when every sort field is a DB column (`isAllDatabaseSort`).

### 4.3 Sorting and filtering

- **Sorting:**
  - Syntax: `?sort=name,-balance`. A leading `-` means descending (`ConvertsDataTypes::convertSortParameters`).
  - Validation: `IsValidSortInstruction` checks it against a whitelist per model class.
  - Whitelists: `config/api.php` lists sortable columns (`accounts`: name, active, iban, order, account_number, balance, last_activity, balance_difference, current_debt; `transactions`: description, amount). It also says which are DB-sortable (`valid_query_sort`) and which must be sorted after enrichment (`full_data_set`).
- **Filtering:**
  - Syntax: `?filter[name]=foo`.
  - Validation: `IsValidFilterInstruction`.
  - Whitelist: `convertFilterParameters` keeps only keys in `config('firefly.allowed_filter_parameters')` (Account: `name`, `account_number_and_iban`; Category: `name`). Values longer than 50 characters are dropped.
- **Search:** transaction search uses a free-text query language (`search/transactions?query=...`, max 500 characters, `SearchQueryRequest`).

### 4.4 Date ranges

- **`DateRangeRequest`:** `start` and `end` are dates after 1970-01-02 and before 2038-01-17, with `start < end`. Each requires the other. They are normalized to `startOfDay` and `endOfDay`. The 2038 ceiling appears on many date rules (for example the transaction meta dates in `Transaction/StoreRequest`).
- **`Insight/GenericRequest`:** requires `start` and `end` (`end >= start`). Optional filter arrays: `accounts[]`, `bills[]`, `budgets[]`, `categories[]`, `tags[]`.

### 4.5 Error format

`app/Exceptions/Handler.php::render()` maps exceptions to JSON when the client expects JSON:

| Condition | HTTP | Body |
|---|---|---|
| Laravel `ValidationException` | 422 | Laravel default `{"message": "...", "errors": {"field": ["msg", ...]}}`. Tests assert `errors.type = ["The selected type is invalid."]` |
| `NotFoundHttpException` | 404 | `{"message":"Resource not found","exception":"NotFoundHttpException"}` |
| `AuthenticationException` / `AuthorizationException` / `OAuthServerException` | 401 | `{"message": "...", "exception": "<Class>"}`. Note that authorization failures also return **401**, not 403 |
| `BadRequestHttpException` | 400 | `{"message": "...", "exception":"HttpException"}` |
| `BadHttpHeaderException` | 415 or 4xx | `{"message": "...", "exception":"BadHttpHeaderException"}` |
| Firefly `ValidationException`/`NumberFormatException` | 422 | `{"message":"Validation exception: ...","errors":{"field":"Field is invalid"}}` |
| `MethodNotAllowedHttpException` | 405 | Same as the next row |
| Anything else | 500 | `{"message":"Internal Firefly III Exception: ...","exception":"UndisclosedException"}`. With `APP_DEBUG` on, the class, file, line and full trace are returned instead |

Some domain errors carry numeric codes in the message, for example `200032: Cannot find transaction. Possibly, a rule deleted this transaction after its creation.` (HTTP 410 from `Transaction/StoreController`) and `200040: Webhook and webhook message are no match`.

---

## 5. Authentication and authorization

### 5.1 Guards (`config/auth.php`)

| Guard | Driver | Used by |
|---|---|---|
| `web` (default; `AUTHENTICATION_GUARD`) | session | Web UI |
| `remote_user_guard` | custom `RemoteUserGuard` + `RemoteUserProvider` | Web UI behind an SSO reverse proxy |
| `api` | `passport` | Every `/api/v1` route (`auth:api`) |

### 5.2 Laravel Passport (OAuth2)

- **Package and storage:** `laravel/passport ^13.0` (`composer.json`). OAuth tables come from migrations `2018_01_01_000001..000005` (`oauth_auth_codes`, `oauth_access_tokens`, `oauth_refresh_tokens`, `oauth_clients`, `oauth_personal_access_clients`). The `User` model uses `Laravel\Passport\HasApiTokens` (`app/User.php`).
- **Keys:** `PASSPORT_PRIVATE_KEY` / `PASSPORT_PUBLIC_KEY` env vars, or key files managed by `app/Support/System/OAuthKeys.php`. A `composer` post-install hook runs `artisan firefly-iii:laravel-passport-keys`, and `Passport::$validateKeyPermissions = false`.
- **Routes:**
  - `routes/web.php` registers `GET /oauth/authorize` (Passport's `AuthorizationController`) behind `2fa-check`. The changelog records a fix so tokens cannot be issued before 2FA is confirmed.
  - Token, client and PAT management routes are Firefly's own `Profile\OAuthController`, behind `user-full-auth`.
  - `Passport::ignoreRoutes()` is commented out in `AppServiceProvider`, so the package's default routes (such as `/oauth/token`) are left to Passport itself.
- **Personal Access Tokens:**
  - `POST /oauth/personal-access-tokens {name}` → `$user->createToken($name)`.
  - `GET` lists tokens that are unrevoked, unexpired and of the personal-access grant.
  - `DELETE /oauth/personal-access-tokens/{id}` revokes one.
  - On first visit, `OAuthController::index` creates a "Firefly III Personal Access Grant Client" if none exists.
  - The UI text (`resources/lang/en_US/firefly.php`, `explain_pats`) says PATs are long-lived, last up to 1 year, and are used by the Data Importer and Home Assistant.
- **OAuth clients:**
  - `POST /oauth/clients {name, redirect_uris, confidential}` → `createAuthorizationCodeGrantClient()`. The redirect URI is checked against `valid_url_protocols`.
  - Endpoints exist to list, update, regenerate the secret (returns `plainSecret` once) and revoke (which also revokes tokens and refresh tokens).
  - UI text tells users to create the Data Importer's client as **non-confidential**, because it "CANNOT keep a secret". So PKCE-style public clients are expected.
- **No scopes.** Nothing calls `tokensCan` or uses the `CheckScopes` middleware. Every token has full access to the user's data.
- **Expiry:** `AuthServiceProvider` has `Passport::tokensExpireIn(...)` commented out, so package defaults apply.
- **Web UI access to the API:** the `web` group includes `CreateFreshApiToken`. This sets Passport's `laravel_token` cookie, so the browser UI (including the v3 JS pages) calls the same `/api/v1` endpoints without a bearer token.

### 5.3 Sanctum and the "local personal access tokens" table

- `config/sanctum.php` exists, and `config/cors.php` lists `sanctum/csrf-cookie`.
- Migration `2021_12_27_000001_create_local_personal_access_tokens_table.php` creates Sanctum's `personal_access_tokens` table (`tokenable` morph, `token` 64 unique, `abilities`, `last_used_at`) if it does not already exist.
- **Nothing in `app/` references Sanctum.** The `api` group comments out `EnsureFrontendRequestsAreStateful`, and `Sanctum::ignoreMigrations()` is commented out. Treat it as an unused leftover.

### 5.4 Remote-user / header authentication

`app/Support/Authentication/RemoteUserGuard.php` works like this:

1. It reads the user identifier from `$_SERVER[config('auth.guard_header')]` (default `REMOTE_USER`, env `AUTHENTICATION_GUARD_HEADER`), or from `apache_request_headers()`.
2. It optionally reads an email header (`AUTHENTICATION_GUARD_EMAIL`) and stores it as the `remote_guard_alt_email` preference.
3. `RemoteUserProvider::retrieveById()` looks the user up by email. **If the user is not found, it creates one automatically**, with a random password. The first user gets the `owner` role, and every user gets a group membership (`CreatesGroupMemberships`).

This applies to the web guard only. API clients still need Passport tokens.

### 5.5 Other auth paths

- **Cron token.** The cron route (`GET /api/v1/cron/{cliToken}`) has `withoutMiddleware(['api'])`, so it skips Passport. `app/Support/Binder/CLIToken.php` accepts the token in either of two cases, comparing with `hash_equals`:
  - it matches some user's `access_token` preference (runs for that user), or
  - it matches a 32-character `STATIC_CRON_TOKEN` (runs for all users).
- **Blocked users.** `CatchBlockedUsers` throws `AuthenticationException` ("User is not allowed to use the API") when `users.blocked` is true.

### 5.6 User-group (multi-tenant) scoping

- **Ownership on bound IDs:** `Binder` middleware → `config/bindables.php` → `Model::routeBinder()`. For example, `TransactionGroup::routeBinder` resolves through `$user->transactionGroups()`, and `Webhook::routeBinder` through `$user->webhooks()`. Any ID that is not the user's own is rejected before the controller runs.
- **Role checks per group** (`app/Support/Http/Api/ValidatesUserGroupTrait.php`):
  1. Take `user_group_id` from the request, or fall back to `users.user_group_id`.
  2. Load the user's memberships in that group. With none, throw `AuthorizationException` (`validation.no_access_group`).
  3. If the controller's `$acceptedRoles` is empty, deny (`no_accepted_roles_defined`).
  4. Otherwise accept if `hasRoleInGroupOrOwner($group, $role)` is true for any listed role.
- **Roles** (`app/Enums/UserRoleEnum.php`): `ro`, `mng_trx`, `mng_meta`, `read_budgets`, `read_piggies`, `read_subscriptions`, `read_rules`, `read_recurring`, `read_webhooks`, `read_currencies`, `mng_budgets`, `mng_piggies`, `mng_subscriptions`, `mng_rules`, `mng_recurring`, `mng_webhooks`, `mng_currencies`, `view_reports`, `view_memberships`, `full`, `owner`.
- **Examples:**
  - `Transaction/StoreController` and `Data/Bulk/TransactionController`: `MANAGE_TRANSACTIONS`.
  - `Data/Export/ExportController` and `Autocomplete/AccountController`: `READ_ONLY`.
  - `Data/DestroyController` and `Data/PurgeController`: `FULL`.
- **Coverage is partial.** Only 27 of 142 controller files call `validateUserGroup`. The rest, including all `Webhook/*` controllers, scope only by `auth()->user()`.
- **Admin endpoints:** `IsAdminApi` requires the `owner` role.

### 5.7 Rate limiting and CORS

- **Rate limiting:** the `api` middleware group has no `throttle` middleware, and `app/`, `config/` and `routes/` have no `RateLimiter::for` definitions. The only throttling covers web login (`LoginController` `ThrottlesLogins`) and password-reset emails (`config/auth.php`, `throttle => 300`). The Passport `/token` route with `throttle` is commented out in `routes/web.php`.
- **CORS:** `config/cors.php` uses `paths: ['api/*', 'sanctum/csrf-cookie']` with every method, origin, origin pattern and header set to `*`, and `supports_credentials: false`. Browsers can call it from any origin with a bearer token.

---

## 6. Endpoints that matter for integrations

### 6.1 Endpoint table

| Endpoint | Method | Purpose / notes | Source |
|---|---|---|---|
| `/api/v1/transactions` | GET | Paginated groups; `start`, `end`, `type` (mapped by `mapTransactionTypes`, default `default`), `page`, `limit` | `Models/Transaction/ShowController@index` |
| `/api/v1/transactions` | POST | Create a group (splits). See section 7 | `Models/Transaction/StoreController@store` |
| `/api/v1/transactions/{id}` | GET/PUT/DELETE | Read, update, delete a group. PUT accepts `transactions[].transaction_journal_id` to target splits, plus `apply_rules`, `fire_webhooks`, `batch_submission`, `group_title` | `UpdateController`, `DestroyController` |
| `/api/v1/transaction-journals/{tj}` | GET/DELETE | Act on a single split | `ShowController@showJournal`, `DestroyController@destroyJournal` |
| `/api/v1/batch/finish` | POST | Process all "uncompleted" journals created with `batch_submission=true`. Fires `UserRequestedBatchProcessing`; `apply_rules` is read as `'true'`. Returns 204 | `System/BatchController` |
| `/api/v1/search/transactions` | GET | `query` in the search language, paginated | `Search/TransactionController@search` |
| `/api/v1/search/transactions/count` | GET | `{count}` by `external_identifier`, `internal_reference`, `notes`, `description`, optional `include_deleted`. Lets an importer check for duplicates | `Search/TransactionController@count` |
| `/api/v1/autocomplete/{accounts,bills,subscriptions,budgets,categories,currencies,object-groups,piggy-banks,recurring,rules,rule-groups,tags,transactions,transactions-with-meta,transaction-types}` | GET | `query`, `limit`, `date`, `types` (accounts) | `Autocomplete/*` |
| `/api/v1/summary/basic` | GET | Dashboard boxes for `start`–`end` (required) and an optional `code` (currency code); `BasicRequest` = `SameDateRangeRequest` + `CurrencyCodeRequest` | `Summary/BasicController` |
| `/api/v1/insight/{expense,income,transfer}/...` | GET | Totals grouped by account, budget, category, tag, bill and "no-X" | `Insight/*` |
| `/api/v1/chart/{account,balance,budget,category}/...` | GET | Chart series | `Chart/*` |
| `/api/v1/data/export/{type}` | GET | CSV export. `type=csv`, `accounts=1,2,3`, `start`, `end` | `Data/Export/ExportController` |
| `/api/v1/data/bulk/transactions` | POST | `query` is a JSON clause. The only supported operation moves every transaction from one account to another: `{"where":{"account_id":1},"update":{"account_id":2}}` (`config/bulk.php`). Returns 204 | `Data/Bulk/TransactionController` |
| `/api/v1/data/destroy` | DELETE | `objects=` one of budgets, bills, piggy_banks, rules, recurring, categories, tags, object_groups, accounts, asset_accounts, expense_accounts, revenue_accounts, liabilities, transactions, withdrawals, deposits, transfers, not_assets_liabilities; `unused=true` limits it to unused accounts. Role `FULL` | `Data/DestroyController` |
| `/api/v1/data/purge` | DELETE | Force-deletes soft-deleted records. Role `FULL`. Note: `.github/security.md` admits purge may also remove *other users'* soft-deleted data | `Data/PurgeController` |
| `/api/v1/cron/{cliToken}` | GET | Runs recurring transactions, auto-budgets, exchange rates (if enabled), bill warnings and webhook sending. Params `force=true/false`, `date`. Needs no Passport token | `System/CronController` |
| `/api/v1/recurrences/{id}/trigger`, `/api/v1/rules/{id}/trigger`, `/api/v1/rule-groups/{id}/trigger` | POST | Run a recurrence or rules on demand | `TriggerController`s |
| `/api/v1/rules/{id}/test`, `/rule-groups/{id}/test`, `/rules/validate-expression` | GET | Dry-run rules | |
| `/api/v1/about`, `/about/user` | GET | Version and the current user; the usual connectivity check | `System/AboutController` |
| `/api/v1/configuration[/{key}]` | GET / PUT (admin) | Read app configuration, including `webhook.triggers/responses/deliveries`; set dynamic keys such as `configuration.allow_webhooks` | `System/ConfigurationController` |
| `/api/v1/webhooks/...` | various | See `06-webhooks.md` | `Webhook/*` |

### 6.2 Cron endpoint

`CronController::cron` loops over the matched users. For each one it runs `runRecurring`, `runAutoBudget`, `exchangeRatesCronJob` (only if `enable_external_rates`), `billWarningCronJob` and `webhookCronJob` (`app/Support/Http/Controllers/CronRunner.php`). The response looks like this:

```json
{ "recurring_transactions": [...], "auto_budgets": [...], "exchange_rates": [...],
  "bill_notifications": [...], "webhooks": [{"job_fired":true,"job_succeeded":true,"job_errored":false,"message":"...","user":"1"}] }
```

Each job keeps its own "last fired" timestamp. For example, `WebhookCronjob` skips if it ran less than 600 seconds ago, unless `force=true` **and** the user is an owner.

### 6.3 Duplicate protection and idempotency

**How duplicate protection works.** All of this was traced in code.

1. **Opt-in flag.** `Transaction/StoreRequest::getAll()` reads `error_if_duplicate_hash` (default `false`).
2. **Passed down.** `TransactionGroupFactory` → `TransactionJournalFactory::setErrorOnHash()`.
3. **Every split is hashed.** `TransactionJournalFactory::createJournal()` always sets `import_hash_v2 = hashArray($row)`. The hash is `sha256(json_encode(row))` after removing `import_hash_v2`, `original_source` and `batch_submission`. It is stored as `journal_meta` (`TransactionJournalMeta`) and returned in the transformer as `import_hash_v2`.
4. **The check.** When the flag is true, `errorIfDuplicate()` searches `journal_meta` **including soft-deleted rows** (`withTrashed()`) for the same hash belonging to the same `user_id`. A hit throws `DuplicateTransactionException("Duplicate of transaction #<groupId>.")`.
5. **The response.** `StoreController` turns that into a 422 validation error on `transactions.0.description` (rule `IsDuplicateTransaction`).

**What it does not cover:**

- **No `Idempotency-Key` header or replay cache.** A retried POST without the flag creates a second copy.
- **The hash covers the whole normalized row** (description, amounts, accounts, dates, tags, notes and so on). Two requests that differ in any field are not treated as duplicates.
- **The comparison runs at user level, not user-group level**, because it filters on `transaction_journals.user_id`.
- **Search by external ID is a separate option.** Importers can also call `search/transactions/count?external_identifier=...&include_deleted=true` before posting.

### 6.4 Batch submission

When `batch_submission=true` and the admin setting `enable_batch_processing` (default `true`) is on, these steps happen:

1. `ProcessesNewTransactionGroup` returns early. It does not apply rules, recalculate credit, fire webhooks or recalculate running balances.
2. Journals are stored with `completed = false` (`TransactionJournalFactory` line ~341).
3. A later `POST /api/v1/batch/finish` fires `UserRequestedBatchProcessing`. The same listener then processes all uncompleted journals and marks them completed.

The changelog describes this as `"batch_processing": true`. **The code uses `batch_submission`.**

---

## 7. Example: creating a transaction (split)

### 7.1 Request

Field names and rules come from `app/Api/V1/Requests/Models/Transaction/StoreRequest.php`:

- **Required per split:** `type` (`withdrawal|deposit|transfer|opening-balance|reconciliation`), `date` (date or datetime), `amount` (positive).
- **Accounts:** by `*_id`, or by `*_name` / `*_iban` / `*_number` / `*_bic`. Named expense or revenue accounts are created on the fly (`dynamic_creation_allowed` in `config/firefly.php`).
- **Group title:** required when there is more than one split (`validateGroupDescription`).
- **Same type:** all splits must have the same type (`validateTransactionTypes`).
- **Other fields:** `budget_*`, `category_*`, `bill_*`, `piggy_bank_*`, `tags[]`, `notes` (≤ 32768), `external_id`, `internal_reference`, `external_url`, SEPA fields, six extra date fields, and location (`latitude`, `longitude`, `zoom_level`).

```http
POST /api/v1/transactions HTTP/1.1
Host: firefly.example.com
Authorization: Bearer <personal-access-token>
Accept: application/vnd.api+json
Content-Type: application/json
X-Trace-Id: 3f1c2a9e-7b4d-4c1e-9a2b-1d2e3f4a5b6c

{
  "error_if_duplicate_hash": true,
  "apply_rules": true,
  "fire_webhooks": true,
  "group_title": "Supermarket run",
  "transactions": [
    {
      "type": "withdrawal",
      "date": "2026-11-20T14:05:00+01:00",
      "amount": "42.10",
      "description": "Groceries",
      "currency_code": "EUR",
      "source_id": "1",
      "destination_name": "Albert Heijn",
      "category_name": "Groceries",
      "budget_id": "3",
      "tags": ["weekly"],
      "external_id": "bank-tx-889912",
      "notes": "Split 1 of 2"
    },
    {
      "type": "withdrawal",
      "date": "2026-11-20T14:05:00+01:00",
      "amount": "7.90",
      "description": "Household",
      "source_id": "1",
      "destination_name": "Albert Heijn",
      "category_name": "Household"
    }
  ]
}
```

### 7.2 Success response (200)

`StoreController` does the following in order:

1. Stores the group through `TransactionGroupRepository::store()`, which fires `CreatedSingleTransactionGroup` and `WebhookMessagesRequestSending`.
2. Reloads the group with `GroupCollector->withAPIInformation()`.
3. Enriches it (`TransactionGroupEnrichment`).
4. Serializes it as an `Item` with resource key `transactions`, using `TransactionGroupTransformer::transform()`.

Below is an abridged response. The keys are those returned by `transform()`/`transformTransaction()`. How `id` and `links` are lifted out of `attributes` is Fractal behaviour.

```json
{
  "data": {
    "type": "transactions",
    "id": "1234",
    "attributes": {
      "created_at": "2026-11-20T14:05:12+01:00",
      "updated_at": "2026-11-20T14:05:12+01:00",
      "user": "1",
      "user_group": "1",
      "group_title": "Supermarket run",
      "transactions": [
        {
          "user": "1",
          "transaction_journal_id": "5678",
          "type": "withdrawal",
          "date": "2026-11-20T14:05:00+01:00",
          "order": 0,
          "object_has_currency_setting": true,
          "currency_id": "1", "currency_code": "EUR", "currency_name": "Euro",
          "currency_symbol": "€", "currency_decimal_places": 2,
          "foreign_currency_id": null, "foreign_currency_code": null,
          "primary_currency_id": "1", "primary_currency_code": "EUR",
          "amount": "42.10", "pc_amount": "42.10", "foreign_amount": null,
          "source_balance_after": "957.90", "destination_balance_after": "42.10",
          "source_balance_dirty": false, "destination_balance_dirty": false,
          "description": "Groceries",
          "source_id": "1", "source_name": "Checking", "source_iban": "NL...", "source_type": "Asset account",
          "destination_id": "77", "destination_name": "Albert Heijn", "destination_iban": null, "destination_type": "Expense account",
          "budget_id": "3", "budget_name": "Food",
          "category_id": "9", "category_name": "Groceries",
          "bill_id": null, "bill_name": null, "subscription_id": null, "subscription_name": null,
          "reconciled": false, "notes": "Split 1 of 2", "tags": ["weekly"],
          "internal_reference": null, "external_id": "bank-tx-889912",
          "original_source": "ff3-v6.7.9", "recurrence_id": null,
          "recurrence_total": null, "recurrence_count": null,
          "external_url": null,
          "import_hash_v2": "e3b0c442...<sha256>",
          "sepa_cc": null, "sepa_ct_op": null, "sepa_ct_id": null, "sepa_db": null,
          "sepa_country": null, "sepa_ep": null, "sepa_ci": null, "sepa_batch_id": null,
          "interest_date": null, "book_date": null, "process_date": null,
          "due_date": null, "payment_date": null, "invoice_date": null,
          "longitude": null, "latitude": null, "zoom_level": null,
          "has_attachments": false
        },
        { "transaction_journal_id": "5679", "amount": "7.90", "description": "Household", "...": "..." }
      ]
    },
    "links": {
      "0": { "rel": "self", "uri": "/transactions/1234" },
      "self": "https://firefly.example.com/api/v1/transactions/1234"
    }
  }
}
```

Notes:

- **Amounts are decimal strings, always positive.** The direction comes from `type` and the source/destination (`Steam::positive`). Each group also has `original_source` set server-side to `ff3-v<version>`.
- **Duplicate (422):**
  ```json
  {"message":"Duplicate of transaction #1201.","errors":{"transactions.0.description":["Duplicate of transaction #1201."]}}
  ```
- **A rule deleted the transaction right after creation (410):** `200032: Cannot find transaction...`.

---

## 8. Ecosystem: how external tools integrate

The repo only shows the following. It has **no bank-sync connectors**.

| Tool / provider | What the repo shows |
|---|---|
| **Firefly III Data Importer** (separate app) | UI text: PATs and OAuth clients are how the importer connects. Its OAuth client must be **non-confidential** (`resources/lang/en_US/firefly.php`: `explain_pats`, `profile_oauth_clients_explain`, `profile_oauth_confidential_help`). Changelog: v6.6.1 invalidated all OAuth tokens and clients, and integrations "with Home Assistant, AI-agents or the Firefly III Data Importer must be reconfigured"; "Account validation includes IBANs now, this helps the data importer"; batch processing was added to speed up large imports. The importer's features here are `error_if_duplicate_hash`, `external_id`, `batch_submission`, `search/transactions/count` and IBAN/number-based account matching |
| **Home Assistant**, "AI-agents" | Mentioned as PAT consumers (lang file and changelog) |
| **SimpleFIN** | `.github/security.md` lists it among "user provided URL" fields whose SSRF reports are out of scope. Changelog item: "SimpleFIN conversion fails when account IDs contain only digits" (an importer-side issue). No SimpleFIN code in this repo |
| **Spectre (Salt Edge)** | Only leftover translation keys (`spectre_bank`, `spectre_last_use`, `spectre_status` in `resources/lang/en_US/list.php`) |
| **GoCardless / Nordigen** | No references found in code, config, changelog or docs in this clone |
| **bunq** | A dedicated journal meta field `bunq_payment_id`, accepted on store and update and returned by the transformer and export. Translation `account_at_bunq` |
| **Generic bank metadata** | SEPA fields (`sepa_cc`, `sepa_ct_op`, `sepa_ct_id`, `sepa_db`, `sepa_country`, `sepa_ep`, `sepa_ci`, `sepa_batch_id`), `external_id`, `internal_reference`, `external_url` and six extra dates (`book_date`, `process_date` and others) are first-class split fields. They are the landing zone for importer data |
| **Outbound integrations** | Webhooks (`06-webhooks.md`) and ntfy/Slack notification channels (`config/ntfy-notification-channel.php`, security policy) |

So the design is "core ledger + public REST API + separate satellite apps". Bank connectivity lives entirely in the separate importer and talks to the core only through `/api/v1` with a user's token.

---

## 9. Observations and lessons for our Finance Module

1. **Version the API in the URL from day one, and keep one serializer contract.** Firefly mixes JSON:API resources with plain-array endpoints. Clients have to handle two response shapes. Pick one envelope for all endpoints, including dashboard aggregates.
2. **Design writes around split transactions.** The group + `transactions[]` model with per-split journal IDs on update is flexible. It needs cross-field validators: same type, a group title when there is more than one split, account-type compatibility, and foreign-currency consistency.
3. **Make duplicate protection a first-class part of the API:**
   - Add an `Idempotency-Key` header with a stored response, for safe retries.
   - Add a deterministic content hash, as Firefly does (`import_hash_v2`).
   - Add an `external_id` uniqueness option per source.
   - Scope all of them per tenant (user group), not per user.
   - Firefly's opt-in, user-scoped hash that includes soft-deleted rows is a useful reference.
4. **Use token scopes.** Firefly's PATs grant full access to everything. Define read/write scopes per domain (transactions, budgets, webhooks, admin) and map them to the per-group roles already in `UserRoleEnum`.
5. **Enforce tenant and role checks in one place.** Firefly's `validateUserGroup` is good, but only some controllers use it (27/142). Put it in middleware or a base request so no endpoint is left out. Return 403, not 401, for authorization failures.
6. **Add rate limiting and restrict CORS.** Neither exists in Firefly's API group. Add per-token limits and an allowlist of CORS origins.
7. **Add batch mode for imports.** Deferring rules, webhooks and balance recalculation until `batch/finish` greatly speeds up bulk imports. Make it explicit with a batch ID, instead of a global "uncompleted journals" sweep that mixes concurrent imports.
8. **Use enrichers to avoid N+1 queries.** Firefly's Enrichment classes batch-load computed fields for a whole page. Use the same pattern, but paginate in the database, not by `slice()` on full collections.
9. **Choose whether the cron endpoint is public.** A URL token (`/cron/{token}`) is convenient for external schedulers, but the secret ends up in logs and proxies. Prefer a header-based token or an internal scheduler.
10. **Add a trace ID end to end.** Firefly's `X-Trace-Id` validation and echo is a cheap win. Use it in logs, webhook payloads and error bodies.
11. **Use decimal strings for money and keep direction explicit.** Firefly returns positive decimal strings, and direction comes from type plus source/destination. The `intentional float` fields in insight are a convenience for charts. Do not use floats in any write path.
