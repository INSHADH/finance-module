# 04 — Ledger and Balances: How Firefly III Computes, Stores and Shows Account Balances

> Source studied: Firefly III, shallow clone at commit `e1a90bf` (Nov 2026, version `6.7.9`).
> Paths are relative to the repository root. Only behaviour verified in code is claimed; inferences are marked "(inference)".
> Companion to `03-bookkeeping-double-entry.md`, which covers the group → journal → two-leg model this report builds on.

---

## Executive summary

- **No balance table is authoritative.** An account balance is always derivable as `SUM(transactions.amount)` of the account's non-deleted legs up to a date, per currency, plus the account's `virtual_balance`. The main implementation is `Steam::accountsBalancesOptimized()` in `app/Support/Steam.php`. It runs one aggregate query for a set of accounts, grouped by account and currency code.
- **There is a per-leg running balance.** Since mid-2024 each leg carries `balance_before`, `balance_after` and `balance_dirty` (`database/migrations/2024_07_28_145631_add_running_balance.php`). `app/Support/Models/AccountBalanceCalculator.php` maintains these columns, triggered by transaction-group events. They are used to *display* the register's running balance. The header and total balances are still computed with SUM queries.
- **Two caches were built and then not used.**
  - The `account_balances` table (`2024_05_12_060551_create_account_balance_table.php`) exists, but it has no model and the call that would write it is commented out (`// $this->storeAccountBalances($balances);`). It is a dead table.
  - `period_statistics` (`2025_09_25_175248_create_period_statistics.php`) *is* used. It is a lazily filled cache of per-period sums (spent/earned/transferred) per account, category or tag, or per prefix such as `all_` or `no_budget`. Listeners invalidate it on writes.
- **The register is an ordered query.** `GroupCollector` (`app/Helpers/Collector/GroupCollector.php`) queries journals joined to a source leg (`amount<0`) and a destination leg (`amount>0`). It orders by `date DESC, order ASC, id DESC, description DESC, amount DESC`. The running-balance calculator walks the **exact reverse** order. Dates are stored as wall-clock `datetime` plus a separate `date_tz` column. SQL compares the raw wall-clock strings.
- **Consistency is "eventually right".**
  - Recalculation happens in event listeners (synchronous by default) and through console commands such as `firefly-iii:refresh-running-balance --force`.
  - Some write paths skip the events: reconciliation creation, single-split deletion through the API, and direct `update()` calls. Their running balances stay stale or "dirty" until another event touches the account or an admin recalculates.
  - There is no locking and no DB transaction.
- **There is no period close.** No closed periods, no lock dates, no immutability. Journals can be edited or deleted at any date. The `audit_log_entries` table records selected field changes, but those entries are soft-deleted together with their journal. A file-based "audit" log channel (`storage/logs/ff3-audit.log`, 90-day rotation) exists, and it mostly logs validation and admin events.

---

## 1. Where balance information lives

| Store | Granularity | Written by | Read by | Authoritative? |
|---|---|---|---|---|
| `transactions.amount` (+ `transaction_currency_id`) | per leg | factories and update services | everything | **Yes**: the ledger |
| `transactions.balance_before/after`, `balance_dirty` | per leg, per account+currency | `AccountBalanceCalculator` | register UI (`resources/views/components/elements/transaction-running-balance.blade.php`), API transformer (`app/Transformers/TransactionGroupTransformer.php`), deprecated `app/Support/Balance.php` | No (derived cache) |
| `accounts.virtual_balance` | per account | account create/update | `Steam` balance functions | Added on top of the ledger sum |
| `transactions.native_amount`, `native_foreign_amount` | per leg | `app/Handlers/Observer/TransactionObserver.php` → `app/Handlers/ExchangeRate/ConvertsAmountToPrimaryAmount.php` | collector (`pc_amount`) for primary-currency sums | No (derived; recalculated by `correction:recalculate-pc-amounts`) |
| `account_balances` table | account × currency × journal/date × title | **nothing** | **nothing** | Dead table |
| `period_statistics` table | model × currency × [start,end] × type | `app/Support/Http/Controllers/PeriodOverview.php` | same (period overview side panels) | No (cache) |
| `account_meta.current_debt` | per liability | `app/Services/Internal/Support/CreditRecalculateService.php` | liability views | No (derived) |
| Laravel cache (`CacheProperties`) | arbitrary arrays | `Steam::finalAccountBalance*`, many controllers | same | No (cache) |

