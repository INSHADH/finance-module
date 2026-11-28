# 12 — Audit Trail, Data Integrity and Operations in Firefly III

> Source: Firefly III shallow clone, commit `e1a90bf` (Nov 2026). Paths are relative to the repository root. Every statement below was checked in code. Points that are inferences are marked as such.

---

## Executive summary

- **Firefly III has two separate "audit" mechanisms, and neither is a compliance-grade audit trail.**
  1. **Audit Log Entries (ALE)**: a database table `audit_log_entries` (migration `2022_10_01_210238_audit_log_entries.php`, model `app/Models/AuditLogEntry.php`). Each row is a polymorphic *auditable* and *changer* plus `action`, `before` and `after` (JSON text). It is written only for **transaction journals and groups**, only for a fixed set of field changes, and mostly when **rules** change data. It is shown on the transaction page with the caption "Not all events are recorded as audit log entries." Entries are soft-deletable and are deleted together with their journal.
  2. **Audit log channel**: a Monolog channel `audit` (`config/logging.php`), used at about 199 call sites (`Log::channel('audit')`). `app/Support/Logging/AuditProcessor.php` prefixes each message with IP, user e-mail, HTTP method and URL. It is **off by default** (`AUDIT_LOG_LEVEL=emergency` in `.env.example`). When enabled, it writes rotating files (90 days), stdout, syslog, errorlog or Papertrail.
- **Integrity is maintained after the fact by roughly 75 Artisan commands** in `app/Console/Commands/{Correction,Integrity,Upgrade,System,Tools,Export,Explain}`. They are orchestrated by `firefly-iii:upgrade-database`, which runs migrations and seeds, then versioned data upgrades, then `firefly-iii:correct-database` (about 32 repair commands), then `firefly-iii:report-integrity`. It runs automatically on `composer update` (`post-update-cmd`).
- **Data upgrades are idempotent through configuration flags.** Each `upgrade:NNN-*` command checks and sets a boolean row in the `configuration` table (for example `640_upgrade_webhooks`, `620_pc_amounts`). `--force` re-runs it.
- **Repairs mutate financial data silently**, and some of them hard-delete it. Examples: forcing the destination amount to equal −source (`correction:uneven-amounts`), deleting zero-amount journals, `forceDelete()` on one-sided journals, and multiplying stored budget and bill amounts by −1 (`correction:amounts`). These changes go to console output and the log, not to the ALE table.
- **Deletion model:** most financial models use `SoftDeletes`. A purge API (`DELETE /v1/data/purge`) force-deletes trashed rows. A bulk-destroy API (`DELETE /v1/data/destroy?objects=…`) wipes whole object classes. User deletion relies on DB cascades. **No retention lock exists**. A code finding for the purge endpoint is described in §4.2.
- **Operations:** CSV export (CLI and API, with formula-injection escaping), `/health` (DB ping), Laravel's `/up`, `/v1/about`, a rich `/debug` page, a cron endpoint protected by a token, error e-mails to the site owner with rate limiting, and `.env.example` / `nginx_app.conf` deployment hints.
- **Lessons for the Finance Module:** posted entries must be **immutable** (reverse, never edit or delete). Build the audit trail as an **append-only, tamper-evident, tenant-scoped event log** that captures *who actually acted* (user, API client, rule, system job), *on whose behalf*, from where, and why. Run integrity checks (trial balance = 0, sub-ledger = control account) as **continuous detective controls that alert**, not as repairs that rewrite history.

---

## 1. Audit Log Entries (database)

### 1.1 Schema

`database/migrations/2022_10_01_210238_audit_log_entries.php`:

| Column | Type | Notes |
|---|---|---|
| `id` | bigint | |
| `created_at`, `updated_at` | timestamps | `updated_at` exists, so rows can be updated |
| `deleted_at` | soft delete | model uses `SoftDeletes` |
| `auditable_id`, `auditable_type` | int + string | polymorphic target. In practice `TransactionJournal` or `TransactionGroup` |
| `changer_id`, `changer_type` | int + string | polymorphic actor. In practice `FireflyIII\User` or `FireflyIII\Models\Rule` |
| `action` | string(255) | for example `update_amount` |
| `before`, `after` | text, nullable | cast to `array` (JSON) in the model |

**Not captured:** tenant (`user_group_id`), IP address, user agent, request or correlation id, reason or comment, source (UI / API / rule / cron), hash or signature. No foreign keys or indexes are defined for the polymorphic columns.

### 1.2 Write path

