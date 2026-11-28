# Firefly III: Webhooks

> Research source: Firefly III shallow clone at commit `e1a90bf` (version `6.7.9`). Every statement below was checked against code in that clone, and paths are relative to the repo root. Where I describe library behaviour (Guzzle, Laravel), I say so. The repo has comments addressed to AI tools (for example in `app/Rules/Webhook/IsValidWebhookUrl.php`). I treated them as data and assessed the code on its own.

---

## 1. Executive summary

- **Webhooks are outbound HTTP POSTs with a JSON body.** They fire when transactions are stored, updated or destroyed, and when budgets or budget limits change. Each webhook belongs to a user (`webhooks.user_id`; a `user_group_id` column exists).
- **Configuration is many-to-many through lookup tables.** Since migration `2025_08_19_180459_create_webhook_details_tables.php`, a webhook links to **triggers**, **responses** and **deliveries** through pivot tables. The lookup tables are seeded from PHP enums. The old single-value columns `trigger`/`response`/`delivery` on `webhooks` are now always set to `1`; `app/Console/Commands/Upgrade/UpgradesWebhooks.php` migrates legacy rows. The API allows up to 10 triggers, exactly 1 response and exactly 1 delivery (JSON is the only delivery format).
- **Pipeline: domain event → stored message → queued send → attempt log.**
  1. Domain events (for example `CreatedSingleTransactionGroup`) reach listeners.
  2. The listeners call `StandardMessageGenerator`. It finds the user's active webhooks matching the trigger (or `ANY`), builds the payload with the same transformers the REST API uses, and saves a `WebhookMessage` row (`sent=false`).
  3. A separate event, `WebhookMessagesRequestSending`, picks up to 5 unsent messages and dispatches a `SendWebhookMessage` job for each (`afterResponse()`).
  4. The job runs `StandardWebhookSender`, which validates the URL, signs the body and POSTs it with Guzzle.
  5. Failures create a `WebhookAttempt` row (`status_code`, `logs`).
- **Signing uses HMAC-SHA3-256**, in Stripe's style:
  - Header: `Signature: t=<unix-ts>,v1=<hex>`.
  - Signed string: `"<ts>.<json-body>"`.
  - Key: the webhook's 24-character random `secret`.
  - **Weaknesses:** the secret is stored in plain text and returned by every `GET /api/v1/webhooks/{id}`. I found no working path that rotates it through the API.
- **Retry logic is minimal.** There is no backoff, no scheduled retry and no dead-letter queue. A failed message is retried only when something else fires `WebhookMessagesRequestSending`:
  - after the next store, update or delete,
  - when the webhook cron job runs (at most every 10 minutes per user),
  - on a 1-in-30 lottery when a web page loads.

  Messages with more than 2 failed attempts are dropped, so there are at most 3 attempts. The `firefly.webhooks.max_attempts` config (`WEBHOOK_MAX_ATTEMPTS`, default 3) is **never read**.
- **SSRF protection is deliberately light:**
  - The URL is checked at create, update and send time (`IsValidWebhookUrl`). It resolves the host to IPv4, **explicitly allows 127.0.0.0/8**, rejects *reserved* ranges, and checks the scheme.
  - Private RFC1918 ranges (10/8, 172.16/12, 192.168/16) are **allowed**.
  - DNS is resolved again by Guzzle, so DNS rebinding is possible.
  - `.github/security.md` says SSRF via webhook URLs is "by design".
- **Defects worth knowing about (verified in code):**
  - The Guzzle `timeout`/`connect_timeout` options are placed inside `headers`, so they are sent as HTTP headers and never applied as timeouts.
  - 3xx responses count as success (`allow_redirects: false`).
  - Successful deliveries leave no attempt record. The receiver's response body is never stored.
  - The budget listener ignores the `fire_webhooks` flag.
  - `STORE_UPDATE_BUDGET_LIMIT` sends the parent **Budget**, not the limit.
  - The payload `version` is `"v0"`.
- **Feature gating:**
  - **Admin setting:** `allow_webhooks`. Default comes from env `ALLOW_WEBHOOKS`, default **false**. Admins change it with `PUT /api/v1/configuration/configuration.allow_webhooks`.
  - **Feature flag:** `firefly.feature_flags.webhooks` (true).
  - When webhooks are disabled, every webhook API endpoint returns 404 ("Webhooks are not enabled.") and nothing is sent. Messages are still *generated*, because the generator does not check the flag.

---

## 2. Data model

### 2.1 Tables

