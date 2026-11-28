# 09 — Budgets, Categories, Tags, Object Groups and Piggy Banks in Firefly III

> Source: Firefly III shallow clone at commit `e1a90bf` (Nov 2026). All paths are relative to the repo root. Statements are based on reading the code. Where something is an inference rather than a direct reading, it is marked **(inference)**.

---

## Executive summary

Firefly III classifies money movements along **four independent dimensions**, and plans spending with **two layers of budget objects**:

| Concern | Firefly III construct | Cardinality per transaction journal | Storage |
|---|---|---|---|
| Spending envelope (plan vs. actual) | `Budget` + `BudgetLimit` | 0..1, **withdrawals only** | `budget_transaction_journal` |
| Nature of income/expense | `Category` | 0..1, any type | `category_transaction_journal` |
| Free-form cross-cutting labels (trip, project, event) | `Tag` | 0..n | `tag_transaction_journal` |
| Grouping of *master data* (accounts, bills, piggy banks) | `ObjectGroup` | n/a (not on transactions) | `object_groupables` (polymorphic) |
| Savings goals (earmarking cash) | `PiggyBank` | linked through events | `account_piggy_bank`, `piggy_bank_events` |

Key findings:

1. **Budgets have no amount of their own.** The amount lives on `BudgetLimit` rows: one row per budget, per date range, per **currency**. "Spent" is never stored. It is computed on demand as the sum of **withdrawals** linked to the budget in the limit's date range, grouped by currency (`app/Repositories/Budget/OperationsRepository.php`).
2. **"Available budget" is now derived, not entered.** `AvailableBudget` rows are recalculated from the sum of overlapping budget limits whenever a limit is created, updated or deleted. Partly overlapping limits are pro-rated by day (`app/Support/Models/AvailableBudgetCalculator.php`, `app/Repositories/Budget/AvailableBudgetRepository.php::recalculateAmount`).
3. **Auto-budgets** generate the next period's `BudgetLimit` from a daily cron job. There are three modes: **reset** (fixed amount), **rollover** (add the amount and carry forward a positive remainder) and **adjusted** (add the amount and correct for both overspend and underspend). See `app/Jobs/CreateAutoBudgetLimits.php`.
4. **Classification is stored at journal level.** Transaction-level pivots (`budget_transaction`, `category_transaction`) still exist in the schema and on the models. An upgrade command moves their contents to the journal-level pivots and empties them. The query layer (`GroupCollector`) joins only the journal-level tables.
5. **Piggy banks reserve money without moving it.** A piggy bank links to one or more asset accounts through `account_piggy_bank.current_amount`. The "free" balance of an account is its balance minus every piggy-bank reservation on it. Since the 2024-11-30 migration, piggy banks can span several accounts and carry their own currency. The older "repetition" model is end-of-life.

For our Finance Module, the main lessons are:
- Model dimensions (cost centre, department, project) as **separate, typed dimensions** with explicit cardinality.
- Keep **plan amounts as period × currency rows** and **compute actuals from the ledger**.
- Treat **earmarks/reservations as a separate sub-ledger**, so they do not pollute double-entry postings.

---

## 1. Entity overview

```mermaid
erDiagram
    USER_GROUP ||--o{ BUDGET : owns
    BUDGET ||--o{ BUDGET_LIMIT : "amount per period+currency"
    BUDGET ||--o| AUTO_BUDGET : "generator rule"
    USER_GROUP ||--o{ AVAILABLE_BUDGET : "derived per period+currency"
    BUDGET }o--o{ TRANSACTION_JOURNAL : budget_transaction_journal
    CATEGORY }o--o{ TRANSACTION_JOURNAL : category_transaction_journal
    TAG }o--o{ TRANSACTION_JOURNAL : tag_transaction_journal
    BUDGET }o--o{ TRANSACTION : "budget_transaction (legacy)"
    CATEGORY }o--o{ TRANSACTION : "category_transaction (legacy)"
    OBJECT_GROUP }o--o{ ACCOUNT : object_groupables
    OBJECT_GROUP }o--o{ BILL : object_groupables
    OBJECT_GROUP }o--o{ PIGGY_BANK : object_groupables
    PIGGY_BANK }o--o{ ACCOUNT : "account_piggy_bank(current_amount)"
    PIGGY_BANK ||--o{ PIGGY_BANK_EVENT : history
    PIGGY_BANK_EVENT }o--o| TRANSACTION_JOURNAL : "optional link"
    PIGGY_BANK ||--o{ PIGGY_BANK_REPETITION : "EOL"
```