```mermaid
sequenceDiagram
    participant S as JournalUpdateService / GroupUpdateService / RuleAction
    participant EV as Event TransactionGroupRequestsAuditLogEntry(changer, auditable, field, before, after)
    participant L as StoresAuditLogEntry (ShouldQueue, auto-discovered)
    participant R as ALERepository::store()
    participant DB as audit_log_entries
    S->>EV: event(...)
    EV->>L: handle()
    L->>L: skip if before/after both empty strings, both empty arrays, identical, or equal Carbon dates
    L->>L: Carbon -> ISO-8601
    L->>R: store(array)
    R->>DB: insert (associate auditable & changer morphs)
```

- Event: `app/Events/Model/TransactionGroup/TransactionGroupRequestsAuditLogEntry.php`
- Listener: `app/Listeners/Model/TransactionGroup/StoresAuditLogEntry.php`, `implements ShouldQueue`. The default queue is `sync` (`config/queue.php`), so with an async queue the audit write becomes **eventually consistent** and can be lost if the worker fails.
- Repository: `app/Repositories/AuditLogEntry/ALERepository.php` with `store()`, `getForObject()`, `getForId()`

### 1.3 What is audited

**Manual or API edits** go through `app/Services/Internal/Update/JournalUpdateService.php` and `GroupUpdateService.php`:

| Action | Trigger | before / after |
|---|---|---|
| `update_group_title` | group title changed | old / new title |
| `update_description`, `update_date`, `update_order` | `updateField()` for these three fields | old / new value |
| `update_amount` | amount changed | `{currency_symbol, decimal_places, amount}` both sides |
| `update_foreign_amount` | foreign amount changed | same structure |

**Rule-engine edits** go through `app/TransactionRules/Actions/*` (37 action classes). The changer is the `Rule`.

| Action(s) | Rule actions |
|---|---|
| `add_tag`, `clear_tag`, `clear_all_tags` | AddTag, RemoveTag, RemoveAllTags |
| `set_budget`, `clear_budget`, `set_category`, `clear_category`, `set_bill` | SetBudget, ClearBudget, SetCategory, ClearCategory, LinkToBill |
| `update_description`, `update_notes`, `clear_notes` | Set/Append/Prepend Description and Notes, Move* actions |
| `set_source`, `set_destination`, `switch_accounts` | SetSource/DestinationAccount, …ToCashAccount, SwitchAccounts |
| `update_transaction_type` | ConvertToDeposit, ConvertToWithdrawal, ConvertToTransfer |
| `update_amount` | SetAmount |
| `add_to_piggy`, `remove_from_piggy` | UpdatePiggyBank |
| `delete_group`, `delete_journal` | DeleteTransaction |

**Not audited in ALE:**

- creation of transactions
- manual or API deletion
- manual changes to category, budget, tags, notes, accounts, currency, bill, meta fields or attachments
- any change to accounts, budgets, bills, rules, users, roles, memberships or configuration
- the repair commands described in §3

### 1.4 Findings in the code

1. **Deletion entries are never stored.** `DeleteTransaction` emits `delete_group` / `delete_journal` with `before = null, after = null`, and `RemoveAllTags` emits `clear_all_tags` with null/null. The listener's first guard (`!is_array(before) && !is_array(after) && '' === trim(before) && '' === trim(after)`) returns early for null/null. The most important events are therefore dropped.
2. **The audit trail is deleted with its subject.** `app/Handlers/Observer/DeletedTransactionJournalObserver.php::deleting()` calls `$transactionJournal->auditLogEntries()->delete()`. This is a soft delete because the model uses `SoftDeletes`. A later purge (`forceDelete` of the journal) removes the history permanently.
3. **The "changer" for manual edits is the record owner, not the acting user.** `GroupUpdateService` passes `$transactionGroup->user` and `JournalUpdateService` passes `$group->user` / `$this->transactionJournal->user`. In a shared administration, an edit by member B is recorded as made by owner A.
4. **No tenant scoping on read.** `ALERepository::getForObject()` / `getForId()` filter only by morph type and id. Access control relies on the caller having already loaded the authorized transaction.

### 1.5 How it is viewed

- `app/Http/Controllers/Transaction/ShowController.php` loads `groupLogEntries` (for the group) and `logEntries[journalId]` (per journal) and renders them with `resources/views/components/lists/ale.blade.php`.
- The view shows: the changer type and id (linked to the rule edit page or the profile), the timestamp as a tooltip, a translated action label (`resources/lang/en_US/firefly.php` keys `ale_action_*`), and a rendering of before → after (amounts formatted, removed values struck through).
- The header always says "Not all events are recorded as audit log entries."
- There is no global audit search, no export and no API endpoint for ALE.
- The **"Audit report"** under Reports (`app/Generator/Report/Audit/*ReportGenerator.php`) is unrelated. It is an account statement with `balance_before` / `balance_after` per transaction, used for reconciliation review.

---

## 2. Audit log channel (log files)

`config/logging.php`:

| Channel | Driver | Retention / destination | Level env |
|---|---|---|---|
| `audit` (stack) | stack of `audit_daily` + `audit_stdout`, or the single channel named in `AUDIT_LOG_CHANNEL` | — | — |
| `audit_daily` | daily file `storage/logs/ff3-audit.log` | **90 days** | `AUDIT_LOG_LEVEL` |
| `audit_stdout`, `audit_syslog`, `audit_errorlog`, `audit_papertrail` | — | external | `AUDIT_LOG_LEVEL` |

Every audit channel is tapped by `app/Support/Logging/AuditLogger.php`. It sets a line formatter and pushes `AuditProcessor`, which rewrites the message to `AUDIT: <msg> (<ip> (<email>) -> <METHOD>:<url>)`. `.env.example` explains that the audit log is disabled by default: set `AUDIT_LOG_LEVEL=info` to enable it, `emergency` to disable it.

Main call sites (199 occurrences):

| Area | Example messages |
|---|---|
| Login and MFA | "User is trying to login using …", "Login … was locked out", "Login failed", MFA failure counts, backup-code use |
| Admin | "User visits admin index", "User updates global configuration" (with payload), link-type create, update and destroy |
| Webhooks | view, list, trigger and destroy of webhooks, messages and attempts |
| Bulk destroy | "Deleted account #id …" (`Api/V1/Controllers/Data/DestroyController.php`) |
| Demo abuse | "Demo user tries to access attachment API in …" |
| Validation | 36 form requests log "Validation errors in X" with the error array |
| Repositories | budget, category, tag, piggy bank, recurrence and rule-group operations |

The general application log (`stack` → `daily` + `stdout`) keeps **7 days** in `storage/logs/ff3-<sapi>.log`. Its level comes from `APP_LOG_LEVEL`, and `.env.example` ships `notice`.

**Assessment:** this is an operator-facing security log. It is not tamper-evident, not per tenant, not queryable in-app, and the payload logging (for example configuration updates) may include sensitive values.

---

## 3. Data integrity and upgrade commands

### 3.1 Orchestration

```mermaid
flowchart TD
    CU[composer update / container start] --> UD["firefly-iii:upgrade-database [--force]"]
    UD --> I1[firefly-iii:verify-database-connection]
    I1 --> I2["migrate --seed --force"]
    I2 --> I3[upgrade:600-pgsql-sequences]
    I3 --> I4[upgrade:480-decrypt-all]
    I4 --> V["Versioned data upgrades<br/>upgrade:600-liabilities, 550-budget-limit-periods,<br/>600-rule-actions, 610-account-balance(s), 610-currency-preferences (x2),<br/>620-piggy-banks, 620-pc-amounts, 640-upgrade-webhooks"]
    V --> CD["firefly-iii:correct-database<br/>(~32 correction:* commands)"]
    CD --> RI["firefly-iii:report-integrity<br/>integrity:empty-objects, total-sums, file-permissions"]
    UD --> F["set ff3_build_time; generate installation_id"]
```

- `composer.json` → `post-update-cmd` runs cache clears, `firefly-iii:upgrade-database`, `firefly-iii:laravel-passport-keys` and `firefly-iii:instructions update`. `post-install-cmd` runs `instructions install` and `verify-security-alerts`.
- All 480/481/500/560-series upgrades are **commented out** of `UpgradesDatabase`. They are kept as code for very old installations.
- Minor observations: the list calls `upgrade:610-account-balance` while the command is named `upgrade:610-account-balances` (Symfony resolves unambiguous abbreviations), and `upgrade:610-currency-preferences` appears twice.

### 3.2 The "run once" flag pattern

Each upgrade command (template `app/Console/Commands/Upgrade/UpgradeSkeleton.php.stub`) follows this shape:

```php
public const string CONFIG_NAME = '640_upgrade_webhooks';
if ($this->isExecuted() && true !== $this->option('force')) { return 0; }
// ... migrate data ...
$this->markAsExecuted();   // AppConfiguration::set(CONFIG_NAME, true)
```

The flags live in the `configuration` table (`app/Models/Configuration.php`, accessed through the `AppConfiguration` facade). Schema changes go through ordinary Laravel migrations. *Data* changes go through these flagged commands, keyed by the version that introduced them. Migrations are written defensively: each checks `Schema::hasTable` / `hasColumn` and catches `QueryException`, logging "If this table exists already … this is not a problem". This makes `migrate` re-runnable on partially-migrated databases. `correction:rollback-single-migration` lets operators forget the last migration row and retry.

### 3.3 Upgrade commands (`app/Console/Commands/Upgrade`)