### 1.1 `account_balances` (unused)

Migration `2024_05_12_060551_create_account_balance_table.php`:

| Column | Type |
|---|---|
| `id` | bigint |
| `title` | string(100) nullable |
| `account_id` | FK accounts cascade |
| `transaction_currency_id` | FK cascade |
| `date` | date nullable (+ `date_tz` from 2024_11_05) |
| `transaction_journal_id` | FK nullable cascade |
| `balance` | decimal(32,12) |
| unique | `(account_id, transaction_currency_id, transaction_journal_id, date, title)` as `unique_account_currency` |

There is no `AccountBalance` model in `app/Models/` and no code references `account_balances`. The only remnant is the commented call at the end of `AccountBalanceCalculator::optimizedCalculation()`. The developers appear to have tried a snapshot table and then moved the running balance onto the leg rows instead (inference from the code history visible in comments).

### 1.2 Running-balance columns on `transactions`

`2024_07_28_145631_add_running_balance.php` adds:
- `balance_before` and `balance_after`, both `DECIMAL(32,12)` and nullable;
- `balance_dirty`, `BOOLEAN DEFAULT TRUE`.

Every freshly inserted leg is therefore "dirty" until the calculator visits it. The feature is controlled by the admin setting `use_running_balance` (`AppConfiguration`). Its default comes from `config('firefly.feature_flags.running_balance_column')`, i.e. `env USE_RUNNING_BALANCE`, default `true`. Admins change it in `app/Http/Controllers/Admin/ConfigurationController.php`.

### 1.3 `period_statistics`

Migration `2025_09_25_175248_create_period_statistics.php`:

| Column | Notes |
|---|---|
| `user_group_id` | FK user_groups cascade |
| `primary_/secondary_/tertiary_statable_id/_type` | polymorphic owners (only `primary` is used by the repository) |
| `transaction_currency_id` | FK |
| `start`, `start_tz`, `end`, `end_tz` | period bounds |
| `type` | e.g. `spent`, `earned`, `transferred_in`, `transferred_away`, or prefixed `all_spent`, `no_budget_…` |
| `count` | number of journals |
| `amount` | decimal(32,12) |

There is no unique index. Duplicate rows for the same key are possible, because the code reads statistics with `filterStatistics` and fills them only when none are found (see §5).

### 1.4 Virtual balance and primary-currency balances

- `accounts.virtual_balance` (decimal, nullable, from the 2016 create script) is a user-entered offset. It is meant for asset accounts (`can_have_virtual_amounts => [Asset]` in `config/firefly.php`). Both `Steam::accountsBalancesOptimized` and `Steam::finalAccountBalance` add it to the account-currency balance. When converting to the primary currency, they first convert it with `ExchangeRateConverter` at the balance date. The column `accounts.native_virtual_balance` exists (2024_12_19 migration), but the balance functions convert on the fly and do not read it.
- **The running balance (`balance_after`) does not include `virtual_balance`.** The calculator starts from 0 or from the previous leg's `balance_after`. The register's running balance and the header balance therefore differ by the virtual balance whenever it is non-zero (inference from the two code paths).
- **Primary-currency ("pc") balance:**
  - `accountsBalancesOptimized` sums per currency and converts each currency total at the rate **of the balance date** (`convertAllBalances`). This is spot revaluation.
  - `finalAccountBalanceInRange` (used for charts) converts **each day's net movement at that day's rate** and accumulates. This is historical cost.
  - The two functions can therefore return different primary-currency balances for the same account and date (inference; both conversion paths verified).
- `native_amount` per leg is stored only when the user has "convert to primary" enabled and the leg currency is not the primary currency. Otherwise it is NULL (`ConvertsAmountToPrimaryAmount::convert`). It is computed at the journal's date.

---

## 2. Balance functions (read path)

### 2.1 `Steam::accountsBalancesOptimized(Collection $accounts, Carbon $date, ?primary, ?convert, bool $inclusive = true)`

This is the workhorse. A 2025-10-08 change replaced most `finalAccountBalance` calls with it (see the comments in `ShowController`, `ReconcileController`, `ConvertController`, `PiggyBankRepository`, etc.).

