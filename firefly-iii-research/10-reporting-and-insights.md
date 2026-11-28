# 10 — Reporting, Charts, Insights, Net Worth, Export and Search in Firefly III

> Source: Firefly III shallow clone at commit `e1a90bf` (Nov 2026). All paths are relative to the repo root. Statements are based on reading the code. **(inference)** marks interpretation that goes beyond what the code directly shows.

---

## Executive summary

Firefly III's reporting is a **query-time, cash-basis, personal-finance** reporting stack. It has six layers:

1. **One query engine.** Every report, chart, insight, export and search goes through `GroupCollector` (`app/Helpers/Collector/GroupCollector.php` plus extensions). It joins each journal to its *source* leg (amount < 0) and its *destination* leg, so each journal is one row.
2. **Thin aggregation repositories.** The `OperationsRepository` classes for budgets, categories, tags and accounts, plus `AccountTasker`, filter by transaction type (withdrawal = expense, deposit = income, transfer). `TransactionSummarizer` groups the results **by currency**.
3. **Six web report types.** **Default** (standard), **Audit**, **Budget**, **Category**, **Tag** and **Double** (asset vs. expense/revenue counterparty). Each has Month, Year and Multi-Year variants, chosen by date span. The report page is a shell; each block is loaded by AJAX from `report-data.*` and `chart.*` endpoints and cached.
4. **API analytics.**
   - `/v1/insight/{expense|income|transfer}/…` gives totals sliced by account, budget, category, tag or bill, including "no-X" buckets.
   - `/v1/summary/basic` gives dashboard KPIs: balance, spent, earned, bills paid/unpaid, left to spend, net worth.
   - `/v1/chart/*` gives Chart.js-style series.
5. **Caching.**
   - `CacheProperties` is a hash-keyed `Cache::forever`. It is invalidated implicitly because the key includes the user's `lastActivity` marker.
   - Since 2025, a persistent **`period_statistics`** table stores per-period, per-currency sums for accounts, categories, tags and budgets. Rows are deleted when transactions in those periods change.
6. **Export** is **CSV only** (API, web and CLI). It covers transactions with metadata, accounts, budgets (limits), categories, tags, bills, piggy banks, recurring transactions and rules. Formula injection is escaped.

**What is missing for a business finance module.** There is no chart of accounts, so there is no true **P&L** by GL account. There is no **balance sheet** beyond "net worth" (the sum of asset and liability balances). There is no **cash-flow statement**, accruals, period close or trial balance. "Income vs expense" is cash-basis, is computed per selection of asset accounts, and counts transfers out of the selection as expenses. These gaps and the parts worth copying are listed in section 10.

---

## 1. Reporting architecture

```mermaid
flowchart TB
    subgraph Storage
      TJ[(transaction_journals)]
      TR[(transactions: source/destination legs)]
      PIV[(budget/category/tag pivots)]
      PS[(period_statistics)]
      AB[(available_budgets / budget_limits)]
    end
    GC[GroupCollector<br/>app/Helpers/Collector] --> TJ & TR & PIV
    subgraph Repositories
      BO[Budget\OperationsRepository]
      CO[Category\OperationsRepository]
      TO[Tag\OperationsRepository]
      AT[Account\AccountTasker]
      NW[Helpers\Report\NetWorth]
    end
    GC --> BO & CO & TO & AT
    NW --> STEAM[Support\Steam::accountsBalancesOptimized] --> TR
    BO & CO & TO --> TS[Report\Summarizer\TransactionSummarizer<br/>group by currency]
    subgraph Generators
      RG[Generator\Report\*\{Month,Year,MultiYear}ReportGenerator]
      BRG[Support\Report\Budget\BudgetReportGenerator]
      CRG[Support\Report\Category\CategoryReportGenerator]
      CJ[Generator\Chart\Basic\ChartJsGenerator]
    end
    subgraph Delivery
      WEB[Http\Controllers\ReportController + Report\* partials]
      CH[Http\Controllers\Chart\*]
      API[Api\V1\Controllers\Insight\*, Summary\BasicController, Chart\*]
      EXP[Support\Export\ExportDataGenerator]
      PO[Support\Http\Controllers\PeriodOverview]
    end
    TS --> BRG & CRG --> WEB
    RG --> WEB
    TS --> API
    CJ --> CH
    PO --> PS
    GC --> EXP
    WEB & CH -. CacheProperties .-> CACHE[(Laravel cache: file by default)]
```