```mermaid
erDiagram
    users ||--o{ webhooks : owns
    webhooks ||--o{ webhook_messages : "has (FK cascade)"
    webhook_messages ||--o{ webhook_attempts : "has (FK cascade)"
    webhooks }o--o{ webhook_triggers : "webhook_webhook_trigger"
    webhooks }o--o{ webhook_responses : "webhook_webhook_response"
    webhooks }o--o{ webhook_deliveries : "webhook_webhook_delivery"

    webhooks {
        int id PK
        int user_id FK
        int user_group_id "added by 2021_08_28_073733_user_groups"
        string title "255, indexed, unique per user (validation)"
        string secret "32, indexed; value = Str::random(24)"
        bool active
        smallint trigger "legacy, now always 1"
        smallint response "legacy, now always 1"
        smallint delivery "legacy, now always 1"
        string url "1024"
        timestamps created_updated_deleted "soft deletes"
    }
    webhook_messages {
        int id PK
        int webhook_id FK
        bool sent
        bool errored
        string uuid "64"
        longtext message "JSON payload (cast json)"
        timestamps created_updated_deleted
    }
    webhook_attempts {
        int id PK
        int webhook_message_id FK
        smallint status_code "0 = no HTTP response"
        longtext logs
        longtext response "never written by sender"
        timestamps created_updated_deleted "soft deletes"
    }
    webhook_triggers {
        bigint id PK
        smallint key "enum value"
        string title "enum name"
    }
```

Sources:

- `database/migrations/2020_11_12_070604_changes_for_v550.php` creates `webhooks`, `webhook_messages` and `webhook_attempts`.
- `database/migrations/2021_08_28_073733_user_groups.php` adds `user_group_id` to `webhooks` and other tables.
- `database/migrations/2025_08_19_180459_create_webhook_details_tables.php` creates the three lookup tables (`id`, `key` smallint, `title` varchar(100), unique `(key,title)`) and three pivots (unique `(webhook_id, x_id)`, FK cascade).
- `database/seeders/WebhookDataSeeder.php` fills the lookup tables from `WebhookTrigger::cases()`, `WebhookResponse::cases()` and `WebhookDelivery::cases()`.

### 2.2 Eloquent models (`app/Models`)

| Model | Notes |
|---|---|
| `Webhook` | `SoftDeletes`; `#[ObservedBy(DeletedWebhookObserver)]`, which deletes the webhook's messages. `belongsToMany` `WebhookTrigger`/`WebhookResponse`/`WebhookDelivery`; `hasMany` `WebhookMessage`. `routeBinder()` resolves only through `auth()->user()->webhooks()`, otherwise `AuthenticationException`. Static helpers `getTriggers()`, `getResponses()` and `getDeliveries()` (+ `...ForValidation`) build lists from the enums |
| `WebhookMessage` | **No `SoftDeletes` trait** (although the table has `deleted_at`), so `delete()` is a hard delete. Casts `message` and `logs` to json, `sent`/`errored` to bool. `#[ObservedBy(DeletedWebhookMessageObserver)]` deletes its attempts. `routeBinder()` checks `message->webhook->user_id === auth user` |
| `WebhookAttempt` | `SoftDeletes`. `routeBinder()` checks ownership through message → webhook → user |
| `WebhookTrigger` / `WebhookResponse` / `WebhookDelivery` | Lookup rows; `key` is cast to int |

Repository `app/Repositories/Webhook/WebhookRepository.php`:

- **`all()`** returns only "upgraded" webhooks (`delivery = response = trigger = 1`).
- **`store()`** creates the row with `secret = Str::random(24)`, then `saveMany` on the pivots. It resolves each trigger, response and delivery **by title** and throws `FireflyException` if one is missing.
- **`update()`** uses `sync()` on the pivots. It regenerates the secret only when `$data['secret'] === true`.
- **`getReadyMessages()`** returns messages with `sent=0`, `errored=0` and ≤ 2 attempts, at most 3.

---

## 3. Triggers, responses, deliveries

### 3.1 Enums

From `app/Enums/WebhookTrigger.php`, `WebhookResponse.php` and `WebhookDelivery.php`:

| Enum | Cases (value) |
|---|---|
| `WebhookTrigger` | `ANY` (50), `STORE_TRANSACTION` (100), `UPDATE_TRANSACTION` (110), `DESTROY_TRANSACTION` (120), `STORE_BUDGET` (200), `UPDATE_BUDGET` (210), `DESTROY_BUDGET` (220), `STORE_UPDATE_BUDGET_LIMIT` (230) |
| `WebhookResponse` | `TRANSACTIONS` (200), `ACCOUNTS` (210), `NONE` (220), `BUDGET` (230), `RELEVANT` (240) |
| `WebhookDelivery` | `JSON` (300). `XML = 200` is commented out |

API clients send the **names** (for example `"STORE_TRANSACTION"`). `GET /api/v1/configuration/webhook.triggers` (and `webhook.responses`, `webhook.deliveries`) returns the name → value maps (`ConfigurationController::getWebhookConfiguration`).

### 3.2 Trigger table: who fires what