```sql
-- shape of the single aggregate query (app/Support/Steam.php)
SELECT transactions.account_id, transaction_currencies.code, SUM(transactions.amount) AS sum_of_amount
FROM transactions
LEFT JOIN transaction_journals ON transaction_journals.id = transactions.transaction_journal_id
LEFT JOIN transaction_currencies ON transaction_currencies.id = transactions.transaction_currency_id
WHERE transactions.account_id IN (...)
  AND transaction_journals.date <= :date      -- '<' when inclusive = false
  AND transaction_journals.deleted_at IS NULL
  AND transactions.deleted_at IS NULL          -- Eloquent SoftDeletes scope on Transaction
GROUP BY transactions.account_id, transaction_currencies.code
```

Then, per account:
1. Determine the account currency, `getCurrencies()`: `account_meta.currency_id`, otherwise the primary currency.
2. `balance = SUM[account currency] + virtual_balance`. When converting, `pc_balance = convert(all currency sums at $date) + converted virtual balance`.
3. Return an array such as `['balance' => '957.50', 'pc_balance' => ..., 'EUR' => '957.50', 'USD' => '…']`. Every currency the account ever had legs in appears as its own key.

`accountsBalancesInRange($accounts, $start, $end)` calls it twice: `inclusive:false` at the start and inclusive at the end. That yields the opening and closing balance of a range.

### 2.2 `Steam::finalAccountBalance()` (legacy, kept)

This is the same idea for one account, loading all leg amounts and summing them in PHP (`groupAndSumTransactions`). The result is cached with `CacheProperties`. It is still defined, but the remaining call sites in `app/` are commented out.

### 2.3 `Steam::finalAccountBalanceInRange()` (charts)

Used by `app/Http/Controllers/Chart/AccountController.php`, `app/Api/V1/Controllers/Chart/AccountController.php` and `app/Support/Http/Controllers/ChartGeneration.php`. It works in three steps:
1. Opening balance via `accountsBalancesOptimized(..., inclusive:false)`.
2. One query: `SUM(amount)` grouped by `transaction_journals.date` and `transaction_currency_id`, ordered by date ASC, within `[start 00:00:00, end 23:59:59]`.
3. Accumulate per day in PHP, converting each day at that day's rate when needed. Cached via `CacheProperties`.

### 2.4 `Balance::getAccountBalances()` (deprecated)

`app/Support/Balance.php` is marked `@deprecated` and has no callers in `app/`. It reads the latest `balance_after` per account and currency at or before a date, which shows the intended use of the running-balance columns as a point-in-time snapshot.

### 2.5 Audit report: a third running-balance computation

`app/Generator/Report/Audit/MonthReportGenerator.php` builds its own in-memory running balance:
1. It starts from `accountsBalancesOptimized` on the day before the period, so virtual balance is *included*.
2. It walks the collector's journals in ascending order.
3. It flips the sign when the account is the destination, and uses `foreign_amount` when the foreign currency equals the account currency.

This is the only place where the "ledger card", with `balance_before`/`balance_after` and all six meta dates, is rendered as a report.

---

## 3. Running-balance maintenance (`AccountBalanceCalculator`)

### 3.1 Algorithm

`optimizedCalculation(Collection $accounts, ?Carbon $notBefore)` works as follows:

1. `$notBefore->startOfDay()`.
2. Load **all** legs (optionally limited to `$accounts`) with journal `date >= notBefore`, excluding deleted legs and journals. Order them by:
   ```
   transaction_journals.date ASC, transaction_journals.order DESC, transaction_journals.id ASC,
   transaction_journals.description ASC, transactions.amount ASC
   ```
   This is "the same as GroupCollector, but in the exact reverse".
3. For each `(account_id, transaction_currency_id)`, seed the running total with `getLatestBalance()`. That is the `balance_after` of the most recent leg **before** `notBefore`, found with the mirror ordering (`date DESC, order ASC, id DESC, description DESC, amount DESC`), or `0`.
4. For each leg: `before = running`, `after = before + amount`. Persist `balance_before`, `balance_after` and `balance_dirty = false` with `saveQuietly()`, which skips observers to avoid loops. This happens **if the leg was dirty or if a specific account list was given**. Then `running = after`.

Wrappers:
- `recalculateAll(bool $forced)` → when forced, `UPDATE transactions SET balance_dirty = true` for all live legs, then `optimizedCalculation(empty collection)`. That walks **every leg of every user** from the beginning of time, but rewrites only dirty ones.
- `recalculateForJournal($journal)` → the journal's accounts, starting at the journal date or at `_internal_previous_date` when present. It is defined, but the listeners call `optimizedCalculation` directly.