How the collector shapes rows: the base query left-joins `transactions as source` (with `source.amount < 0`) and `transactions as destination` to each journal (`GroupCollector.php`, lines ~1092–1144). Every extracted "journal" array therefore has `amount` (the source amount, negative), `source_account_id`, `destination_account_id`, currency and foreign-currency fields, and `pc_amount`. Optional joins add budget, category, tag, bill and note fields (`withBudgetInformation()`, `withCategoryInformation()`, and so on, in `Extensions/MetaCollection.php`). Three account filters drive most report semantics:

| Collector call | Meaning |
|---|---|
| `setAccounts($a)` | Source **or** destination in `$a`. |
| `setSourceAccounts($a)` / `setDestinationAccounts($a)` | One side only. |
| `setXorAccounts($a)` | Exactly one side in `$a`, so movements *inside* the selected set are excluded. Used by the balance and operations charts (`Extensions/AccountCollection.php::setXorAccounts`). |

---

## 2. Web report types

### 2.1 Entry point and period selection

`app/Http/Controllers/ReportController.php`:
- `index()` lists selectable accounts of types Default, Asset, Debt, Loan and Mortgage, grouped by account role. It also builds month/year shortcuts from `ReportHelper::listOfMonths()`, which supports a **custom fiscal year** through `FiscalHelperInterface` and the `customFiscalYear` preference.
- `postIndex()` redirects to one of the routes `reports.report.{default|audit|budget|category|tag|double}`.
- Each action calls `ReportGeneratorFactory::reportGenerator($type, $start, $end)` (`app/Generator/Report/ReportGeneratorFactory.php`). The factory picks the period variant:

```text
diffInMonths(start,end) >  1  → "Year"
diffInMonths(start,end) > 12  → "MultiYear"
otherwise                     → "Month"
class = FireflyIII\Generator\Report\{Type}\{Period}ReportGenerator
```

Only **Standard** has three different templates. For Audit, Budget, Category, Tag and Account, the Year and MultiYear classes simply `extend MonthReportGenerator {}`.

The generators do little work. They render a Blade view (`resources/views/reports/{default,audit,budget,category,tag,double}/…`) that contains placeholders plus JavaScript URLs. The browser then fetches each block separately.

### 2.2 Report catalogue

| Type (UI) | Generator | Inputs | What it shows (blocks → endpoints) |
|---|---|---|---|
| **Default / Standard**, month | `Standard/MonthReportGenerator` → `reports.default.month` | asset accounts, dates | Account balances (start/end/difference) `report-data.account.general`; income vs expenses `report-data.operations.operations`; income by source `…operations.income`; expenses by destination `…operations.expenses`; budgets table `report-data.budget.general`; categories `report-data.category.operations`; budgets split by account `report-data.balance.general`; bills `report-data.bills.overview`; account chart `chart.account.report`. |
| **Default**, year / multi-year | `Standard/YearReportGenerator`, `MultiYearReportGenerator` | same | Adds the **net-worth line chart** `chart.report.net-worth` and the income/expense bar chart `chart.report.operations`; budget-per-period `report-data.budget.period`; category expense/income per period `report-data.category.expenses/income`. |
| **Audit** | `Audit/MonthReportGenerator` → `reports.audit.report` | asset accounts, dates | A running-balance ledger per account (section 2.4). |
| **Budget** | `Budget/MonthReportGenerator` → `reports.budget.month` | accounts, budgets | Pie charts of spend by budget, category, source account and destination account (`chart.budget.*`); account-per-budget matrix; per-budget totals; average and top expenses (`report-data.budget.*`); main per-period chart `chart.budget.main`. |
| **Category** | `Category/MonthReportGenerator` → `reports.category.month` | accounts, categories | Same structure as Budget, but for **both expense and income** (`chart.category.{category,budget}-expense`, `category-income`, `source-/dest-expense/income`; `report-data.category.{accounts,categories,avg-*,top-*}`). |
| **Tag** | `Tag/MonthReportGenerator` → `reports.tag.month` | accounts, tags | Same as Category plus tag-vs-tag pies (`chart.tag.tag-expense/income`). |
| **Double** ("expense/revenue account report") | `Account/MonthReportGenerator` → `reports.double.report` | asset accounts + counterparty accounts | For selected expense/revenue (and liability) counterparties: operations per counterparty, operations per asset, average and top expenses/income, and pies by budget, category and tag (`report-data.double.*`, `chart.double.*`). Options list expense, revenue, loan, debt and mortgage accounts (`RenderPartialViews::doubleReportOptions`). |