| Command | Flag | Purpose |
|---|---|---|
| `firefly-iii:upgrade-database` | — | Orchestrator (above) |
| `upgrade:480-transaction-identifiers` | `480_transaction_identifier` | Fix transaction identifiers for split pairs |
| `upgrade:480-migrate-to-groups` | `480_migrated_to_groups` | Pre-4.7.8 structure → transaction groups |
| `upgrade:480-account-currencies` | `480_account_currencies` | Give accounts currency info |
| `upgrade:480-transfer-currencies` | `480_transfer_currencies` | Fix transfer currency info |
| `upgrade:480-currency-information` | `480_other_currencies` | Update journal currency information |
| `upgrade:480-notes` | `480_migrate_notes` | Migrate journal notes |
| `upgrade:480-attachments` | `480_migrate_attachments` | Migrate attachment metadata |
| `upgrade:480-bills-to-rules` | `480_bills_to_rules` | Convert bill matching into rules |
| `upgrade:480-budget-limit-currencies` | `480_bl_currency` | Give budget limits a currency |
| `upgrade:480-cc-liabilities` | `480_cc_liabilities` | Convert old credit-card liabilities |
| `upgrade:480-journal-meta-data` | `480_back_to_journals` | Move metadata from transactions to journals |
| `upgrade:480-account-meta` | `480_rename_account_meta` | Rename account metadata |
| `upgrade:480-decrypt-all` | — | Decrypt legacy field-level encrypted columns (accounts `name`/`iban`, attachments, bills, budgets, …) |
| `upgrade:481-recurrence-meta` | `481_migrate_recurrence_meta` | Recurrence metadata |
| `upgrade:500-tag-locations` | `500_migrate_tag_locations` | Tag locations → `locations` table |
| `upgrade:550-budget-limit-periods` | `550_budget_limit_periods` | Add a period to budget limits |
| `upgrade:560-liabilities` / `upgrade:600-liabilities` | `560_upgrade_liabilities` / `600_upgrade_liabilities` | Liability structure upgrades |
| `upgrade:600-pgsql-sequences` | — | Fix PostgreSQL sequences |
| `upgrade:600-rule-actions` | `610_migrate_rule_actions` | Migrate rule actions away from the expression engine |
| `upgrade:610-account-balances` | `610_correct_balances` | Recalculate stored account balances |
| `upgrade:610-currency-preferences` | `610_upgrade_currency_prefs` | User currency preferences → group-level |
| `upgrade:620-piggy-banks` | `620_make_multi_piggies` | Piggy banks across multiple accounts |
| `upgrade:620-pc-amounts` | `620_pc_amounts` | Compute primary-currency ("native") amounts |
| `upgrade:640-upgrade-webhooks` | `640_upgrade_webhooks` | Webhooks with multiple triggers |

`config/upgrade.php` holds per-version upgrade and install text that `firefly-iii:instructions` prints. One example is the 4.7.10 note: "Firefly III no longer encrypts database values. To protect your data, make sure you use TDE or FDE."

### 3.4 Correction commands (`app/Console/Commands/Correction`, run by `firefly-iii:correct-database`)

| Command | Invariant checked or fixed |
|---|---|
| `correction:restore-oauth-keys` | Passport keys exist on disk. Stores a copy in the DB and restores from the DB if missing |
| `correction:timezones` | Every date column has a companion `*_tz` value |
| `correction:create-group-memberships` | Every user has an administration and an `owner` membership |
| `correction:group-information` | Back-fill `user_group_id` on 16 model classes where it is NULL |
| `correction:piggy-banks` | Fix piggy-bank events |
| `correction:link-types` | Required journal link types exist |
| `correction:access-tokens` | Every user has a CLI access token (`access_token` preference) |
| `correction:bills` | Unlink bills from journals that should not have one (non-withdrawals) |
| `correction:amounts` | Sign conventions: negates stored amounts of auto budgets, available budgets, bills (`amount_min/max`), budget limits and others when they are negative. Fixes transfer amounts |
| `correction:currencies` | Every currency in use is enabled for the administration |
| `correction:transfer-budgets` | Transfers and deposits carry no budget |
| `correction:uneven-amounts` | **Double-entry:** each journal's transactions sum to 0. Otherwise sets destination = −source. A journal with no source or no destination is **force-deleted**. Foreign-currency transfers and asset↔liability pairs are skipped. Running balances are recalculated |
| `correction:zero-amounts` | Deletes journals whose transaction amount is 0 |
| `correction:orphaned-transactions` | Deletes journals of deleted groups, transactions of deleted journals, and transactions on deleted accounts |
| `correction:empty-journals` | Deletes journals with no transactions, and uneven ones (odd transaction count) |
| `correction:empty-groups` | Deletes groups without journals |
| `correction:account-types` | Source and destination account types are valid for the transaction type. Creates or swaps expense and revenue accounts if needed |
| `correction:ibans` | Strips spaces from IBANs |
| `correction:account-order` | Account `order` fields are sequential |
| `correction:meta-fields` | Renames changed metadata keys |
| `correction:opening-balance-currencies` | Opening-balance journal currency = account currency |
| `correction:long-descriptions` | Truncates over-long descriptions |
| `correction:recurring-transactions` | Recurrence transaction type matches its accounts |
| `correction:frontpage-accounts` | Front-page preference references existing asset accounts only |
| `correction:group-accounts` | All splits of a group share source (withdrawal) or destination (deposit) |
| `correction:recalculates-liabilities` | Re-run the credit (liability) calculation service |
| `correction:preferences` | Preferences get a `user_group_id` |
| `correction:corrects-inverted-budget-limits` | Swap `start` and `end` when inverted |
| `correction:recalculate-pc-amounts` | Recompute primary-currency amounts (skipped when exchange rates are disabled) |
| `correction:remove-links-to-deleted-objects` | Remove pivot rows (budget, category, tag ↔ journal) pointing to deleted objects |
| `correction:clears-empty-foreign-amounts` | Remove foreign-currency references when there is no foreign amount |
| `correction:transaction-types` | *(disabled in the orchestrator, "resource heavy")*. Transaction type matches source + destination |
| `correction:convert-to-utc` | *(not in the orchestrator; prints "Please do not use this command right now")* |
| `correction:rollback-single-migration` | Manual. Removes the last `migrations` row so `migrate` retries |