Polymorphic satellites are attached to many of these entities:

| Satellite | Morph columns | Models that declare the relation (verified in `app/Models`) |
|---|---|---|
| `Note` (`notes`) | `noteable_id`, `noteable_type` | Account, Attachment, Bill, Budget, BudgetLimit, Category, PiggyBank, Recurrence, TransactionJournal, TransactionJournalLink |
| `Attachment` (`attachments`) | `attachable_id`, `attachable_type` | Account, Bill, Budget, Category, PiggyBank, Recurrence, Tag, TransactionJournal. `config/firefly.php` → `valid_attachment_models` also lists `Transaction`. |
| `Location` (`locations`) | `locatable_id`, `locatable_type`, `latitude`, `longitude`, `zoom_level` | Account, Tag, TransactionJournal |
| `PeriodStatistic` (`period_statistics`) | `primary_statable_*`, `secondary_statable_*`, `tertiary_statable_*` | Account, Budget, Category, Tag (cache rows, see report 10) |
| `ObjectGroup` (`object_groupables`) | `object_groupable_id`, `object_groupable_type` | Account, Bill, PiggyBank |

---

## 2. Budgets

### 2.1 `Budget` — the envelope (no amount)

`app/Models/Budget.php` and the migrations `2016_06_16_000002_create_main_tables.php` and `2018_03_19_141348_changes_for_v472.php` define the table:

| Column | Notes |
|---|---|
| `id`, `user_id`, `user_group_id` | Ownership. Multi-user "user groups" (financial administrations) were added in 2021–2022. |
| `name` | Unique per user by convention. Renaming a budget also rewrites rule triggers and actions that reference the old name (`BudgetRepository::update` → `updateRuleActions` / `updateRuleTriggers`). |
| `active` | Inactive budgets are skipped by the auto-budget job and by `getActiveBudgets()`. |
| `order` | Display order. |
| `encrypted` | Legacy, hidden. |
| soft deletes | `deleted_at`. |

Relations: `budgetlimits()`, `autoBudgets()`, `transactionJournals()` (via `budget_transaction_journal`), `transactions()` (via legacy `budget_transaction`), `notes()`, `attachments()`, `primaryPeriodStatistics()`.

### 2.2 `BudgetLimit` — the amount for a period and currency

The table started in 2016 as `budget_limits(startdate, amount, repeat_freq, repeats)`. It has changed as follows:

| Migration | Change |
|---|---|
| `2016_12_28_203205_changes_for_v431.php` | `startdate` → `start_date`; adds `end_date`; drops `repeats` and `repeat_freq`. Recurrence moved out of the limit, so each limit is now an explicit date range. |
| `2020_11_12_070604_changes_for_v550.php` | Adds `period` (string, e.g. `monthly`) and `generated` (bool, true when an auto-budget created it). Also adds `budget_transaction_journal.budget_limit_id`. |
| `2024_11_05_062108_add_date_tz_columns.php` | `start_date_tz`, `end_date_tz`. |
| `2024_12_19_061003_add_native_amount_column.php` | `native_amount`, the amount converted to the user's primary currency. |

The `BudgetLimit` model's fillable fields are `budget_id, start_date, end_date, start_date_tz, end_date_tz, amount, transaction_currency_id, native_amount`.

**One amount per budget, per date range, per currency.** `BudgetLimitRepository::store()` rejects a second limit with the same `(budget, start_date, end_date, currency)` with `FireflyException('200027: Budget limit already exists.')`. This check is in code; I did not find a database unique index. The same budget can therefore have, for example, EUR 400 and USD 100 for March.

**Side effects of a limit change** (`app/Listeners/Model/BudgetLimit/ProcessesBudgetLimits.php`):
- Created, Updated and Destroyed events trigger `AvailableBudgetCalculator::recalculateByRange()` for the limit's range and currency (section 2.4).
- Webhook messages fire (`WebhookTrigger::STORE_UPDATE_BUDGET_LIMIT`).
- `BudgetLimitObserver` fills `native_amount` through `ConvertsAmountToPrimaryAmount`. `AutoBudgetObserver` and `AvailableBudgetObserver` do the same for their models.