### 2.3 Semantics worth knowing

- **Expense and income in the default report** (`app/Repositories/Account/AccountTasker.php`):
  - `getExpenseReport` = withdrawals **and transfers** whose source is in the selection and whose destination is **not**, grouped by destination.
  - `getIncomeReport` = deposits **and transfers** into the selection from outside it, grouped by source.
  - So the report measures money leaving or entering the *selected set of accounts*. A transfer to an unselected savings account counts as an "expense". This is a cash-movement view, not an accrual P&L.
- **Account balances block.** `getAccountReport` uses `Steam::accountsBalancesInRange` for "the day before start" and "end". If the account's first journal is an opening balance on the start date, it uses the opening amount instead. Totals are per currency.
- **Budget block** (`app/Support/Report/Budget/BudgetReportGenerator.php`). For each budget limit overlapping the report: budgeted, spent, left, overspent, and percentage of totals. Plus a "no budget" row. When the limit period differs from the report period, left and overspent use the spend over the whole limit period (see report 09).
- **Balance block** ("budgets split by account", `app/Http/Controllers/Report/BalanceController.php`). A budget × source-account matrix of withdrawals.
- **Category operations** (`app/Support/Report/Category/CategoryReportGenerator.php`). Spent and earned per category per currency, with "no category" from `NoCategoryRepository`.

### 2.4 The Audit report

`app/Generator/Report/Audit/MonthReportGenerator.php::getAuditReport()` builds a **per-account ledger with running balance**. For each selected account:

1. Collect all journals touching the account in the range, with account, budget, category, bill and notes information.
2. Get the opening balance at `start − 1 day 23:59:59` via `Steam::accountsBalancesOptimized`.
3. Walk the journals in chronological order. Each row gets `balance_before`, a signed `amount` (positive when the account is the destination; the foreign amount when the account currency equals the foreign currency) and `balance_after`.
4. Enrich each row with six journal meta dates: `interest_date`, `book_date`, `process_date`, `due_date`, `payment_date`, `invoice_date`.
5. Return `dayBeforeBalance` and `endBalance` so the user can **reconcile the computed running total with the stored balance at the end**.

The view has hideable columns: `buttons, icon, description, balance_before, amount, balance_after, date, from, to, budget, category, bill, create_date, update_date, notes, interest_date, book_date, process_date, due_date, payment_date, invoice_date`. The default set shown is `icon, description, balance_before, amount, balance_after, date, to`.

The Audit report is the closest Firefly gets to an **account statement / GL detail report**. It is not an audit *trail* of who changed what. That separate mechanism is `AuditLogEntry` (`TransactionJournal::auditLogEntries()`), which rule actions write to.

### 2.5 Report caching

Most `report-data.*` partials and many chart endpoints wrap their output in `app/Support/CacheProperties.php`:

```text
key = sha256( user_id ‖ Preferences::lastActivity() ‖ Steam::anonymous() ‖ caller properties… )[0:16]
store: Cache::forever(key, renderedHtmlOrArray)
```

- **Invalidation is implicit.** `Preferences::mark()` writes a new `lastActivity` microtime. It is called from about 100 write paths. Any change therefore produces new keys, and old entries are orphaned rather than deleted.
- The cache store defaults to `file` (`config/cache.php`: `CACHE_STORE` or `CACHE_DRIVER`, default `file`).
- **Gaps in caching.** Some endpoints have their cache read commented out: `Report\BudgetController::period`, which still writes; and `Chart\ReportController::operations`. The `Chart/*ReportController` classes (Budget, Category, Double, Tag) do not use `CacheProperties` at all. Counted per file: Account 6, Budget 8, Category 5, Transaction 4, Report 2, Bill 2, PiggyBank 1, ExpenseReport 1, and 0 for the four `*ReportController`s.