| Trigger | Fired by (listener → event) | Object passed to generator | Respects `fire_webhooks`? | Allowed responses (from `config/webhooks.php` `forbidden_responses`) |
|---|---|---|---|---|
| `ANY` | Matches every trigger below (`StandardMessageGenerator::getWebhooks()` uses `whereIn(title, [trigger, 'ANY'])`) | whatever the real trigger passes | as per real trigger | `RELEVANT`, `NONE` only (BUDGET, TRANSACTIONS, ACCOUNTS forbidden). Must be the only trigger (`ValidatesWebhooks`: `only_any_trigger`) |
| `STORE_TRANSACTION` | `Listeners/Model/TransactionGroup/ProcessesNewTransactionGroup` ← `CreatedSingleTransactionGroup` and `UserRequestedBatchProcessing` (skipped while `batchSubmission` is true and batch processing is enabled) | `TransactionGroup` collection | Yes (`flags->fireWebhooks`) | TRANSACTIONS, ACCOUNTS, RELEVANT, NONE (BUDGET forbidden) |
| `UPDATE_TRANSACTION` | `ProcessesUpdatedTransactionGroup` ← `UpdatedSingleTransactionGroup` | `TransactionGroup` collection | Yes | same as above |
| `DESTROY_TRANSACTION` | `ProcessesDestroyedTransactionGroup` ← `DestroyedSingleTransactionGroup` (fired by `TransactionGroupDestroyService` with default flags, so always true) | `TransactionGroup` collection (already soft-deleted) | Yes (always true on that path) | same as above |
| `STORE_BUDGET` | `Listeners/Model/Budget/ProcessesBudgets` ← `CreatedBudget` | `Budget` | **No.** The event has `createWebhookMessages` set from `fire_webhooks`, but the listener never checks it | BUDGET, RELEVANT, NONE (TRANSACTIONS, ACCOUNTS forbidden) |
| `UPDATE_BUDGET` | `ProcessesBudgets` ← `UpdatedBudget` | `Budget` | **No** (same) | same |
| `DESTROY_BUDGET` | `ProcessesBudgets` ← `DestroyingBudget` (from `BudgetDestroyService`) | `Budget` | n/a | same |
| `STORE_UPDATE_BUDGET_LIMIT` | `Listeners/Model/BudgetLimit/ProcessesBudgetLimits` ← `CreatedBudgetLimit`, `UpdatedBudgetLimit`, `DestroyedBudgetLimit` | **the parent `Budget`**, not the `BudgetLimit` | Yes (`event->createWebhookMessages`) | same as budget triggers |

Listeners are found by Laravel event discovery (`bootstrap/app.php` → `withEvents(discover: [app/Listeners])`). Most of them implement `ShouldQueue`. The default queue connection is `sync` (`config/queue.php`), so unless the operator sets `QUEUE_CONNECTION`, they run inline in the request.

`config/webhooks.php` also defines `force_relevant_response`, a map from each trigger to related triggers. **Nothing in `app/` reads it.**

### 3.3 Response types: what goes in `content`

`StandardMessageGenerator::generateMessage()` and `getRelevantResponse()` decide this:

| Response | Object | `content` |
|---|---|---|
| `TRANSACTIONS` | `TransactionGroup` | `TransactionGroupTransformer::transformObject($group)`: `{id, created_at, updated_at, user, group_title, transactions:[...], links}`. This is a **model-based** variant whose field set differs from the API's `transform()` (no `user_group`, no `primary_currency_*`, no `pc_*`, no balances, no location) |
| `ACCOUNTS` | `TransactionGroup` | Array of `AccountTransformer::transform()` for every distinct account in the group's journals, enriched with `AccountEnrichment` |
| `BUDGET` | `Budget` / `BudgetLimit` | `BudgetTransformer::transform()` (enriched). The `BudgetLimit` branch exists but is never reached, because the limit listener passes the Budget |
| `RELEVANT` | any | Resolves to `TRANSACTIONS` for groups and `BUDGET` for budgets and limits. Other classes throw |
| `NONE` | any | `[]` (notification only) |

Only `$webhook->webhookResponses()->first()` is used. The API limits responses to `max:1`, so this is consistent.

---

## 4. Message generation

### 4.1 Payload envelope

Built in `app/Generator/Webhook/StandardMessageGenerator.php` and saved by `app/Factory/WebhookMessageFactory.php` (`sent=false`, `errored=false`, `uuid`, `message=$data`):

```json
{
  "uuid": "9b0a4c7e-5d1f-4e7b-8a52-1f2c3d4e5f60",
  "user_id": 1,
  "user_group_id": 1,
  "trigger": "STORE_TRANSACTION",
  "response": "TRANSACTIONS",
  "url": "https://hooks.example.com/firefly",
  "version": "v0",
  "content": {
    "id": 1234,
    "created_at": "2026-11-20T14:05:12+01:00",
    "updated_at": "2026-11-20T14:05:12+01:00",
    "user": 1,
    "group_title": "Supermarket run",
    "transactions": [
      {
        "user": 1,
        "transaction_journal_id": "5678",
        "type": "withdrawal",
        "date": "2026-11-20T14:05:00+01:00",
        "order": 0,
        "currency_id": "1", "currency_code": "EUR", "currency_symbol": "€", "currency_decimal_places": 2,
        "foreign_currency_id": "", "foreign_currency_code": null,
        "amount": "42.10", "foreign_amount": null,
        "description": "Groceries",
        "source_id": "1", "source_name": "Checking", "source_iban": "NL...", "source_type": "Asset account",
        "destination_id": "77", "destination_name": "Albert Heijn", "destination_iban": null, "destination_type": "Expense account",
        "budget_id": "3", "budget_name": "Food",
        "category_id": "9", "category_name": "Groceries",
        "bill_id": "", "bill_name": null,
        "reconciled": false, "notes": null, "tags": ["weekly"],
        "internal_reference": null, "external_id": "bank-tx-889912",
        "original_source": "ff3-v6.7.9", "recurrence_id": null, "bunq_payment_id": null,
        "import_hash_v2": "…",
        "sepa_cc": null, "...": "..."
      }
    ],
    "links": [{ "rel": "self", "uri": "/transactions/1234" }]
  }
}
```