**Column with no writer:** `budget_transaction_journal.budget_limit_id` exists, but no code in `app/` writes it. The only match for `budget_limit_id` is an array key in `app/Support/Report/Budget/BudgetReportGenerator.php`. Journals are linked to budgets, not to specific limits. Limits are matched to journals by date at query time.

### 2.3 How "spent" is computed

"Spent" is never stored. The core path is `app/Repositories/Budget/OperationsRepository.php::sumExpenses()` and its twin `collectExpenses()`:

```text
GroupCollector
  ->setRange(start, end)
  ->setTypes([Withdrawal])          // only withdrawals count against a budget
  ->setBudgets(budgets)             // INNER filter on budgets.id via budget_transaction_journal
  ->setNormalCurrency(currency)     // optional
  -> getExtractedJournals()
TransactionSummarizer::groupByCurrencyId(journals, 'negative', includeForeign=false)
  => [currency_id => ['sum' => '-123.45', currency_code, ...]]
```

Points to note:
- **Withdrawals only.** `JournalServiceTrait::storeBudget()` calls `sync([])` on the budget link whenever the journal is not a withdrawal. A correction command, `app/Console/Commands/Correction/CorrectsTransferBudgets.php`, cleans up legacy transfers that still have budgets. Transfers and deposits can therefore never consume a budget.
- **Sign.** Spent comes back **negative**. Every formula below adds `spent` to `amount`.
- **Currency.** Sums are grouped by the journal's currency. When "convert to primary" is on, `TransactionSummarizer` switches to `pc_amount` (primary-currency amount), or to the foreign amount when the foreign currency is the primary currency.
- **Liability exclusion is disabled.** Code that would exclude withdrawals into "credit" liabilities is commented out with "2024-12-24 disable the exclusion for now".

**Left and overspent.** `app/Support/Report/Budget/BudgetReportGenerator.php::processLimit()` computes:

```text
left      = max(0, limit.amount + spent_in_limit_period)
overspent = (-spent > limit.amount) ? (spent + limit.amount) : 0     // a negative number
```

If the report period differs from the limit's period, `spent` is measured over the *report* period. `left` and `overspent`, however, use the spend over the *whole limit period*. The API's budget-limit enrichment (`app/Support/JsonApi/Enrichments/BudgetLimitEnrichment.php`) returns `spent` and `pc_spent` per limit by filtering a single bulk `collectExpenses()` call per budget.

"Unbudgeted" spending has its own repository (`app/Repositories/Budget/NoBudgetRepository.php`). It appears as a pseudo-budget with id `0` in reports (`BudgetReportGenerator::noBudgetReport()`).

### 2.4 `AvailableBudget` — the total plan for a period (now derived)

Table (`2016_12_22_150431_changes_for_v430.php`): `user_id, user_group_id, transaction_currency_id, amount, start_date, end_date (+_tz), native_amount`, soft deletes.

Older versions let the user type in "income available to budget". In the current code, available budgets are **maintained automatically from budget limits**:

```mermaid
flowchart LR
    BL[BudgetLimit created/updated/deleted] --> EV[CreatedBudgetLimit / UpdatedBudgetLimit / DestroyedBudgetLimit]
    EV --> L[ProcessesBudgetLimits listener (queued)]
    L --> C[AvailableBudgetCalculator.recalculateByRange]
    C -->|for each period of user's viewRange overlapping the limit| R[refreshAvailableBudget]
    R -->|find or create AB (amount '1' placeholder)| RA[AvailableBudgetRepository.recalculateAmount]
    RA -->|sum of overlapping limits, pro-rated by days| AB[(available_budgets.amount)]
    RA -->|sum == 0| DEL[delete AB]
```

Details from the code:
- The AB period follows the user's **`viewRange` preference** (`1D, 1W, 1M, 3M, 6M, 1Y`). Relative ranges such as `MTD`, `last30`, `QTD` and `YTD` are normalised to `1M`, `3M` or `1Y` in `correctViewRange()`.
- `recalculateAmount()` adds three kinds of limit:
  - limits **equal to** the AB period, in full;
  - limits **contained in** the AB period, in full;
  - limits that **partially overlap** the AB period, as `dailyAmount × overlapDays` (`BudgetLimitRepository::getDailyAmount`).