---

## 3. Charts

### 3.1 Web charts (Chart.js)

`app/Generator/Chart/Basic/ChartJsGenerator.php` implements `GeneratorInterface` with four shapers:

| Method | Output |
|---|---|
| `singleSet($label, $data)` | One dataset. |
| `multiSet($data, $labels)` | Several datasets (`label`, `type` line or bar, `data`, optional `yAxisID`, `fill`, `currency_symbol`, `backgroundColor`). Labels are taken from the first set's `entries` keys. |
| `pieChart($data)` | A pie. |
| `multiCurrencyPieChart($data)` | A pie whose slices carry a currency. |

Chart controllers in `app/Http/Controllers/Chart/` (Account, Bill, Budget, BudgetReport, Category, CategoryReport, DoubleReport, ExpenseReport, PiggyBank, Report, TagReport, Transaction) produce the arrays.

- **Net worth over time** (`Chart\ReportController::netWorth`):
  - samples `NetWorth::byAccounts()` **every 7 days** from start to end, at 23:59:59 of the previous day;
  - filters accounts on `include_net_worth`;
  - produces one line per currency.
  - A TODO in the code says "get liabilities and include those as well?". Liability accounts are included only if the user selected them in the report form.
- **Income vs expenses** (`Chart\ReportController::operations`):
  - uses `setXorAccounts` (internal transfers excluded) across withdrawals, deposits, reconciliations and transfers;
  - buckets by `Navigation::preferredCarbonFormat` (day, month or year depending on the span);
  - classifies as **earned** a deposit, or a transfer, reconciliation or opening balance whose destination is in the selection; everything else is **spent**.
- **Dashboard budget chart** (`app/Support/Chart/Budget/FrontpageChartGenerator.php`): three stacked bar series per active budget, "spent in budget", "left to spend" and "overspent".
- **Category charts** (`app/Support/Chart/Category/FrontpageChartGenerator.php`, `WholePeriodChartGenerator.php`).
- `app/Support/Chart/ChartData.php` is a small builder for API v2-style series. It requires `start`, `date`, `end` and `entries` on each series.

### 3.2 API chart endpoints (`app/Api/V1/Controllers/Chart`)

| Route (`routes/api.php`) | Controller | Content |
|---|---|---|
| `GET /v1/chart/account/overview` | `AccountController::overview` | Balance line per account over a period with a `period` granularity (default `1D`). |
| `GET /v1/chart/balance/balance` | `BalanceController::balance` | Income/expense per period per currency for an account set. Uses the XOR filter and all four movement types. Grouped by `Support\Http\Api\AccountBalanceGrouped`. |
| `GET /v1/chart/budget/overview` | `BudgetController::overview` | Per budget, per currency: `budgeted, spent, left, overspent` (bar). |
| `GET /v1/chart/budget/overview-with-limits` | `BudgetController::overviewWithBudgetLimits` | Same, broken down by budget limit (requires a same-period date range). |
| `GET /v1/chart/category/overview` | `CategoryController::overview` | Per category, per currency: `spent` and `earned` (withdrawals and deposits), sorted by magnitude. |

All of them use the `CleansChartData` trait to normalise output.

---

## 4. Insight API (`app/Api/V1/Controllers/Insight`)

Insight endpoints return **flat totals** (`[{id, name, difference, difference_float, currency_id, currency_code}]`) for a `start`–`end` window. Optional filters are parsed by `app/Api/V1/Requests/Insight/GenericRequest.php`: `accounts[]`, `budgets[]`, `categories[]`, `tags[]`, `bills[]`, split into asset, expense and revenue account sets.

| Group | Endpoints (`/v1/insight/...`) | Base set | Grouping |
|---|---|---|---|
| **Expense** | `expense/expense`, `expense/asset`, `expense/total`, `expense/budget`, `expense/no-budget`, `expense/category`, `expense/no-category`, `expense/tag`, `expense/no-tag`, `expense/bill` (alias `subscription`), `expense/no-bill` (alias `no-subscription`) | Withdrawals from the given asset accounts | By destination expense account, source asset account, total, budget, category, tag, bill, and each "no-X" bucket |
| **Income** | `income/revenue`, `income/asset`, `income/total`, `income/category`, `income/no-category`, `income/tag`, `income/no-tag` | Deposits | By revenue account, asset account, total, category, tag |
| **Transfer** | `transfer/asset`, `transfer/category`, `transfer/no-category`, `transfer/tag`, `transfer/no-tag`, `transfer/total` | Transfers | By asset account, category, tag |