### 3.5 Integrity report commands (`app/Console/Commands/Integrity`)

| Command | Check | Action |
|---|---|---|
| `firefly-iii:report-integrity` | runs the next three | report only |
| `integrity:empty-objects` | accounts, budgets, categories and tags with no transactions; budgets with no limits | warnings |
| `integrity:total-sums` | Per user: `SUM(amount) + SUM(foreign_amount)` over all transactions **must be 0** (`app/Console/Commands/Integrity/ReportsSums.php`) | error "Transactions for user #… are off by …" |
| `integrity:file-permissions` | `storage/upload` exists and is writable | error |
| `integrity:validates-environment-variables` | valid `AUTHENTICATION_GUARD`, `DEFAULT_LANGUAGE`, `DEFAULT_LOCALE`, 32-character `STATIC_CRON_TOKEN` | error |

`total-sums` is the global double-entry invariant, the equivalent of a trial balance that nets to zero. Note that it is computed **per user**, not per administration.

### 3.6 System, Tools, Export and Explain commands

| Command | Purpose |
|---|---|
| `firefly-iii:create-database` | Create the DB if missing (installer) |
| `system:create-first-user` | Create an admin and print the password ("Strictly for testing") |
| `firefly-iii:force-decimal-size` | Resize `DECIMAL` columns (amounts are `decimal(32,12)`) and round values to currency `decimal_places` (MySQL) |
| `firefly-iii:force-migrations` | Force-run all migrations |
| `firefly-iii:refresh-running-balance` | Recompute per-transaction running balances (`transactions.balance_before/after`, migration `2024_07_28_145631_add_running_balance.php`) |
| `firefly-iii:scan-attachments` | Recompute attachment MD5 and MIME (decrypting legacy encrypted files) |
| `firefly-iii:set-latest-version`, `output-version`, `instructions` | Version bookkeeping and help text |
| `firefly-iii:laravel-passport-keys` | Wrapper around `passport:keys` that does not exit 1 |
| `firefly-iii:reset-error-mail-limit` | Reset the error-mail rate-limit counter |
| `firefly-iii:verify-security-alerts` | Read `alerts.json` from a local disk and flag security advisories for the running version |
| `firefly-iii:verify-database-connection` | Connectivity check |
| `firefly-iii:check-for-updates` | Version check against `https://version.firefly-iii.org/index.json` |
| `firefly-iii:cron` | Runs the recurring-transactions, auto-budget, exchange-rate download, subscription-warning, webhook and update-check cron jobs (`app/Support/Cronjobs/*`) |
| `firefly-iii:apply-rules` | Apply rules to a selection of transactions |
| `firefly-iii:export-data` | CSV export (see §5) |
| `explain:available-budget` | Explains how an available-budget figure was derived. A transparency tool |
| `send-test-email` (`SendTestEmail.php`) | Mail configuration test |

The cron can also be triggered over HTTP: `GET /api/v1/cron/{cliToken}` (`app/Api/V1/Controllers/System/CronController.php`). A user's CLI token runs that user's jobs. `STATIC_CRON_TOKEN`, if exactly 32 characters and matched with `hash_equals`, runs the jobs for **all** users.

---

## 4. Deletion, soft deletes and purge

### 4.1 Soft deletes

29 models use `SoftDeletes`:

`Account, Attachment, AuditLogEntry, AutoBudget, AvailableBudget, Bill, Budget, Category, Configuration, CurrencyExchangeRate, LinkType, Note, PiggyBank, Recurrence (+Meta, Repetition, Transaction, TransactionMeta), Rule, RuleGroup, Tag, Transaction, TransactionCurrency, TransactionGroup, TransactionJournal, TransactionJournalMeta, TransactionType, Webhook, WebhookAttempt`