Key properties:
- The running balance is **per account per leg currency**. A USD leg on a EUR account (rare; see report 03 §3.2) gets its own USD running series.
- It is **not** in primary currency and does **not** include virtual balance.
- The seed trusts the previous leg's `balance_after` even if that leg is itself dirty. A stale value before `notBefore` therefore propagates (inference from `getLatestBalance`, which reads `balance_dirty` but does not check it).
- `transaction_journals.id` is unique, so `description` and `amount` are effectively unreachable tie-breakers for different journals. Ordering is deterministic as long as dates and `order` don't change.

### 3.2 What triggers recalculation

```mermaid
flowchart TD
    A[Store / update / delete via repository, API or UI controllers] -->|event CreatedSingleTransactionGroup / UpdatedSingleTransactionGroup / DestroyedSingleTransactionGroup| B[Listener: ProcessesNew/Updated/DestroyedTransactionGroup]
    B --> C{AppConfiguration use_running_balance?}
    C -- no --> Z[skip]
    C -- yes --> D[collect accounts from TransactionGroupEventObjects]
    D --> E[earliest = min of journal dates, _internal_previous_date, yesterday]
    E --> F[AccountBalanceCalculator::optimizedCalculation accounts, earliest]
    F --> G[getLatestBalance per account+currency before earliest]
    G --> H[walk legs date ASC, order DESC, id ASC]
    H --> I[saveQuietly balance_before / balance_after / balance_dirty=false]

    J[JournalUpdateService::updateAmount] -->|sets balance_dirty=true on both legs| B
    K[correction:uneven-amounts] -->|marks dirty, then| L[recalculateAll false]
    M[firefly-iii:refresh-running-balance --force] -->|all legs dirty| L
    N[upgrade:610-account-balances, run once] --> L
    O[DebugController flush, /flush] --> L
    L --> F2[optimizedCalculation over ALL legs, only dirty rows written]

    P[ReconcileController::createReconciliation] -. no event .-> Q[rows stay dirty until next recalculation touching the account]
    R[API DELETE transaction-journals/id] -. no event .-> Q
```

Details verified in code:
- `app/Listeners/Model/TransactionGroup/SupportsGroupProcessingTrait.php::recalculateRunningBalance()` computes `earliest` as the smallest journal date in the event objects, lowered further by any `_internal_previous_date` meta via `getFromInternalDate()`, which itself defaults to `today()->subDay()`. With no journals at all it falls back to `today()->subDays(2)`.
- `_internal_previous_date` is written by `JournalUpdateService::updateField('date')` when a journal moves to a *later* date. Recalculation then starts from the old date, so the legs between the old and new dates are corrected.
- The API update controller (`app/Api/V1/Controllers/Models/Transaction/UpdateController.php`) collects event objects **before and after** the update (`collectFromTransactionGroup` then `appendFromTransactionGroup`). An account that was replaced on a split is therefore recalculated too.
- `ProcessesUpdatedTransactionGroup` skips the running-balance step when it was only asked to unify split accounts (`unifyOnly`) and nothing changed.
- The listeners for create and destroy implement `ShouldQueue`. With the default `QUEUE_CONNECTION=sync` (`config/queue.php`) they run inline, after the data is already committed (no transaction). With a real queue, there is a window where the register shows dirty or stale balances (inference).

### 3.3 Paths that bypass recalculation (consistency risks)

| Path | What happens | Effect |
|---|---|---|
| `ReconcileController::createReconciliation` (`app/Http/Controllers/Account/ReconcileController.php`) | Calls `TransactionGroupFactory::create` directly; no event | New legs stay `balance_dirty = 1`; later legs on the same account keep balances that exclude the reconciliation difference until the next event or recalculation |
| `DestroyController::destroyJournal` (API, single split) | Calls `JournalDestroyService` only; no event | Later legs keep `balance_after` that still includes the deleted split |
| `JournalRepository::reconcileById` / `unreconcileById` | Direct `update(['reconciled' => …])` | No balance effect (correct), but no audit entry |
| `ProcessesUpdatedTransactionGroup::unifyAccountsForGroup` | Bulk `UPDATE transactions SET account_id = …` | The running balance is recalculated for accounts in the event objects. An account that lost legs is included only if it was collected before the change (true for the API update path) |
| `DeletedTransactionJournalObserver` | Comment "set all transactions AFTER this one to balance_dirty for recalc." with no code | Relies on the destroy event instead |
| Any failure mid-write | No DB transaction | Partially written legs may exist, soft-deleted by compensation (report 03) |