Implementation notes:
- `Expense\BudgetController::budget` loops over budgets (all active ones if none are given) and calls `Budget\OperationsRepository::sumExpenses()` once per budget. This is **N queries for N budgets**.
- `Expense\PeriodController::total` collects all withdrawals and sums them per currency. With "convert to primary" on, it uses `Amount::getAmountFromJournal` and re-labels to the primary currency, unless the journal's foreign currency already is the primary currency.
- `Expense\TagController` uses the collector directly and splits amounts per tag (a journal with two tags appears under both). `noTag` covers withdrawals without tags.

**(Inference)** These endpoints are the building blocks for client-side dashboards. They are not reports in themselves: they hold no comparison, period-over-period or budget logic.

---

## 5. "Basic summary" API (`/v1/summary/basic`)

`app/Api/V1/Controllers/Summary/BasicController.php::basic()` merges four blocks, keyed by `"{metric}-in-{CUR}"`. It can be filtered to one currency with `code`.

| Key | Computation |
|---|---|
| `balance-in-X` | Σ deposits (positive) + Σ withdrawals (negative) in `[start, end]`. Transfers are ignored. `sub_title` shows "spent + earned". |
| `spent-in-X` | Σ withdrawals in range. |
| `earned-in-X` | Σ deposits in range. |
| `bills-paid-in-X` / `bills-unpaid-in-X` | `BillRepository::sumPaidInRange` / `sumUnpaidInRange`. |
| `left-to-spend-in-X` | `available_budget(period) + spent_in_active_budgets(period)`. The period is the user's view range containing `start`. `sub_title` = left ÷ days remaining until `end` (0 if negative). If no available budget exists, it falls back to plain "spent" with `no_available_budgets = true`. |
| `net-worth-in-X` | `NetWorth::byAccounts(active Asset, Default, Loan, Mortgage and Debt accounts with include_net_worth ≠ 0, end)`. |

With "convert to primary" on, the foreign-currency sums are converted with `ExchangeRateConverter` **at the period start date** and collapsed into the primary currency.

Code observation **(not tested)**: the withdrawal collector in `getBalanceInformation` calls `->setPage($this->parameters->get('page'))`. `GroupCollector::getGroups()` slices results only when both a limit and a page are set, so this probably has no effect unless a limit is applied elsewhere.

---

## 6. Net worth

`app/Helpers/Report/NetWorth.php::byAccounts(Collection $accounts, Carbon $date)`:

```text
balances = Steam::accountsBalancesOptimized(accounts, date, primary, convertToPrimary)
    // SUM(transactions.amount) per account & currency
    // where journal.date <= date and journal not soft-deleted, plus virtual_balance
for each account:
    currency = account currency (or primary)
    value    = balance − virtual_balance            // virtual balance always removed again
    if convertToPrimary and currency ≠ primary: use pc_balance − native_virtual_balance
    netWorth[currency] += value
cache via CacheProperties(date, convertToPrimary, 'net-worth-by-accounts', ids)
```

Points to note:
- **Which accounts.** The caller decides. The summary API uses active Asset, Default, Loan, Mortgage and Debt accounts. The report chart uses the user's selected accounts. Both drop accounts whose meta `include_net_worth` is `'0'`.
- **Liabilities.** Liabilities are just accounts with (usually) negative balances, so "net worth" = Σ balances. There is no assets/liabilities/equity split.
- **No account-type sign convention.** The sign is whatever the summed legs produce.
- **Time series.** Built by repeated point-in-time calls (weekly in the chart). There are no stored snapshots. A running-balance column on transactions exists (`2024_07_28_145631_add_running_balance.php`: `balance_after`, `balance_dirty`), and the collector selects it, but `accountsBalancesOptimized` uses a straight `SUM`.

---

## 7. Period statistics and caching layer

### 7.1 `period_statistics` table

Created by `2025_09_25_175248_create_period_statistics.php`:

| Column | Purpose |
|---|---|
| `user_group_id` | Tenant. |
| `primary_statable_type/id`, `secondary_…`, `tertiary_…` | Polymorphic subject (only *primary* is used in the code read). Subjects: Account, Budget, Category, Tag. |
| `transaction_currency_id` | Sums are per currency. |
| `start`, `start_tz`, `end`, `end_tz` | Period. |
| `type` | Metric name: `spent`, `earned`, `transferred_in`, `transferred_away`, or a **prefixed** generic such as `all_spent`, `no_category_spent`, `no_tag_transferred`, `no_budget_…`. |
| `count`, `amount` (32,12) | Number of journals and sum. |

`app/Models/PeriodStatistic.php` has three `morphTo` relations. `Account`, `Budget`, `Category` and `Tag` each expose `primaryPeriodStatistics()`.

### 7.2 Writers and readers

`app/Support/Http/Controllers/PeriodOverview.php` is a trait used by the **Account, Budget, Category and Tag "show" pages**, "no category", and the **transaction index**. It produces the left-hand list of periods (for example Nov-2026, Oct-2026, …), each with `spent`, `earned`, `transferred_in/away` (or `transferred`) per currency and `total_transactions`.

- **Read.** It loads existing statistics for the model and range, then filters by period and type (`filterStatistics`, `filterPrefixedStatistics`).
- **Miss.** It collects the journals, groups them by currency and saves rows with `PeriodStatisticRepository::saveStatistic()` or `savePrefixedStatistic()`. An empty result saves a zero row in the primary currency, so the empty result is also cached.

### 7.3 Invalidation

The transaction-group listeners (`ProcessesNewTransactionGroup`, `ProcessesUpdatedTransactionGroup`, `ProcessesDestroyedTransactionGroup`) call `SupportsGroupProcessingTrait::removePeriodStatistics()`. It deletes:
- statistics for affected **Accounts, Budgets, Categories and Tags** whose `[start, end]` contains any affected journal date (`deleteStatisticsForType`);
- prefixed generics `all_*`;
- always `no_budget*`, `no_category*` and `no_tag*` for those dates.

```mermaid
sequenceDiagram
    participant UI as Show page (PeriodOverview)
    participant PS as period_statistics
    participant GC as GroupCollector
    participant EV as TransactionGroup event listener
    UI->>PS: find stats(model, start..end, types)
    alt hit
        PS-->>UI: rows per period/currency/type
    else miss
        UI->>GC: collect journals for period
        GC-->>UI: journals
        UI->>PS: saveStatistic(...) per currency (or zero row)
    end
    Note over EV: on create/update/delete of a transaction group
    EV->>PS: delete rows for affected accounts/budgets/categories/tags overlapping journal dates
    EV->>PS: delete 'all_*', 'no_budget*', 'no_category*', 'no_tag*' overlapping dates
```

**Comparison with `CacheProperties`.** `period_statistics` is a **materialised aggregate** with **targeted invalidation**: deletion by subject and date. `CacheProperties` is a **blob cache** with **global invalidation** through the `lastActivity` key. The trait's own doc comment says "TODO verify this all works as expected", so the feature is recent and still settling.

---

## 8. Export

### 8.1 Channels and format

| Channel | Code | Output |
|---|---|---|
| API | `app/Api/V1/Controllers/Data/Export/ExportController.php`; routes `GET /v1/data/export/{accounts,bills,subscriptions,budgets,categories,piggy-banks,recurring,rules,tags,transactions}` | One CSV per call, `Content-Type: application/octet-stream`, filename `{date}-export-{key}.csv`. The request validates `type: in:csv`, `accounts` (asset accounts), and `start` < `end` (`app/Api/V1/Requests/Data/Export/ExportRequest.php`). |
| Web | `app/Http/Controllers/Export/IndexController.php` | Transactions only, from the first journal (or one year back) to today. `text/x-csv`. |
| CLI | `app/Console/Commands/Export/ExportsData.php` (`firefly-iii:export-data`) | Flags `--export-transactions`, `--export-accounts`, `--export-budgets`, `--export-categories`, `--export-tags`, `--export-recurring`, `--export-rules`, `--export-subscriptions`, `--export-piggies`; plus `--start`, `--end`, `--accounts`, `--export_directory`, `--force`. |