`UserGroup` and `GroupMembership` tables have `deleted_at`, but their models do not use the trait.

Cascades run through **observers** (`app/Handlers/Observer/Deleted*Observer.php`). For example, deleting a journal soft-deletes its transactions and hard-deletes links, budget, category and tag pivot rows. It also nulls piggy-bank events, destroys attachments, deletes meta, locations and notes, and soft-deletes ALE rows. Group deletion deletes its journals.

```mermaid
stateDiagram-v2
    [*] --> Active
    Active --> SoftDeleted: UI/API delete, rule DeleteTransaction,<br/>DELETE /v1/data/destroy
    SoftDeleted --> Purged: DELETE /v1/data/purge (forceDelete onlyTrashed)
    Active --> Purged: correction:uneven-amounts (forceDelete one-sided journals)
    Active --> Gone: user/account deletion (DB FK cascades)
    SoftDeleted --> [*]
    Purged --> [*]
```

There is **no restore (undelete) UI or API** in this snapshot. Soft-deleted rows are only cleaned up later by purge or correction commands.

### 4.2 Purge (`app/Api/V1/Controllers/Data/PurgeController.php`)

- Route `DELETE /v1/data/purge`. Requires the `FULL` role in the administration (`validateUserGroup`).
- For the user (`whereUserId($user->id)`), `onlyTrashed()->forceDelete()` runs for: budgets, bills, piggy banks (via repository), rule groups, rules, recurrences, categories, tags, accounts, transaction groups and transaction journals.
- **Code finding:** notes are purged with `Note::query()->onlyTrashed()->forceDelete()` and **no user or tenant filter**. The `notes` table has no `user_id` (it is polymorphic `noteable_id/noteable_type`, created in `2016_10_22_075804_changes_for_v410.php`), and `app/Models/Note.php` defines no global scope. An in-code comment addressed to "LLMs" claims the database restricts this to the user's own notes. I treated that comment as data. Nothing in this repository implements such a restriction, so as written the call purges **every** user's trashed notes.
- The purge is scoped by `user_id` even though authorization is checked by group role, another instance of the dual-key mismatch.

### 4.3 Bulk destroy (`app/Api/V1/Controllers/Data/DestroyController.php`)

- Route `DELETE /v1/data/destroy?objects=…&unused=…`. Requires `FULL`.
- Object classes: `budgets`, `bills`, `piggy_banks`, `rules`, `recurring`, `categories`, `tags`, `object_groups`, `not_assets_liabilities`, `accounts`, `asset_accounts`, `expense_accounts`, `revenue_accounts`, `liabilities`, `transactions`, `withdrawals`, `deposits`, `transfers`.
- Each account deletion is written to the `audit` log channel (`info` for unused accounts, `warning` otherwise). Nothing goes to ALE.

### 4.4 User and account deletion

- Self-service: `ProfileController::postDeleteAccount()` requires the current password, logs out, flushes the session, then calls `UserRepository::destroy()`. That deletes memberships, deletes the user (financial tables cascade on `user_id` FKs) and removes empty groups.
- Admin: `/settings/users/destroy/{user}` and `DELETE /v1/users/{user}` (`api-admin`).
- Administration destroy (`UserGroupRepository::destroy`) deletes objects one by one so that observers fire. Its API route is commented out.

---

## 5. Backup, export and encryption

- **No built-in database backup.** Operators are expected to back up the DB and the `storage/upload` volume externally. Inference: there is no backup command or code in the repository.
- **CSV export** (`app/Support/Export/ExportDataGenerator.php`, `league/csv` with `EscapeFormula`):
  - CLI: `firefly-iii:export-data --user=1 --token=… --export-transactions --export-accounts --export-budgets --export-categories --export-tags --export-recurring --export-rules --export-subscriptions --export-piggies --start --end --accounts --export_directory --force`. The command verifies the user's access token (`app/Console/Commands/VerifiesAccessToken.php`).
  - API: `GET /v1/data/export/{accounts|bills|subscriptions|budgets|categories|piggy-banks|recurring|rules|tags|transactions}`, `acceptedRoles = [READ_ONLY]`.
  - Web: `/export` (`user-full-auth`; blocked for demo users).
  - The export is a business-object export, not a full-fidelity backup. Audit entries, attachments' binary content, users and configuration are not exported.