The UI protects itself by not printing a running balance for dirty rows. `transaction-running-balance.blade.php` renders only when `false === $balanceDirty` and both `balance_after` values are non-empty. Users therefore see blanks rather than wrong numbers, at least for the dirty row itself.

---

## 4. The ledger/register query (`GroupCollector`)

### 4.1 Query shape

`app/Helpers/Collector/GroupCollector.php::startQuery()`:

```text
FROM user's transaction_journals
LEFT JOIN transaction_groups
LEFT JOIN transactions AS source      ON source.transaction_journal_id = tj.id AND source.amount < 0
LEFT JOIN transactions AS destination ON destination.transaction_journal_id = tj.id AND destination.amount > 0
LEFT JOIN transaction_types, transaction_currencies (currency, foreign_currency on the SOURCE leg)
WHERE groups, journals, source, destination all not soft-deleted AND transaction_groups.id IS NOT NULL
ORDER BY tj.date DESC, tj.order ASC, tj.id DESC, tj.description DESC, source.amount DESC
```

- **One row per journal.** This works only because each journal has exactly one negative and one positive leg. A journal with an odd or extra leg would duplicate or disappear, which is why `correction:empty-journals` and `correction:zero-amounts` exist.
- Selected fields include:
  - `source.amount AS amount` (always negative), `source.native_amount AS pc_amount`, and the currency/foreign fields of the **source** leg;
  - `source.balance_after`, `destination.balance_after` and both dirty flags;
  - `date`, `date_tz`, `order`, `reconciled`.

  The amount is presented from the source's point of view. Callers flip the sign for the account being viewed (for example `MonthReportGenerator`).
- `setAccounts()` filters by `source.account_id IN (...) OR destination.account_id IN (...)`. `withAccountInformation()` joins account names and types.
- `setRange($start, $end)` swaps the bounds if they are inverted. It always widens them to `Y-m-d 00:00:00` … `Y-m-d 23:59:59` and compares on the raw `transaction_journals.date`.
- `setExpandGroupSearch(true)`, used by the account page, executes the query once to collect group ids, then adds `orWhereIn('transaction_journals.transaction_group_id', ...)`. All splits of a group are then shown even when only one split touches the account. The query runs twice.
- **Pagination is done in PHP.** `getGroups()` loads the full result with `->get()`, then `slice()`s by page and limit: on raw rows when there are no post-filters or sorting, otherwise after post-filtering. No SQL `LIMIT` is applied. The account page bounds the cost with a date range, but `showAll` does not use a range.

### 4.2 Account page

`app/Http/Controllers/Account/ShowController.php::show()` does the following:
1. period overview (`PeriodOverview`, see §5);
2. collector with `setAccounts([$account])->setLimit($pageSize)->setPage($page)->withAttachmentInformation()->withAPIInformation()->setRange($start,$end)` plus expand-group search;
3. the header balance via `Steam::accountsBalancesOptimized([$account], now())`.

The running balance per row comes from the legs' stored `balance_after`, chosen per transaction type in the Blade component. For example, for a transfer the source leg's value is shown on the source account and the destination leg's value, in foreign currency if present, on the destination account.

### 4.3 Dates and timezones

- `transaction_journals.date` is `DATETIME` without a zone. The `2019_02_05` and `2019_02_11` migrations explain that MySQL cannot handle per-value time zones, so they deliberately use naive datetimes.
- `date_tz` (`2024_11_05_062108_add_date_tz_columns.php`, string(50)) stores the zone name (`Carbon::format('e')`). The same pattern was added to `account_balances`, `bills`, `budget_limits`, `currency_exchange_rates`, `piggy_bank_events`, `recurrences`, `tags`, `available_budgets`, `invited_users`, `piggy_banks` and `piggy_bank_repetitions`.
- On write, the factory and update service convert the date to `config('app.timezone')` (env `TZ`, default `UTC`). They convert to `UTC` instead when `AppConfiguration 'utc'` is true. On read, `app/Casts/SeparateTimezoneCaster.php` parses the value in its stored `_tz`, then converts it to the app timezone.
- In practice UTC mode is off: `correction:timezones` (`CorrectsTimezoneInformation`), which `firefly-iii:correct-database` runs on every upgrade, fills missing `_tz` columns with the app timezone and then executes `AppConfiguration::set('utc', false)`. `correction:convert-to-utc` prints "Please do not use this command right now" and returns early.
- Because SQL compares naive strings, filters such as `date <= 'Y-m-d 23:59:59'` work in the stored wall-clock time. Mixing zones would mis-order legs, but all writes normalise to one app timezone (inference).