All channels use `app/Support/Export/ExportDataGenerator.php`. It builds CSV with `League\Csv\Writer` and applies the **`EscapeFormula`** formatter on every record (CSV/formula-injection protection). There is no JSON, XLSX, OFX or QIF export.

### 8.2 Fields per entity (headers as coded)

| Export | Columns |
|---|---|
| **transactions** | `user_id, group_id, journal_id, created_at, updated_at, group_title, type, currency_code, amount, foreign_currency_code, foreign_amount, primary_currency_code, pc_amount, pc_foreign_amount, description, date, source_name, source_iban, source_type, destination_name, destination_iban, destination_type, reconciled, category, budget, bill, tags, notes` **+ all `config('firefly.journal_meta_fields')`**: `sepa_cc, sepa_ct_op, sepa_ct_id, sepa_db, sepa_country, sepa_ep, sepa_ci, sepa_batch_id, external_url, interest_date, book_date, process_date, due_date, payment_date, invoice_date, recurrence_id, internal_reference, bunq_payment_id, import_hash, import_hash_v2, external_id, original_source, recurrence_total, recurrence_count, …` |
| **accounts** | `user_id, account_id, created_at, updated_at, type, name, virtual_balance, iban, number, active, currency_code, role, cc_type, cc_payment_date, in_net_worth, interest, interest_period, …` |
| **budgets** | `user_id, budget_id, name, active, order, start_date, end_date, currency_code, amount`. **One row per budget limit**, so the plan is exported but actuals are not. |
| **categories** | `user_id, category_id, created_at, updated_at, name` |
| **tags** | `user_id, tag_id, created_at, updated_at, tag, date, description` (location columns are commented out) |
| **piggy banks** | `user_id, piggy_bank_id, created_at, updated_at, account_name, account_type, name, currency_code, target_amount, current_amount, start_date, target_date, order, active` |
| **bills, recurring, rules** | Separate CSVs (`exportBills`, `exportRecurring`, `exportRules`). |

The transaction export is **one row per journal**, from the collector's source/destination view, with tags merged into one cell (`mergeTags`). It is not one row per posting leg.

---

## 9. Search engine (brief)

`app/Support/Search/OperatorQuerySearch.php` (bound through `app/Providers/SearchServiceProvider.php`):

1. **Parser.** `QueryParser` (also `GdbotsQueryParser`) turns a query string into `Node`s: `FieldNode` (`operator:value`), `StringNode` (free words) and `NodeGroup` (parentheses), with prohibition (`-`).
2. **Operators.** `config/search.php` defines about **235 operators and aliases**. Examples: `description_contains`, `tag_is`, `source_account_is`, `amount_more`, `date_before`, `has_any_budget`, and their negations. Each has `needs_context` and `alias_for` metadata.
3. **Translation.** Each operator becomes a call on the **same `GroupCollector`** used by reports. Free words become `setSearchWords` and `excludeSearchWords`. Tag operators are handled after parsing (`parseTagInstructions`). Results are paginated groups (`getPaginatedGroups`).

The search engine has four consumers: the search page (`SearchController`), the API (`Api/V1/Controllers/Search/TransactionController`), the rule editor (`Rule/CreateController`, `Rule/EditController`) and the **rule engine** (`app/TransactionRules/Engine/SearchRuleEngine.php`). Reports do **not** call the search engine directly. They share its backbone (the collector) and its dimensions (budget, category, tag, account). **(Inference)** This is why rules and reports agree on semantics: an operator such as `has_no_category` selects the same set as the "no category" report bucket.

---

## 10. Lessons for our Finance Module

### 10.1 What Firefly provides vs. what a business module needs