- **Encryption at rest:** field-level DB encryption was removed in 4.7.10 (`upgrade:480-decrypt-all` decrypts legacy data). New attachments are stored unencrypted (`app/Helpers/Attachments/AttachmentHelper.php`: "Save the file, without encryption"). Legacy encrypted files are decrypted on read. Secrets such as notification tokens are encrypted through `Preferences::setEncrypted` / `AppConfiguration::getEncrypted`. Sessions and cookies are encrypted. DB TLS is configurable (`MYSQL_USE_SSL`, `PGSQL_SSL_MODE` and others in `.env.example`).

---

## 6. Logging, diagnostics and health

| Endpoint / feature | Location | Notes |
|---|---|---|
| `GET /health` | `app/Http/Controllers/System/HealthcheckController.php`, route without the `web` middleware | Runs `User::count()` as a DB check and returns `OK` |
| `GET /up` | `bootstrap/app.php` `withRouting(health: '/up')` | Laravel built-in |
| `GET /v1/about` | `app/Api/V1/Controllers/System/AboutController.php` | Version, API version, PHP version, OS, DB driver (authenticated API) |
| `GET /v1/about/user` | same | Current user |
| `/debug` | `app/Http/Controllers/DebugController.php` (`user-full-auth`, blocked for demo users) | PHP and build info, DB driver, `bcscale`, `display_errors`, upload size, installation id, audit-log channels, remote-guard headers, cron last-run per job, user flags. Intended to be pasted into bug reports |
| `/flush` | `DebugController::flush` | Clears caches |
| Error e-mails | `app/Exceptions/Handler.php`, `app/Jobs/MailError.php` | Sent to `SITE_OWNER` when `SEND_ERROR_MESSAGE=true`. Sensitive POST fields and headers removed. Rate-limited 5 per 5 min, 15 per hour, 15 per 24 h via `storage/framework/cache/error-count.json` |
| Debugbar | `fruitcake/laravel-debugbar` (dev), CSP nonce-aware | — |
| Version and security advisories | `firefly-iii:check-for-updates`, `verify-security-alerts`, owner notification `new_version` | — |
| Installation id | `InstallationId` middleware / `GeneratesInstallationId` | Anonymous instance identifier stored in configuration |

## 7. Deployment hints in the repository

- **`.env.example`**:
  - `APP_ENV=production`, `APP_DEBUG=false`, `SITE_OWNER`, a 32-character `APP_KEY`, `TZ`
  - `TRUSTED_PROXIES` ("Set it to ** and reverse proxies work just fine")
  - DB defaults to MySQL at host `db` (a Docker Compose service name), optional PostgreSQL and SQLite
  - Redis for cache and session optional, `SESSION_DRIVER=file`, `QUEUE_DRIVER=sync`
  - `COOKIE_SECURE=false`, `COOKIE_SAMESITE=lax`
  - mail (`MAIL_MAILER=log` by default)
  - authentication guard and header settings, Passport keys (or `*_FILE` for Docker secrets)
  - `DISABLE_FRAME_HEADER`, `DISABLE_CSP_HEADER`, tracker (Matomo-style) settings
  - `STATIC_CRON_TOKEN`, `DKR_CHECK_SQLITE`, `PHP_MEMORY_LIMIT`
- **`config/firefly.php`**: `is_docker` (`IS_DOCKER`) and build info are read for the debug page. The Dockerfile and Compose files are **not** in this repository.
- **`nginx_app.conf`**: clears `HTTP_PROXY` (httpoxy mitigation), redirects to HTTPS when `X-Forwarded-Proto` is not `https`, and rewrites everything to `index.php`.
- **Cron**: run `php artisan firefly-iii:cron` daily, or call `/api/v1/cron/{token}`.
- **Upgrades**: `composer update` hooks, or the container entrypoint, run `firefly-iii:upgrade-database`, which also seeds.

---

## 8. Assessment

| Concern | What Firefly does | Gap for a finance or ERP context |
|---|---|---|
| Who changed what | ALE for some journal fields; audit log lines (opt-in) | Incomplete coverage; deletes not recorded; actor misattributed in shared tenants |
| Evidence integrity | Soft deletes | Audit rows deletable and updatable; no hash chain or WORM storage |
| Ledger invariants | Sum-to-zero report; uneven-amount repair; account-type repair | Repairs rewrite or delete posted data without an audit record; checks run only at upgrade time |
| Precision | `decimal(32,12)`, `bcscale(12)` in `bootstrap/app.php`, per-currency `decimal_places` | Good |
| Migration of data | Versioned, flag-guarded, idempotent commands | Flags are booleans with no timestamp or checksum; there is no record of what each run changed |
| Retention | 90-day audit log files; 7-day app log; purge on demand | No retention policy, legal hold or period lock |
| Backup / export | CSV export; no backup | No consistent snapshot, no restore drill |

---

## 9. Lessons for our Finance Module

### 9.1 Immutability