---

## 5. Caching and performance strategies

| Technique | Where | Notes |
|---|---|---|
| Single aggregate query for N accounts | `Steam::accountsBalancesOptimized` | Replaced per-account loops in Oct 2025 |
| Stored running balance | `transactions.balance_*` | Avoids window functions or PHP accumulation for the register |
| Incremental recalculation from earliest touched date | `optimizedCalculation(accounts, notBefore)` | Cost is proportional to the legs after the change date for affected accounts only |
| Lazy period aggregates | `period_statistics` via `PeriodOverview::getSingleModelPeriodByType` etc. | If no stat exists for (model, start, end, type), compute from the collector and save it |
| Invalidation on write | `SupportsGroupProcessingTrait::removePeriodStatistics` | Deletes stats for affected accounts, budgets, categories and tags whose `[start,end]` contains the journal dates, plus prefixes `all_`, `no_budget`, `no_category`, `no_tag` |
| Generation-key caching | `app/Support/CacheProperties.php` | Every key includes the user id and `Preferences::lastActivity()`. Each write calls `Preferences::mark()` (new `microtime()`), which makes all of that user's cache keys miss. Entries are stored with `Cache::forever` and never deleted, so old generations just accumulate until the cache store evicts them |
| Indices | `2024_03_03_174645_add_indices.php`, `2026_01_28_201901_migrations_01_2026.php` | `transactions(transaction_journal_id, amount)` composite for the source/destination join; journals by date, group, type, deleted_at |
| Batch mode | `batch_submission` flag | Postpones rules, webhooks and recalculation until a batch-processing event (`UserRequestedBatchProcessing`) |

Observed weaknesses (from reading the code):
- **Period-statistics invalidation may under-delete.**
  - `deleteStatisticsForType` and `deleteStatisticsForPrefix` combine one `where(start <= date AND end >= date)` clause per date with **AND** semantics. When the journals in an event have different dates (splits or batches across periods), only statistics covering *all* those dates are deleted (inference from the query builder nesting).
  - Invalidation is skipped entirely when there is no authenticated user (`if (!auth()->check()) return;`). CLI- or cron-originated changes therefore leave statistics untouched.
  - The admin "flush" page (`DebugController`) deletes all `period_statistics`.
- **Full scans.**
  - `recalculateAll()` loads every live leg of every user into PHP in one `get()`.
  - `CorrectsUnevenAmount` groups all legs.
  - `GroupCollector` loads full result sets before paginating.
- **N+1 in corrections.** Many correction commands loop with `TransactionJournal::find()` per row. That is acceptable for maintenance jobs, but not usable on the request path.

---

## 6. Recompute and maintenance commands

| Command | Class | Effect on balances |
|---|---|---|
| `firefly-iii:refresh-running-balance {--force}` | `app/Console/Commands/System/RecalculatesRunningBalance.php` | `recalculateAll($force)`. With `--force`, marks everything dirty first. Disabled when `use_running_balance` is off |
| `upgrade:610-account-balances {--force}` | `app/Console/Commands/Upgrade/RepairsAccountBalances.php` | One-time `recalculateAll(false)` on upgrade (`firefly-iii:upgrade-database` lists `upgrade:610-account-balance`) |
| `correction:uneven-amounts` | `CorrectsUnevenAmount` | Fixes leg amounts and currencies, then `recalculateAll(false)` if anything changed |
| `correction:recalculate-pc-amounts` | `CorrectsPrimaryCurrencyAmounts` → `app/Services/Internal/Recalculate/PrimaryAmountRecalculationService.php` | Recomputes `native_*` columns on legs, budgets, bills, piggy banks, etc. |
| `correction:recalculates-liabilities` | `TriggersCreditCalculation` → `CreditRecalculateService` | Recomputes `account_meta.current_debt` for liabilities |
| `firefly-iii:force-decimal-size` | `ForcesDecimalSize` | Resizes DECIMAL columns and rounds amounts with more decimals than the currency allows ("can cause data loss") |
| `integrity:total-sums` | `ReportsSums` | Reports per-user Σamount+Σforeign ≠ 0 |
| `/flush` (admin UI) | `app/Http/Controllers/DebugController.php` | Clears caches, deletes all period statistics, recalculates liabilities and running balances |