Notes:

- **`response`** is the *configured* title, so it can be `"RELEVANT"` even though the content was resolved to transactions.
- **`trigger`** is the trigger that actually fired, even when the webhook was subscribed through `ANY`.
- **`version`** comes from the generator's `$version = 0`, so it is `"v0"`. The sender and signature generator both report version 1.
- **`url`** contains the destination URL inside the body.
- **Empty-string IDs.** Values such as `foreign_currency_id`/`bill_id` are built with `(string) $x['id']`, so a null becomes `""` in this variant. I inferred this from the cast in `transformJournal`.
- **User attribution.** The generator only handles `Budget`, `BudgetLimit` and `TransactionGroup` for `user_id`/`user_group_id`. Any other class logs an error and creates no message.

### 4.2 Webhook selection

`getWebhooks()` (used when the caller does not pass a specific webhook):

```php
$this->user->webhooks()
  ->leftJoin('webhook_webhook_trigger', ...)->leftJoin('webhook_triggers', ...)
  ->where('active', true)
  ->whereIn('webhook_triggers.title', [$this->trigger->name, WebhookTrigger::ANY->name])
  ->get(['webhooks.*']);
```

Selection is by **user**, not user group. Inactive webhooks are skipped. A webhook generates one message **per object**. A group with three splits gives one message, because the object is the group.

---

## 5. Delivery

### 5.1 Who sends, and when

`WebhookMessagesRequestSending` is an empty event; it carries no user and no message IDs. It is fired from these places:

| Fired from | File |
|---|---|
| After creating a group | `app/Repositories/TransactionGroup/TransactionGroupRepository.php` (store) |
| After updating via API | `app/Api/V1/Controllers/Models/Transaction/UpdateController.php` |
| After destroying a group | `app/Services/Internal/Destroy/TransactionGroupDestroyService.php` |
| Budget and budget-limit repository writes | `app/Repositories/Budget/BudgetRepository.php`, `BudgetLimitRepository.php` |
| Web UI bulk, mass-edit, convert and clone | `app/Http/Controllers/Transaction/{BulkController,MassController,ConvertController}.php`, `app/Services/Internal/Update/GroupCloneService.php` |
| Manual trigger endpoint | `app/Api/V1/Controllers/Webhook/ShowController::triggerTransaction` |
| Cron | `app/Support/Cronjobs/WebhookCronjob.php` (via `/api/v1/cron/{token}` or `artisan firefly-iii:cron`, `app/Console/Commands/Tools/Cron.php`) |
| **Lottery**: 1-in-30 chance on any authenticated web page load | `app/Http/Controllers/Controller.php` (`if (7 === random_int(1, 30))`) |

The only listener, `app/Listeners/Model/Webhook/SendsWebhookMessages.php` (`ShouldQueue`), does the following:

1. Returns early if `firefly.feature_flags.webhooks` is false or the `allow_webhooks` app configuration is false.
2. Selects **all users'** messages with `sent = false` (errored ones included), keeps those with `≤ 2` attempts, and takes the **first 5** (`splice(0, 5)`).
3. For each one, sets `sent = true` and saves it (an optimistic "claim"), then `SendWebhookMessage::dispatch($message)->afterResponse()`.
4. **Housekeeping:** deletes messages with `sent = true` that are older than 14 days. Errored or unsent messages are never cleaned up automatically.

`app/Jobs/SendWebhookMessage.php` (`ShouldQueue`, `SerializesModels`) resolves `WebhookSenderInterface` and calls `send()`. Bindings in `app/Providers/FireflyServiceProvider.php`:

```php
$this->app->bind(MessageGeneratorInterface::class, StandardMessageGenerator::class);
$this->app->bind(SignatureGeneratorInterface::class, Sha3SignatureGenerator::class);
$this->app->bind(WebhookSenderInterface::class, StandardWebhookSender::class);
```

### 5.2 `StandardWebhookSender::send()` step by step

`app/Services/Webhook/StandardWebhookSender.php`:

1. Resolve the signature generator. Set `message->sent = true` and save.
2. **Re-validate the URL** with `IsValidWebhookUrl` (`Validator::make(...)->validate()`). On failure a `ValidationException` is thrown out of `send()`. The message stays `sent=true, errored=false`, no attempt is recorded, and it is never retried.
3. Generate the signature. On `FireflyException` (for example the webhook was deleted), record an attempt (`status_code 0`, `logs "Exception: ..."`), set `errored=true, sent=false` and return.
4. `json_encode($message->message)`. On error, record an attempt (`"Json error: ..."`), set `errored=true, sent=false` and return.
5. POST with Guzzle:
   ```php
   $options = [
     'body' => $json,
     'allow_redirects' => false,
     'headers' => [
       'Content-Type' => 'application/json',
       'Accept' => 'application/json',
       'Signature' => $signature,
       'connect_timeout' => 3.14,          // <-- inside headers
       'User-Agent' => sprintf('FireflyIII/%s', config('firefly.version')),
       'timeout' => 10,                    // <-- inside headers
     ],
   ];
   ```
   **Defect:** `connect_timeout` and `timeout` are Guzzle *request options*. Inside `headers` they are sent as literal HTTP headers (`connect_timeout: 3.14`, `timeout: 10`), so Guzzle keeps its defaults. In Guzzle, the defaults for both are 0, meaning wait indefinitely (library behaviour). A slow receiver can therefore hold a worker, or the request when sending is `sync`/`afterResponse`.
6. On `ConnectException`/`RequestException`, set `errored=true, sent=false`. Record an attempt with `status_code` = the response status if there is one (else 0) and `logs` = exception message plus stack trace. The response body is logged to the app log but **not saved** to `webhook_attempts.response`.
7. On success, set `sent=true` and log the status code and response body. **No attempt row is written for successful deliveries.**

HTTP semantics that follow (Guzzle defaults, `http_errors=true`):

- **2xx:** success.
- **4xx/5xx:** `RequestException`, so failure plus an attempt row.
- **3xx:** not followed (`allow_redirects=false`) and not an exception, so it counts as **success**.

### 5.3 Signature

`app/Helpers/Webhook/Sha3SignatureGenerator.php`:

```php
$timestamp = Carbon::now()->getTimestamp();
$payload   = sprintf('%s.%s', $timestamp, $json);              // json_encode($message->message)
$signature = hash_hmac('sha3-256', $payload, (string) $message->webhook->secret);
return sprintf('t=%s,v%d=%s', $timestamp, 1, $signature);       // header "Signature"
```

- **Header format:** `Signature: t=1763647512,v1=4f9c…` (hex-encoded HMAC-SHA3-256).
- **Signed string:** `<unix seconds>.<exact JSON body>`. The sender encodes the body separately with the same `Safe\json_encode(..., JSON_THROW_ON_ERROR)`, so the bytes match.
- **The timestamp is regenerated on each send**, so retries get a fresh `t`. That lets receivers apply a freshness window, but the payload's `uuid` stays the same.
- **The secret** is `Str::random(24)`, stored in plain text in `webhooks.secret` (varchar 32) and returned in the API (`WebhookTransformer` → `secret`).
- **Rotating the secret.** `WebhookRepository::update()` rotates only when `secret === true`, but `Webhook/UpdateRequest::getData()` forwards only `title`, `active`, `url`, `triggers`, `responses` and `deliveries`. The v3 UI (`resources/assets/v3/js/pages/webhooks/show.js`) sends `PUT {secret: "anything"}` to reset it. I could not find a path through the API code where that rotates the secret: the field is not forwarded, and `triggers`, `responses` and `deliveries` are `required` on update.

Receiver-side check (pseudo-code):

```python
t, v1 = parse(header["Signature"])        # "t=...,v1=..."
expected = hmac_sha3_256(secret, f"{t}.{raw_body}").hexdigest()
assert hmac.compare_digest(expected, v1) and abs(now - int(t)) < 300
dedupe_on(json.loads(raw_body)["uuid"])
```

### 5.4 Retries and attempt accounting

```mermaid
stateDiagram-v2
    [*] --> Pending: generator stores message (sent=false, errored=false)
    Pending --> Claimed: SendsWebhookMessages sets sent=true, dispatches job
    Claimed --> Delivered: HTTP 2xx/3xx (no attempt row)
    Claimed --> Failed: connect error / 4xx / 5xx / signature / JSON error\n(attempt row, sent=false, errored=true)
    Claimed --> Stuck: URL re-validation throws\n(sent=true, errored=false, no attempt)
    Failed --> Claimed: next WebhookMessagesRequestSending\nif attempts <= 2
    Failed --> Abandoned: attempts >= 3 (filtered out forever)
    Delivered --> Purged: sent=true & created_at < now-14d
```

- **Retry timing** depends on the next `WebhookMessagesRequestSending` event: another write, the cron job (≥ 10 minutes apart per user unless forced by an owner), or the 1-in-30 page-load lottery. There is no exponential backoff and no `retry_after`.
- **Maximum attempts** is effectively 3, because of the hard-coded `<= 2` filter. `config('firefly.webhooks.max_attempts')` is not used anywhere.
- **Throughput** is at most 5 messages per event (3 per manual submit). The selection is global (`WebhookMessage::query()`), so one user's backlog delays everyone else.
- **`POST /webhooks/{id}/submit`** uses `getReadyMessages()`. That excludes `errored` messages, so manual submit does **not** retry failures. It also does not set `sent=true` before dispatch, which allows double sends if a cron runs at the same time.
- **Ordering.** Messages are not processed in a guaranteed order: the query has no `ORDER BY`.