- An AB whose recalculated amount is zero is **deleted**.
- On destroy, the calculator runs with `create=false` and uses the **primary** currency, not the currency of the deleted limit.
- `AvailableBudgetRepository::cleanup()` removes duplicate ABs (same currency and dates). It also removes ABs in currencies that no budget limit uses.
- The API enrichment (`AvailableBudgetEnrichment`) adds `spent_in_budgets` (withdrawals with any active budget) and `spent_outside_budgets` (withdrawals with no budget) for the AB period.
- The dashboard's "left to spend" box (`app/Api/V1/Controllers/Summary/BasicController.php::getLeftToSpendInfo`) computes `available + spent_in_active_budgets`. It also shows a per-day figure: `left / days_remaining`.

### 2.5 `AutoBudget` — generating limits automatically

Table (`2020_03_13_201950_changes_for_v520.php`): `budget_id, transaction_currency_id, auto_budget_type (tinyint), amount, period (string 50), native_amount`, soft deletes.

`app/Enums/AutoBudgetType.php` and the UI strings in `resources/lang/en_US/firefly.php` define the types:

| Value | Enum | API string | UI wording |
|---|---|---|---|
| 0 / `none` | — | `none` | "No auto-budget" (no row created) |
| 1 | `AUTO_BUDGET_RESET` | `reset` | "Set a fixed amount every period" |
| 2 | `AUTO_BUDGET_ROLLOVER` | `rollover` | "Add an amount every period" |
| 3 | `AUTO_BUDGET_ADJUSTED` | `adjusted` | "Add an amount every period and correct for overspending" |

Periods: `daily, weekly, monthly, quarterly, half_year, yearly`.

**Trigger.** `app/Support/Cronjobs/AutoBudgetCronjob.php` dispatches `app/Jobs/CreateAutoBudgetLimits.php`. The job runs only on a "magic day" for the period:

| Period | Magic day |
|---|---|
| daily | every day |
| weekly | Monday |
| monthly | day 1 |
| quarterly | Jan 1, Apr 1, Jul 1, Oct 1 |
| half_year | Jan 1, Jul 1 |
| yearly | Jan 1 |

The job skips inactive budgets and deletes auto-budgets whose budget no longer exists. It acts only when no limit exists yet for the current period. When a budget is first created with an auto-budget, `BudgetRepository::store()` immediately creates the current period's limit for the full auto amount.

**Algorithms.** Here `A` is the auto amount, `Lp` is the previous period's limit, and `Sp` is the previous period's spend (negative), in the auto-budget currency:

| Mode | New limit for current period | Notes |
|---|---|---|
| reset | `A` | Ignores history. |
| rollover | `A + max(0, Lp + Sp)` | Carries forward a positive remainder. An overspend is forgiven (reset to `A`). If no previous limit exists, uses `A`. |
| adjusted | `X = Lp + A + Sp`: if `X ≥ A`, then `X`; if `0 < X ≤ A`, then `X`; if `X < 0`, then `1` | Carries forward both under- and overspend. A deficit larger than `A` floors the new limit at 1 (a quirk: it is not zero). |

```mermaid
flowchart TD
    S[Cron: magic day for period?] -->|no| E[skip]
    S -->|yes| F{Limit exists for current period?}
    F -->|yes| E
    F -->|no| T{auto_budget_type}
    T -->|reset| R[create limit = A]
    T -->|rollover| P{previous limit exists?}
    P -->|no| R
    P -->|yes| RO["left = Lp + Sp; new = A + max(0,left)"]
    T -->|adjusted| P2{previous limit exists?}
    P2 -->|no| R
    P2 -->|yes| AD["X = Lp + A + Sp; X<0 ⇒ 1"]
```

Two edge cases appear in the `adjusted` branch of `createAdjustedLimit()` **(code reading; not tested)**:
- **X = A exactly.** The first two `if` blocks both match, so the code tries to store a second limit for the same period. The repository's duplicate check would then throw.
- **X = 0 exactly.** No branch matches, so no limit is created.

Generated limits are stored with `generated = true` and `period = autoBudget.period`.