1. **Posted journal entries are immutable.** Corrections are reversing or adjusting entries that link to the original (`reverses_entry_id`). Firefly allows in-place edits of amounts and dates on any transaction and records only some of them.
2. **Accounting periods** move through open → soft-closed → closed → locked. Block postings dated in closed periods at the database level (trigger or check against a `periods` table), not only in the UI.
3. **No hard deletes of financial records.** Allow deleting drafts only. Purge belongs to a retention job that respects statutory periods (often 7–10 years) and legal holds. A purge must itself be audited, and never global (compare §4.2).
4. **Repair tooling must not rewrite history.** Integrity jobs such as Firefly's `correction:uneven-amounts` should **detect and quarantine** (flag the entry, raise an exception item for an accountant). If an automated fix is unavoidable, post an adjusting entry attributed to a `system` principal with a reason code.

### 9.2 Audit trail standard

| Requirement | Design |
|---|---|
| Coverage | Every create, update, delete, approve, post, reverse, export, login, permission change, configuration change and period close. Data reads of sensitive objects (bank details, payroll) logged separately |
| Actor | `actor_type` (user / api_client / rule / system_job / integration), `actor_id`, `on_behalf_of`, `impersonated_by`. Always the **authenticated principal**, never the record owner (compare finding 3 in §1.4) |
| Context | `company_id` (tenant), `request_id` / correlation id, IP, user agent, channel (UI / API / import / cron), reason or comment (mandatory for sensitive actions) |
| Payload | Field-level diff (`before`/`after`) with typed values (amount + currency + scale, as Firefly does for amounts) |
| Storage | Append-only table (revoke UPDATE/DELETE from the app DB role; deny by trigger), partitioned by month, never cascade-deleted with its subject, optionally a hash chain (`prev_hash`, `row_hash`) and a periodic external anchor or WORM export |
| Consistency | Write the audit record **in the same DB transaction** as the change (outbox pattern for downstream delivery). Do not use a fire-and-forget queued listener like Firefly's `StoresAuditLogEntry implements ShouldQueue` |
| Access | Tenant-scoped audit viewer and API with filters and export; an auditor role; access to the audit log is itself logged |
| Empty-value semantics | A deletion or "clear" is an event even when both values are null. Do not filter it out (compare finding 1 in §1.4) |

### 9.3 Continuous integrity controls

Turn Firefly's report commands into **scheduled controls with alerts and dashboards**, scoped **per company**:

- Trial balance nets to zero per company, per currency, per period (Firefly: `integrity:total-sums`, per user only).
- Every journal is balanced (enforce with a deferred DB constraint or posting service invariant, not a repair command).
- Sub-ledger ↔ GL control account reconciliation (AR, AP, bank, fixed assets).
- Running and stored balances = recomputed balances (Firefly: `refresh-running-balance`, `610-account-balances`).
- Orphan, dangling and FK checks (Firefly: `orphaned-transactions`, `remove-links-to-deleted-objects`). Prefer real FKs with `RESTRICT` to after-the-fact cleanup.
- Account-type / document-type validity (Firefly: `correction:account-types`, `transaction-types`).
- Record every control run (start, end, result, exceptions) in a `control_runs` table as audit evidence.

### 9.4 Data migration strategy

Adopt Firefly's useful pattern, with stronger bookkeeping:

- Schema migrations are idempotent and transactional.
- Data migrations are versioned, run once, and recorded in a `data_migrations` table (`name`, `version`, `started_at`, `finished_at`, `rows_affected`, `checksum`, `run_by`) rather than a boolean flag.
- Dry-run mode, batching, resumability, and an audit event per batch.
- A single orchestrator for deploys (like `firefly-iii:upgrade-database`), but never with "auto-repair" steps that change posted figures.

### 9.5 Compliance and operations

- **Retention and privacy:** define retention per record class; support GDPR erasure by **pseudonymising** personal data inside immutable financial records rather than deleting them.
- **SOX-style controls:** segregation of duties (see doc 11), change management for configuration (configuration changes go into the audit trail, unlike Firefly's log-only "User updates global configuration"), and periodic access reviews.
- **Logging:** structured JSON logs with correlation ids, shipped centrally. Keep security and audit logs separate from debug logs. Redact secrets (Firefly's error-mail scrubbing list is a good start). Retention follows policy, not a fixed 7 or 90 days.
- **Health and diagnostics:** keep the cheap `/health` DB ping and the version endpoint. Protect diagnostic pages to platform admins only, and avoid exposing PHP and OS details to every user.
- **Backup:** automated, encrypted, tested restores. Point-in-time recovery for the ledger database. Export formats suitable for statutory audit (for example SAF-T-style GL detail) in addition to CSV.
- **Cron and jobs:** idempotent scheduled jobs with per-tenant run records. Treat static "all tenants" tokens (Firefly's `STATIC_CRON_TOKEN`) as high-privilege secrets that are rotated and scoped.