---

## 6. End-to-end sequence

```mermaid
sequenceDiagram
    autonumber
    participant API as API client
    participant SC as Transaction StoreController
    participant Repo as TransactionGroupRepository
    participant L1 as ProcessesNewTransactionGroup (listener)
    participant Gen as StandardMessageGenerator
    participant DB as DB (webhook_messages / attempts)
    participant L2 as SendsWebhookMessages (listener)
    participant Job as SendWebhookMessage (job, afterResponse)
    participant Snd as StandardWebhookSender
    participant Sig as Sha3SignatureGenerator
    participant RX as Receiver URL

    API->>SC: POST /api/v1/transactions {fire_webhooks:true}
    SC->>Repo: store($data)
    Repo->>Repo: TransactionGroupFactory.create()
    Repo-)L1: event CreatedSingleTransactionGroup(flags, objects)
    alt batchSubmission && enable_batch_processing
        L1-->>L1: return (deferred until POST /batch/finish)
    else normal
        L1->>L1: rules, credit recalculation
        L1->>Gen: setUser, setTrigger(STORE_TRANSACTION), setObjects(groups)
        Gen->>DB: select active webhooks where trigger in (STORE_TRANSACTION, ANY)
        loop each webhook x each group
            Gen->>Gen: build envelope + content (Transformer)
            Gen->>DB: INSERT webhook_messages (sent=0, errored=0, uuid, message)
        end
    end
    Repo-)L2: event WebhookMessagesRequestSending
    L2->>L2: check feature flag + allow_webhooks
    L2->>DB: select sent=0, attempts<=2, take 5
    loop each message
        L2->>DB: UPDATE sent=1 (claim)
        L2-)Job: dispatch()->afterResponse()
    end
    L2->>DB: DELETE sent=1 older than 14 days
    SC-->>API: 200 JSON:API transaction
    Job->>Snd: send()
    Snd->>DB: sent=1
    Snd->>Snd: IsValidWebhookUrl (resolve host, IP + scheme checks)
    Snd->>Sig: generate(message)
    Sig-->>Snd: "t=<ts>,v1=<hmac-sha3-256>"
    Snd->>RX: POST JSON body, headers Signature, User-Agent FireflyIII/x.y.z
    alt 2xx / 3xx
        RX-->>Snd: response
        Snd->>DB: sent=1 (no attempt row)
    else error / 4xx / 5xx
        RX-->>Snd: error
        Snd->>DB: sent=0, errored=1, INSERT webhook_attempts(status_code, logs)
        Note over DB,L2: retried on the next WebhookMessagesRequestSending, up to 3 attempts total
    end
```

---

## 7. Management API

All routes are in `routes/api.php` under prefix `v1/webhooks`, namespace `Api\V1\Controllers\Webhook`, behind `auth:api`. Every action first checks `allow_webhooks` and returns **404 "Webhooks are not enabled."** when it is off. Actions are written to the `audit` log channel. None of these controllers call `validateUserGroup` (scoping is per user through `routeBinder`), even though the role enum defines `READ_WEBHOOKS` and `MANAGE_WEBHOOKS`.

| Method | Path | Controller@action | Behaviour |
|---|---|---|---|
| GET | `/api/v1/webhooks` | `ShowController@index` | Paginated (in-memory slice), enriched (`WebhookEnrichment` adds `triggers`/`responses`/`deliveries` titles). Resource type `webhooks` |
| POST | `/api/v1/webhooks` | `StoreController@store` | Body: `title` (required, unique per user), `active`, `url` (required, `url:<valid_url_protocols>` + `IsValidWebhookUrl`), `triggers[]` (1–10), `responses[]` (exactly 1), `deliveries[]` (exactly 1). Singular `trigger`/`response`/`delivery` are `prohibited`. `ValidatesWebhooks` checks that `ANY` is alone and that the trigger/response pair is allowed. Returns the webhook **including `secret`** |
| GET | `/api/v1/webhooks/{webhook}` | `ShowController@show` | Includes `secret` |
| PUT | `/api/v1/webhooks/{webhook}` | `UpdateController@update` | Same fields; `triggers`, `responses` and `deliveries` are required. URL also checked with `uniqueExistingWebhook` |
| DELETE | `/api/v1/webhooks/{webhook}` | `DestroyController@destroy` | Deletes messages (query-builder delete; attempts removed by the FK cascade) and soft-deletes the webhook. 204 |
| POST | `/api/v1/webhooks/{webhook}/submit` | `SubmitController@submit` | Dispatches up to 3 "ready" (unsent, not errored, ≤ 2 attempts) messages for this webhook. 204 if there are none, otherwise an empty 200 |
| POST | `/api/v1/webhooks/{webhook}/trigger-transaction/{transactionGroup}` | `ShowController@triggerTransaction` | **Test/replay**: for each trigger configured on the webhook, generates a message for the given group aimed only at this webhook, then fires `WebhookMessagesRequestSending`. 204 |
| GET | `/api/v1/webhooks/{webhook}/messages` | `MessageController@index` | Paginated `webhook_messages` (`id`, `sent`, `errored`, `webhook_id`, `uuid`, `message`) |
| GET | `/api/v1/webhooks/{webhook}/messages/{webhookMessage}` | `MessageController@show` | Error `200040` if the message does not belong to the webhook |
| DELETE | `/api/v1/webhooks/{webhook}/messages/{webhookMessage}` | `DestroyController@destroyMessage` | Hard delete (the model has no `SoftDeletes`); the observer deletes attempts |
| GET | `/api/v1/webhooks/{webhook}/messages/{webhookMessage}/attempts` | `AttemptController@index` | Paginated attempts (`status_code`, `logs`, `response`) |
| GET | `/api/v1/webhooks/{webhook}/messages/{webhookMessage}/attempts/{webhookAttempt}` | `AttemptController@show` | Error `200041` on mismatch |
| DELETE | `/api/v1/webhooks/{webhook}/messages/{webhookMessage}/attempts/{webhookAttempt}` | `DestroyController@destroyAttempt` | Soft delete |