---

## 3. Categories, Tags, Object Groups, Notes, Attachments, Locations

### 3.1 Pivot tables and the "two levels" question

| Pivot | Created in | Level | Used by current code? |
|---|---|---|---|
| `budget_transaction_journal (budget_id, transaction_journal_id, budget_limit_id)` | main tables (2016), plus `budget_limit_id` in v5.5 | **Journal** | Yes. Written by `JournalServiceTrait::storeBudget` and read by `GroupCollector::withBudgetInformation`. |
| `category_transaction_journal (category_id, transaction_journal_id)` | main tables | **Journal** | Yes |
| `tag_transaction_journal (tag_id, transaction_journal_id)`, unique pair; index `idx_ttj_journal_tag` added in `2026_01_28_201901_migrations_01_2026.php` | main tables | **Journal** | Yes |
| `budget_transaction (budget_id, transaction_id)` | main tables | Transaction (leg) | Legacy only |
| `category_transaction (category_id, transaction_id)` | main tables | Transaction (leg) | Legacy only |
| *(no `tag_transaction`)* | — | — | Tags have always been journal-level only. |

**Why both levels exist.** In Firefly III a *journal* is one economic event. It has two *transaction* rows (legs), a source with a negative amount and a destination with a positive amount. A split is a `TransactionGroup` containing several journals. The schema shows that budgets and categories could originally be attached per leg. Today:

- `app/Console/Commands/Upgrade/UpgradesJournalMetaData.php` reads `budget_transaction` and `category_transaction`, copies the first leg's budget or category onto the journal when it differs, then **deletes all rows** from both transaction-level tables.
- `TransactionJournal::budgets()`, `categories()` and `tags()` are the relations written by the services.
- `GroupCollector` (`app/Helpers/Collector/Extensions/MetaCollection.php`) joins only `budget_transaction_journal`, `category_transaction_journal` and `tag_transaction_journal`.
- `Budget::transactions()`, `Category::transactions()` and `Transaction::budgets()/categories()` remain for the upgrade path and destroy services (`BudgetDestroyService` deletes from both tables).

**(Inference)** The transaction-level pivots date from before splits became groups of journals. At that time, per-line classification needed per-leg links. Once each split line became its own journal, journal-level links were enough, so the leg-level tables were frozen and drained. The design lesson is to **classify the economic line, not the posting leg**. Both legs of a double entry share one dimension set.

**Cardinality as enforced by services:**
- Budget: `sync([$budget->id])`, so at most one per journal, and only on withdrawals.
- Category: `sync([$category->id])`, so at most one per journal, on any type.
- Tags: `sync($set)`, so many per journal. Tags are created on the fly by `TagFactory::findOrCreate`.

### 3.2 Category

`app/Models/Category.php` has fillable fields `user_id, user_group_id, name, color`. The `color` column (6-char hex, nullable) was added in `2026_10_09_062600_migrations_10_2026.php`. Categories have notes, attachments and period statistics. There is no hierarchy (no `parent_id`) and no "type" (income vs expense). The same category can classify deposits, withdrawals and transfers. The category repositories (`app/Repositories/Category/OperationsRepository.php`) have separate `listExpenses` (withdrawals), `listIncome` (deposits), `listTransferredIn/Out` and `sumTransfers`. "No category" is handled by `NoCategoryRepository`.

### 3.3 Tag and tag modes

`app/Models/Tag.php` has fillable fields `user_id, user_group_id, tag, date, date_tz, description, tag_mode`. A tag can carry a **date** (for example an event), a **description**, **locations** (morph) and **attachments**.