---

## 7. Period close, locking, immutability and audit

### 7.1 Closed periods and locks: none

- There is no table, setting or validation rule that rejects writes before a date. A search for lock, close or freeze concepts found nothing relevant in `app/` or `config/`.
- Any journal can be edited or deleted at any date. The only gates are:
  - `isEditableGroup()` (`app/Support/Http/Controllers/UserNavigation.php`): Opening balance and Liability credit groups are not editable through the transaction screens. They are maintained via account edit.
  - `isEditableAccount()`: reconciliation and initial-balance accounts cannot be edited.
  - **Reconciled flags** (`transactions.reconciled`). This is a soft lock only. `GroupValidation::preventUpdateReconciled` blocks amount, currency and account fields in an API update only for request rows that also send `reconciled: true`. The web UI has an explicit **unreconcile** endpoint (`EditController::unreconcile`).
- Reconciliation (`ReconcileController`) marks the selected journals' legs `reconciled = true`. If the statement differs, it books a *Reconciliation* journal between the asset account and its per-currency "Reconciliation account" for the difference, dated at the period end. It does not freeze the period.

### 7.2 Audit trail

- Table `audit_log_entries` (`2022_10_01_210238_audit_log_entries.php`) has columns `auditable_id/type` (morph; used for `TransactionJournal` and `TransactionGroup`), `changer_id/type` (a `User`, or a `Rule` when a rule action made the change), `action` string, and `before`/`after` text cast to arrays. It soft-deletes.
- Entries are written by the queued listener `app/Listeners/Model/TransactionGroup/StoresAuditLogEntry.php` in response to `TransactionGroupRequestsAuditLogEntry`. The listener skips no-op changes: equal values, both empty, or equal Carbon instances.
- Sources of entries:
  - `GroupUpdateService` (`update_group_title`);
  - `JournalUpdateService`, for description, date and order (`updateField`), amount (`update_amount`) and foreign amount;
  - 30 rule-action classes in `app/TransactionRules/Actions/*` (tags, notes, budget, category, conversions, `delete_group` / `delete_journal`).
- **Not audited** (verified absence of events in those methods): account or currency changes in `updateAccounts` / `updateCurrency`; category, budget and tag edits by the user; `reconciled` toggles; creation; deletion through the UI or API; opening-balance changes.
- Retention: `DeletedTransactionJournalObserver` calls `$transactionJournal->auditLogEntries()->delete()`, so a journal's history is soft-deleted along with it. Entries are displayed on the transaction page (`app/Http/Controllers/Transaction/ShowController.php` via `ALERepository::getForObject`).
- Separate **file** audit log: the `audit` logging channel (`config/logging.php`) defaults to `audit_daily` (`storage/logs/ff3-audit.log`, 90 days) plus stdout. It is used about 200 times, mostly for validation failures in `app/Http/Requests/*`, webhooks and admin actions. It is not a per-transaction change log.

---

## 8. Worked example: balances across the lifecycle

This continues the data from report 03 §9. Account *Checking* (id 10, EUR, `virtual_balance = 0`) had 1,000.00 before 2026-11-20. Running balance is enabled.

**Step 1: create withdrawal 42.50 on 2026-11-20 (journal 900).**
1. Insert leg 1800 (−42.50, dirty, balances NULL).
2. `CreatedSingleTransactionGroup` → `optimizedCalculation([Checking, Supermarket], 2026-11-20 00:00)`. Here `earliest` = min(journal date 2026-11-20, `getFromInternalDate` default of yesterday = 2026-11-22) = 2026-11-20, assuming "today" is 2026-11-23. `startOfDay()` is then applied.
3. Seed = `balance_after` of Checking's last leg before 2026-11-20 = 1000.00.
4. Leg 1800: before 1000.00, after 957.50, dirty 0.