Related endpoints:

- **`GET /api/v1/configuration/webhook.triggers|webhook.responses|webhook.deliveries`** returns the enum maps.
- **`PUT /api/v1/configuration/configuration.allow_webhooks`** (admin, `api-admin`) turns webhooks on or off for the whole instance.
- **Per-request opt-out:** `fire_webhooks: false` on transaction store/update and on budget-limit store/update. Budget store/update also accept the field, but see §3.2.
- **Web UI:** `routes/web.php` (prefix `webhooks`, controllers `app/Http/Controllers/Webhooks/*`) plus v3 JS pages `resources/assets/v3/js/pages/webhooks/{index,show}.js` use the same API.

Example create request:

```http
POST /api/v1/webhooks
Authorization: Bearer <PAT>
Content-Type: application/json
Accept: application/vnd.api+json

{
  "title": "Push new transactions to ERP",
  "active": true,
  "url": "https://erp.example.com/hooks/firefly",
  "triggers": ["STORE_TRANSACTION", "UPDATE_TRANSACTION", "DESTROY_TRANSACTION"],
  "responses": ["TRANSACTIONS"],
  "deliveries": ["JSON"]
}
```

Response (abridged; attribute keys from `WebhookTransformer`):

```json
{
  "data": {
    "type": "webhooks", "id": "4",
    "attributes": {
      "created_at": "...", "updated_at": "...", "active": true,
      "title": "Push new transactions to ERP",
      "secret": "kq3V…24 chars…",
      "triggers": ["STORE_TRANSACTION","UPDATE_TRANSACTION","DESTROY_TRANSACTION"],
      "deliveries": ["JSON"], "responses": ["TRANSACTIONS"],
      "url": "https://erp.example.com/hooks/firefly"
    },
    "links": { "0": {"rel":"self","uri":"/webhooks/4"}, "self": "https://host/api/v1/webhooks/4" }
  }
}
```

---

## 8. Security review

| Concern | What the code does | Assessment |
|---|---|---|
| **Authentication of payloads** | HMAC-SHA3-256 over `ts.body` with a per-webhook secret; `Signature: t=…,v1=…` | Sound design, modeled on Stripe. SHA3 is less common in receiver SDKs than SHA-256, so integrators must check their language supports it. The secret has about 143 bits of entropy (24 alphanumeric characters) |
| **Secret handling** | Stored in plain text; returned on every GET/list; rotation not reachable through the API (see §5.3) | Weak. Show it once, store it encrypted, offer a rotate endpoint with an overlap window |
| **SSRF: URL validation** (`app/Rules/Webhook/IsValidWebhookUrl.php`, at create, update **and** send) | (1) `parse_url` host; (2) `gethostbyname()` (IPv4 only); (3) **if the IP is in 127.0.0.0/8 → accept immediately** (also skips the scheme check); (4) reject if `filter_var(..., FILTER_FLAG_NO_RES_RANGE)` fails (reserved ranges such as 0/8, 169.254/16, 240/4); (5) scheme must start with one of `valid_url_protocols` (default `http,https,ftp,ftps,mailto,abacusfiiiapp`) | **Private ranges are allowed** (no `FILTER_FLAG_NO_PRIV_RANGE`). Loopback is allowed on purpose. **DNS rebinding / TOCTOU**: the check resolves once, Guzzle resolves again. Unresolvable hosts fail, because `gethostbyname` returns the input string and `filter_var` rejects it. `.github/security.md` says SSRF via webhook URLs is "by design … users may set up any URL they want"; the changelog says "some reserved ranges are now blocked". Re-validating at send time does help when a DNS record changes after creation |
| **Redirects** | `allow_redirects => false` | Good: stops redirect-based SSRF. But 3xx counts as success |
| **Timeouts / resource exhaustion** | Timeouts placed in `headers` by mistake, so none apply | A slow or hanging endpoint can block the worker or request (bug) |
| **Response data stored** | Only the status code and exception logs (with stack traces) | Low SSRF data-exfiltration risk through the API, because response bodies are not stored. Stack traces in `logs` are visible to the webhook owner through the attempts endpoint |
| **Tenant isolation** | `routeBinder` checks the owner for webhook, message and attempt; generator selects by user | OK per user. Webhooks are not shared within a user group. The global send queue is not partitioned per tenant |
| **Replay protection** | Timestamp in the signature + `uuid` in the body | Receivers must enforce both; Firefly sends no `Idempotency-Key`/`Webhook-Id` header |
| **Instance kill switch** | `allow_webhooks` (admin) + feature flag | Good operational control; but messages are still generated while it is disabled |