Tag modes:
- The original column was `tagMode`, and the old repository supported several modes. `2025_07_10_065736_rename_tag_mode.php` renamed it to `tag_mode`. (The migration's guard checks `piggy_banks` for the new column instead of `tags`, which is a harmless quirk.)
- In the current code, the only value written is `'nothing'` (`app/Factory/TagFactory.php`). No other code path reads `tag_mode`. **Tag modes are effectively retired.** Tags are plain many-to-many labels.

Tags are the most flexible reporting dimension. The tag report and the insight endpoints can slice income, expense and transfers by tag (see report 10). Filtering by several tags uses a collector *post-filter* in PHP rather than SQL (`MetaCollection::setTags`, with comments referencing issues #10898 and #11473).

### 3.4 ObjectGroup

Tables `object_groups(id, user_id, user_group_id, title, order)` and `object_groupables(object_group_id, object_groupable_id, object_groupable_type)` come from `2020_06_07_063612_changes_for_v530.php` and `2023_08_11_192521_upgrade_og_table.php`. `ObjectGroup` uses `morphedByMany` for **Account, Bill and PiggyBank**. Object groups are a UI-only grouping for *master data*, such as "Savings goals 2026" or "Household bills". They never attach to transactions and do not drive reports. `PiggyBankFactory::store()` finds or creates a group by title (`CreatesObjectGroups` trait) and syncs a single group.

### 3.5 Notes, Attachments, Locations

- **Note** (`notes`, `2016_10_22_075804_changes_for_v410.php`): `noteable_*`, `title`, `text`. A journal has at most one note in practice: `JournalServiceTrait::storeNotes` updates the first note, or deletes it when the text is empty. Notes are searchable (`notes_contains`, …) and exported.
- **Attachment** (`attachments`): `attachable_*`, `md5`, `filename`, `title`, `description`, `mime`, `size`, `uploaded`. Its own `notes` column was dropped in v4.7.2; attachments now have notes through the polymorphic `Note`. The allowed MIME list is `config/firefly.php → allowedMimes`.
- **Location** (`locations`, `2019_12_28_191351_make_locations_table.php`): `locatable_*`, `latitude`, `longitude`, `zoom_level`. Used for accounts, tags and journals. `TransactionJournalFactory::storeLocation` writes the journal location.

---

## 4. Piggy banks: savings goals that reserve money without moving it

### 4.1 Data model and its evolution

| Era | Structure |
|---|---|
| ≤ v6.1 | `piggy_banks.account_id` (exactly one account), `targetamount`, `startdate`, `targetdate`; saved amount in `piggy_bank_repetitions.currentamount`. |
| `2024_11_30_075826_multi_piggy.php` | `account_id` made nullable (FK `set null`); **`transaction_currency_id`** added to the piggy bank; columns renamed to `target_amount`, `start_date`, `target_date` (and on repetitions `current_amount`, …). New pivot **`account_piggy_bank(account_id, piggy_bank_id, current_amount)`** with unique `(account_id, piggy_bank_id)`. |
| `2024_12_19_061003_add_native_amount_column.php` | `piggy_banks.native_target_amount`, `account_piggy_bank.native_current_amount`, `piggy_bank_events.native_amount`. |

The data migration is `app/Console/Commands/Upgrade/UpgradesMultiPiggyBanks.php`. For each old piggy bank it:
1. sets the currency to the account's currency;
2. moves `repetition.current_amount` into the pivot for the original account;
3. sets `account_id = null`;
4. **deletes all repetitions**.

`PiggyBankRepository::getRepetition()` now throws `"[b] Piggy bank repetitions are EOL."` unless called with `$overrule = true`.

Current `PiggyBank` fillable fields: `name, order, target_amount, start_date(_tz), target_date(_tz), active, transaction_currency_id, native_target_amount`. A `target_amount` of `0` means "no target" (an open-ended pot). Relations: `accounts()` (pivot with `current_amount`, `native_current_amount`), `piggyBankEvents()`, `objectGroups()`, `notes()`, `attachments()`, and the legacy `account()` and `piggyBankRepetitions()`.

`PiggyBankEvent`: `piggy_bank_id, transaction_journal_id (nullable, FK set null), date, date_tz, amount (signed), native_amount`.

### 4.2 How the "reservation" works

There are **no postings** for a piggy bank. Money stays in the asset account. The piggy bank records how much of that account's balance is earmarked:

```text
saved(piggy)                 = Σ account_piggy_bank.current_amount over linked accounts
free_balance(account, date)  = account_balance(account, date) − Σ current_amount of ALL piggies on that account
```

These come from `PiggyBankRepository::getCurrentAmount()` and `leftOnAccount()`. `leftOnAccount` uses `Steam::accountsBalancesOptimized()` for the balance.

**Guardrails** (`app/Repositories/PiggyBank/ModifiesPiggyBanks.php`):
- `canAddAmount(piggy, account, x)`: `x ≤ min(free_balance(account), target − saved)`. The target term applies only if the target is not zero. You cannot earmark more than the unreserved balance, nor more than the remaining goal.
- `canRemoveAmount(piggy, account, x)`: `x ≤ current_amount on that account`.
- `addAmount` / `removeAmount` update the pivot and recompute `native_current_amount` through `ExchangeRateConverter` when the piggy currency differs from the primary currency. Both fire `PiggyBankAmountIsChanged`.
- `removeAmountFromAll` drains the linked accounts in order until the requested amount is removed.
- `setCurrentAmount` is a legacy, repetition-based path that caps at the target.

**History.** The queued listener `app/Listeners/Model/PiggyBank/CreatesPiggyBankEventForChangedAmount.php` writes a `PiggyBankEvent` for each change, dated to the journal's date when one exists. It refuses a second event for the same `(piggy, journal)` pair.

### 4.3 Linking piggy banks to transactions

There are two ways to link a piggy bank to a transaction. Both decide the direction from **which side of the journal touches a linked account**.

```mermaid
sequenceDiagram
    participant U as User/API
    participant F as TransactionJournalFactory
    participant PE as PiggyBankEventFactory
    participant R as PiggyBankRepository
    participant L as CreatesPiggyBankEventForChangedAmount
    U->>F: store journal with piggy_bank_id / name
    F->>PE: create(journal, piggy)
    PE->>R: getExactAmount(piggy, journal)
    Note over R: source acct ∈ piggy.accounts ⇒ negative (withdraw from pot)<br/>destination acct ∈ piggy.accounts ⇒ positive (add to pot)<br/>both ⇒ 0; currency must match amount or foreign amount<br/>cap at room (target − saved) or at saved
    R-->>PE: signed amount
    PE->>R: addAmountToPiggyBank(piggy, amount, journal)
    R->>R: addAmount / removeAmount on pivot
    R-->>L: event PiggyBankAmountIsChanged
    L->>L: insert piggy_bank_events row (dedupe per journal)
```

1. **At journal creation.** `TransactionJournalFactory::storePiggyEvent()` → `PiggyBankEventFactory::create()` → `getExactAmount()`. Points to note:
   - The amount is taken from the leg whose currency equals the linked account's currency, using either the main or the foreign amount. If neither leg matches, the amount is 0.
   - A positive amount is capped at the remaining room. A negative amount is capped at what is saved.
2. **Through a rule action.** `app/TransactionRules/Actions/UpdatePiggyBank.php` adds or removes the transaction's amount when exactly one side is linked. It writes audit-log entries (`add_to_piggy` / `remove_from_piggy`) and refuses when the piggy bank already has an event for the journal.
3. **Manual adjustments.** Editing `current_amount` per account in the piggy-bank form goes through `PiggyBankFactory::linkToAccountIds`. One event is fired for the net difference in the total. (Per-account events were disabled for issue #10990.)

### 4.4 Derived goal metrics

`app/Support/JsonApi/Enrichments/PiggyBankEnrichment.php` exposes `current_amount` (total and per account), `left_to_save = target − current`, and `save_per_month`:

```text
if target > current and both start_date and target_date are set:
    months = ceil(diffInMonths(start_date, target_date))
    save_per_month = (target − current) / months   (or the full remainder if months == 0)
else 0
```

Each figure also has a `pc_` (primary-currency) twin.

---

## 5. Lessons for our Finance Module

### 5.1 Dimensions: cost centres, departments, projects

| Firefly III pattern | What to copy | What to change for a business ledger |
|---|---|---|
| One budget and one category per journal (single-valued), many tags (multi-valued) | Make cardinality explicit per dimension. Cost centre and department should be **single-valued and mandatory** on P&L lines. Projects can be optional and single-valued. "Tags" stay free-form and multi-valued. | Enforce at DB level (FK column on the line, or a pivot with a unique constraint), not only in services. Firefly enforces "one budget" only through `sync([id])`. |
| Classification at **journal (economic line)** level; leg-level pivots retired | Attach dimensions to the **document line / journal line** that represents the economic event. | In a business GL you may need a dimension per *posting line* (e.g. revenue split across cost centres in one invoice). Model that as several lines, as Firefly does with split journals in a group, rather than as dimensions on legs. |
| Category has no hierarchy and no type | — | Add `parent_id` and a type (income, expense, COGS, …) so P&L roll-ups are possible. Map categories to GL accounts, or replace them with a chart of accounts. |
| `ObjectGroup` for master-data grouping (UI only) | A lightweight, user-defined grouping for master data is useful (vendor groups, asset groups). | Keep it out of reporting logic, or make it a formal hierarchy if reports depend on it. |
| Renaming a budget rewrites rule text | Rules that reference dimensions by **name** are brittle. | Reference dimensions by ID in rules. |
| Polymorphic notes, attachments, locations | One polymorphic attachment/note table across entities works well. | Add retention metadata and access control per attachment for audit evidence. |

### 5.2 Budgets vs actuals

| Firefly III mechanism | Lesson |
|---|---|
| Plan stored as `(budget, start, end, currency, amount)` rows; actuals computed from transactions | Store plans as **period × dimension × currency** facts. Never store "actual" or "spent" on the plan row; derive it from the ledger, or from a cache that is invalidated on posting. |
| Only withdrawals consume a budget | A business budget usually covers **expense GL accounts** (including accruals and depreciation), and income budgets are equally important. Define "actual" by account type, not by transaction type. |
| Pro-rating of partially overlapping limits by day (`getDailyAmount × overlapDays`) | Useful for comparing a quarterly budget with a monthly report. Make the phasing method explicit: straight-line by day, by working day, or by a seasonal profile. |
| Auto-budget reset, rollover and adjusted | These map directly onto **budget carry-forward policies**: no carry-forward, carry unspent only, carry over- and underspend. Store the policy on the budget line and **generate the next period's plan rows by a job**, keeping `generated = true` for traceability. Avoid magic constants (Firefly floors at `1`) and test the boundary cases (X = A, X = 0). |
| `AvailableBudget` auto-derived as the sum of limits per view range | For a business, distinguish **funding (available)** from **allocations (budget lines)** explicitly. Firefly now collapses them, so "available" equals "allocated", which hides unallocated headroom. |
| Per-currency limits with a cached `native_amount` | Budget in the cost centre's functional currency, and store the rate used for consolidation. Firefly converts at "today" in observers, which is fine for a dashboard but not for audited budget-vs-actual. |
| "No budget" pseudo-bucket | Always report an **unassigned** bucket per dimension. Firefly does this for budget, category and tag. |

### 5.3 Earmarks and reservations (piggy banks)

- Firefly's piggy bank is effectively an **encumbrance / earmark sub-ledger**: a reservation against an account balance that does not create postings. The useful parts are the invariants:
  - reserved ≤ balance;
  - reserved ≤ goal;
  - "free balance" = balance − reservations.
- For a business module, the same pattern fits **commitments** (purchase orders), **ring-fenced funds** (grants, project funds) and **cash reserves**. Keep reservations out of the double-entry ledger, but:
  - record each change as an immutable event with a reason and an optional source document (as `piggy_bank_events` does);
  - allow one reservation to span several bank accounts with a per-account split (as `account_piggy_bank` does);
  - give each reservation an explicit currency, and convert only for display.
- Avoid Firefly's ambiguity when both sides of a transfer touch linked accounts (it simply returns 0). Require the user, or a rule, to state the direction explicitly.

### 5.4 Suggested minimal schema (derived from these lessons)

```mermaid
erDiagram
    DIMENSION_TYPE ||--o{ DIMENSION_VALUE : has
    DIMENSION_VALUE ||--o{ DIMENSION_VALUE : parent
    JOURNAL_LINE }o--o{ DIMENSION_VALUE : "line_dimension (unique per type if single-valued)"
    BUDGET_VERSION ||--o{ BUDGET_LINE : contains
    BUDGET_LINE }o--|| GL_ACCOUNT : for
    BUDGET_LINE }o--o{ DIMENSION_VALUE : for
    BUDGET_LINE ||--o{ BUDGET_PERIOD_AMOUNT : "period x currency"
    BUDGET_LINE ||--o| CARRY_FORWARD_POLICY : "none / unspent / full"
    RESERVATION ||--o{ RESERVATION_ALLOCATION : "per bank account"
    RESERVATION ||--o{ RESERVATION_EVENT : history
```