**Step 2: create the three-way split on 2026-11-21 (journals 902–904, orders 0, 1, 2).** The calculator walks date ASC, **order DESC**, id ASC:

| Leg | Journal (order) | amount | balance_before | balance_after |
|---|---|---|---|---|
| 1808 | 904 (2) | −10.00 | 957.50 | 947.50 |
| 1806 | 903 (1) | −15.00 | 947.50 | 932.50 |
| 1804 | 902 (0) | −40.00 | 932.50 | 892.50 |

The register (date DESC, order ASC) lists 902, 903, 904 on top, then 900. Reading down, the running balances are 892.50, 932.50, 947.50, 957.50, as in a bank statement.

**Step 3: edit journal 900's date to 2026-11-22 (later).**
- `updateField('date')` stores `_internal_previous_date = 2026-11-20` in `journal_meta`.
- The update event recalculates Checking from 2026-11-20: 1808 → 990.00, 1806 → 975.00, 1804 → 935.00, then 1800 → 892.50.
- Without the previous-date meta, recalculation would have started on 2026-11-22. Legs 1804–1808 would have kept balances that still subtract the 42.50.

**Step 4: the header balance at any moment.**
`accountsBalancesOptimized([Checking], now)` → `SUM(amount) WHERE date <= now` = 1000 − 42.50 − 65.00 = **892.50**, plus `virtual_balance`. This SUM is correct even when step 3's event never ran. Only the per-row running balances would be stale or dirty.

**Step 5: reconcile and book a −0.30 difference on 2026-11-30.**
`ReconcileController` marks the selected legs `reconciled = 1` and creates a Reconciliation journal Checking → "Checking reconciliation (EUR)". Because no event fires, that new leg stays `balance_dirty = 1` with a blank running balance in the UI, until another event on Checking or `firefly-iii:refresh-running-balance` runs. The header SUM includes the −0.30 immediately.

---

## 9. Lessons for our Finance Module

1. **Keep one authoritative ledger and derive everything else.** Firefly's correctness rests on `SUM(amount)` over legs. Every cache can be dropped and rebuilt with `refresh-running-balance` and `recalculate-pc-amounts`. Design for "rebuildable from the journal" from day one.
2. **Store running balances in a deterministic, documented total order.** Firefly uses `(date, order, id)` and must keep the calculator, the `getLatestBalance` seed and the collector in sync by hand. Encode the order once, for example as a `posting_seq` per account, and use it everywhere.
3. **Recalculate inside the same database transaction as the write,** or mark dirty transactionally and process from an outbox. Firefly recalculates after the fact through events, and several write paths (reconciliation, single-split delete, bulk updates) skip the event. That is exactly where its balances drift.
4. **Don't build caches you won't maintain.** The `account_balances` table shows the cost of an abandoned snapshot design. If you add snapshots (e.g. month-end balances), give them an owner, a rebuild command and invariants.
5. **Use one cache-invalidation key model.** The "lastActivity generation" key (`CacheProperties`) is simple and safe, but it leaks memory (`Cache::forever`) and invalidates everything on every write. Period statistics use targeted deletes, and those are subtle to get right (the AND-of-dates issue, and skipping when no user is logged in). Prefer versioned keys per account and period.
6. **Be explicit about time.** Firefly stores naive wall-clock datetimes plus a zone name, and toggled a "UTC mode" that a correction command forces back off. Decide on one model: UTC instants plus a ledger "booking date" (date only) in the entity's timezone. Index and filter on the booking date.
7. **Decide on FX semantics for balances.** Firefly computes primary-currency balances two different ways (spot at balance date vs. historical daily). A finance module needs a defined policy: historical rate per posting, plus explicit revaluation entries if required.
8. **Add period close and immutability if the module serves accounting users.**
   - Use lock dates per entity or ledger, enforced in the domain service and ideally in the database.
   - Post corrections as reversing entries instead of in-place edits.
   - Use an append-only audit log that survives deletion of the audited row and covers *all* financial fields (Firefly omits account, currency, category and reconciled changes).
9. **Push pagination and aggregation into SQL.** Firefly's collector loads entire result sets and slices them in PHP, and `recalculateAll` loads every leg into memory. For multi-tenant scale, use keyset pagination on the posting order and chunked recalculation per account.
10. **Show "unknown" rather than wrong.** Firefly's dirty flag lets the UI hide unverified running balances. That is a good pattern for any derived figure that is computed asynchronously.