| Statement / capability | Firefly III today | Gap for a business finance module | Recommendation |
|---|---|---|---|
| **Profit & Loss** | "Income vs expenses" by asset-account selection; expense by destination account, budget, category or tag; income by source or category. Cash basis; transfers out of the selection count as expense. | No GL accounts, no revenue/COGS/opex structure, no accruals, prepaid or deferred items, no depreciation; categories are flat and untyped. | Build the P&L from a **chart of accounts with account classes**, and post accruals as journals. Keep dimension slices (cost centre, department, project) as filters on the same query. |
| **Balance sheet** | `NetWorth::byAccounts` = Σ balances of selected asset and liability accounts per currency at a date. | No assets/liabilities/equity sections, no retained earnings, no current/non-current split, no receivables or payables ledgers. | Derive the balance sheet from GL account classes; compute retained earnings from closed P&L periods; add AR/AP sub-ledgers. |
| **Cash-flow statement** | Closest pieces: balance chart (income/expense per period for an account set, internal transfers excluded) and the account-balances block (start/end/difference). | No operating/investing/financing classification; no indirect method. | Tag cash accounts and map counter-accounts to cash-flow categories. The direct method then falls out of the XOR-style query that Firefly already uses. |
| **Trial balance / GL detail** | The Audit report is a per-account running-balance ledger with opening and closing reconciliation. | No trial balance, no period close or lock, no journal numbering, no approval. | Copy the Audit report's "opening + movements = closing" check as an automatic integrity test. Add period locks. |
| **Budget vs actual** | Budget report and API `budget/overview`: budgeted, spent, left, overspent per limit and currency; available-budget and left-to-spend KPIs. | Expense-only; envelope-style; no versions (original, forecast, revised); no variance % by line; no commitments. | Store budget versions; compute variance per GL × dimension × period; include commitments (POs) as a third column. |
| **Dimensional analysis** | Insight API by account, budget, category, tag, bill, including "no-X" buckets; Tag/Category/Budget/Double reports. | No multi-dimension pivot (for example cost centre × project). The tag split counts a multi-tagged amount twice. | Provide a single **pivot endpoint** (group by any two dimensions). Define allocation rules for multi-valued dimensions so totals reconcile. |
| **Multi-currency** | Everything is grouped by currency; optional "convert to primary" using `native_*` / `pc_*` columns and `ExchangeRateConverter` (at "today" in observers, at the period start in the summary). | No functional vs presentation currency, no realised/unrealised FX gain or loss, no rate-date policy. | Store transaction-date rates on each posting; revalue monetary balances at period end; report FX differences explicitly. |
| **Performance / caching** | Blob cache keyed by `lastActivity` (global invalidation); `period_statistics` materialised sums with targeted invalidation by subject and date. | — | Adopt the **`period_statistics` pattern**: per (tenant, subject, period, currency, metric) aggregates, invalidated by posting date and dimensions. Prefer explicit deletion over orphaned cache keys. Avoid the N-queries-per-budget pattern in the insight endpoints. |
| **Export** | CSV only, per entity, formula-escaped, journal-level rows plus all meta fields. | No XLSX or PDF statements, no accountant-ready formats (SAF-T, DATEV, …), no posting-level export. | Offer posting-level CSV/XLSX with GL account, dimensions, currency and rate. Keep the formula escaping. |
| **Report UX** | Shell page + AJAX blocks + Month/Year/Multi-Year variants chosen automatically by date span; custom fiscal year in the report picker. | — | Copy the **block-per-endpoint** design: it allows caching per block, partial loading and reuse of blocks in dashboards. Keep fiscal-year awareness throughout, not only in the picker. |

### 10.2 Design rules to take away

1. **One query primitive.** A single collector or query builder with composable filters (accounts, side, XOR, types, dimensions, date range, currency) keeps reports, insights, exports, search and rules consistent. Firefly's `setXorAccounts` is a good way to define "external flows" for a set of accounts. It is exactly what a cash-flow statement or a consolidated view (eliminating intra-group transfers) needs.
2. **Always group by currency first.** Convert only at the presentation edge, and say which rate date was used.
3. **Always include "unassigned" buckets** (no budget, no category, no tag) so totals reconcile with the ledger.
4. **Name the basis of each figure.** Firefly's "expenses" means different things in the default report (outflows from the selection, including transfers) and in the budget report (withdrawals only). A business module should label each figure (cash vs accrual, gross vs net of transfers) and test that totals tie out between reports.
5. **Materialise aggregates with targeted invalidation.** Do not rely on a global "last activity" cache key. Firefly is moving in this direction with `period_statistics`.
6. **Put reconciliation in the report.** The Audit report's opening balance, running total and closing balance comparison is a cheap, high-value control. Make it an automated check per account per period.