---

## 9. Lessons for our Finance Module

1. **Keep the outbox pattern, and make it a real one.** Firefly's split into *message* (immutable payload, `uuid`) and *attempt* (one row per delivery try) is the right model. Write the message in the **same DB transaction** as the domain change. Run a dedicated worker that claims rows with `SELECT … FOR UPDATE SKIP LOCKED` or a `claimed_at` lease, instead of the flag-flip in `SendsWebhookMessages`.
2. **Use explicit retry scheduling.** Store `next_attempt_at`, `attempt_count` and `max_attempts`, with exponential backoff and jitter (for example 1m, 5m, 30m, 2h, 12h). Move a message to a `dead` state and alert the owner after that. Do not rely on unrelated user activity, such as a page-load lottery, to trigger retries.
3. **Record every attempt, including successes.** Store the status code, latency, truncated response body and headers, and the request signature timestamp. Firefly writes no attempt row for successes and drops response bodies, which makes support work harder.
4. **Set strict HTTP semantics:**
   - Success means 2xx only.
   - Set real connect and read timeouts (for example 3s and 10s), passed as client options, not headers.
   - Do not follow redirects.
   - Cap the response size you read.
5. **Use a standard signature header.** Keep `t=…,v1=…`. Consider HMAC-SHA256 for compatibility with receiver tools, or follow the Standard Webhooks spec (`webhook-id`, `webhook-timestamp`, `webhook-signature`). Add a `Webhook-Id` header equal to the message UUID so receivers can deduplicate. Allow two active secrets during rotation.
6. **Handle secrets properly:**
   - Show the secret once on creation, and store it encrypted (not hashed, because the server needs it to sign).
   - Provide `POST /webhooks/{id}/rotate-secret`.
   - Never return the secret in list or GET responses.
7. **Version the payload and keep one schema.** Firefly sends `"version": "v0"`, and its webhook payload (`transformObject`) has different fields from the REST resource (`transform`). Reuse the exact public API representation and version it (`"api_version": "1"`, `"event": "transaction.created"`), so receivers can reuse API models.
8. **Use a richer event catalogue with dotted names.** Firefly covers transactions and budgets only. A finance module will probably need accounts, bills/subscriptions, recurring runs, budget-limit breaches, rule hits, import batch completed and reconciliation done. Allow wildcard subscriptions (`transaction.*`), but always send the concrete event name, as Firefly does with `trigger`.
9. **Respect opt-out flags everywhere.** Firefly's budget listener ignores `fire_webhooks`. Centralize the "should emit?" decision in one dispatcher so it cannot drift.
10. **Lock down URLs by default and relax them through configuration.** For a multi-tenant or SaaS deployment:
    - Block loopback, private, link-local and metadata ranges (IPv4 **and** IPv6).
    - Pin the resolved IP for the actual connection to stop DNS rebinding.
    - Require HTTPS.
    - Let self-hosted admins add exceptions with an allowlist (CIDRs or hostnames), not a blanket allow.
11. **Scope webhooks to tenant and role.** Store webhooks per *user group*, check `READ_WEBHOOKS`/`MANAGE_WEBHOOKS` roles (Firefly defines them but does not enforce them on these endpoints), and partition the delivery queue per tenant so one noisy tenant cannot starve the others.
12. **Ship good test tooling.** Firefly's `trigger-transaction/{group}` (replay an object to one webhook) and the messages/attempts browsing endpoints are useful. Add a "send test ping" event, a "redeliver message" endpoint that also works for failed messages (Firefly's `submit` skips errored messages), and a receiver-side verification snippet in the docs.
13. **Set clear retention.** Firefly deletes *sent* messages after 14 days and keeps failed ones forever. Define retention for both, and make it configurable.
14. **Batch-friendly emission.** Firefly holds webhooks during batch imports (`batch_submission`) and emits them on `batch/finish`. Keep this, but tie it to an explicit batch ID. Consider sending one summary event (`import.batch.completed` with counts and IDs) instead of thousands of per-transaction messages.
