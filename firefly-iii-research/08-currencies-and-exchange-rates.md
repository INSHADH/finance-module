# Firefly III Research 08: Currencies, Exchange Rates and Multi-Currency Amounts

Source: Firefly III clone at commit `e1a90bf` (Nov 2026). All file paths are relative to the repository root. Everything below was checked against the code. Where the code looks inconsistent, the report says so instead of guessing what was intended.

---

## 1. Executive summary

- **Currencies are a global catalogue; enablement is per group.** `transaction_currencies` is a single system-wide table (code, name, symbol, `decimal_places`, legacy `enabled` flag), seeded with 41 currencies. Each user group ("administration") enables currencies through the pivot `transaction_currency_user_group`. Exactly one of them is the **primary currency** (`group_default = true`). The older `transaction_currency_user` pivot (`user_default`) still exists. Only the site owner may create, edit or delete catalogue currencies.
- **Each transaction leg carries two amounts.** Every leg (`transactions` row) stores `amount` in `transaction_currency_id` and, optionally, `foreign_amount` in `foreign_currency_id`. Both are user-entered values, not computed ones. For cross-currency transfers the two legs are stored "swapped" so that each leg's `amount` is in its own account's currency. As a result, a cross-currency journal does **not** sum to zero per currency, and there is no FX clearing account.
- **Converted amounts are cached at write time.** Since migration `2024_12_19_061003_add_native_amount_column`, nine tables have `native_*` columns (`transactions.native_amount`, `native_foreign_amount`, `accounts.native_virtual_balance`, budgets, bills, piggy banks and others). Observers fill them on save using the rate on the transaction date. They are wiped and recalculated when the primary currency changes, when the user turns conversion on, or when a rate is added, updated or deleted. The API calls these values `pc_*` ("primary currency"); the DB columns keep the older `native_*` name.
- **Rates are dated, directional and scoped per group.** `currency_exchange_rates` stores `(from, to, date, rate decimal(32,12))` per user and user group. Conversion (`app/Support/Http/Api/ExchangeRateConverter.php`) tries these in order: direct rate on or before the date, then the inverse (1/rate), then triangulation via EUR (DB first, then the hard-coded backup rates in `config/cer.php`). **If nothing is found it silently uses a rate of 1.** Rates can be entered by hand or through the API, or downloaded weekly from a Firefly-hosted JSON feed by a cron job (opt-in).
- **Conversion has two switches.** Admin config `enable_exchange_rates` (default from env `ENABLE_EXCHANGE_RATES`, false) and user preference `convert_to_primary` must both be true. Otherwise every figure stays in per-currency buckets and no cross-currency totals are produced.
- **Arithmetic is exact; display is not.** All amounts are `decimal(32,12)`, cast to PHP `string` and processed with **bcmath** at a global `bcscale(12)` (`bootstrap/app.php`). Rounding (`Steam::bcround`) is half-away-from-zero to the currency's `decimal_places`, and only happens at conversion and display. Stored amounts are not rounded. Floats only appear for display formatting and when parsing scientific notation.

**Main lesson for our Finance Module:** keep the decimal-plus-string-plus-bcmath discipline and dated rate tables. Make the following explicit, where Firefly III leaves them implicit: functional/base currency per entity, ISO 4217 minor units, the transaction rate actually used (stored on the line), an FX gain/loss and clearing account so every journal balances in base currency, period-end revaluation, and a hard failure instead of a silent 1:1 rate when no rate exists.

---

## 2. Data model

### 2.1 Tables

| Table / columns | Migration | Notes |
|---|---|---|
| `transaction_currencies` (`id`, timestamps, `deleted_at`, `code`, `name`, `symbol`) | `2016_06_16_000000_create_support_tables.php` | `code` unique. Originally `string(3)`, widened to `string(51)` (with `symbol`) in `2021_05_13_053836_extend_currency_info.php`. API allows code length 3–32. |
| `transaction_currencies.decimal_places` smallint default 2 | `2016_12_28_203205_changes_for_v431.php` | Validated 0–12 in `app/Api/V1/Requests/Models/TransactionCurrency/StoreRequest.php`. |
| `transaction_currencies.enabled` bool default 0 | `2018_11_06_172532_changes_for_v479.php` | **Legacy** global flag (see §3). |
| `transaction_currency_user` (`user_id`, `transaction_currency_id`, `user_default`) unique `(user_id, currency)` | `2023_10_21_113213_add_currency_pivot_tables.php` | Per-user enablement and default. |
| `transaction_currency_user_group` (`user_group_id`, `transaction_currency_id`, `group_default`) unique `(group, currency)` | same | **The authoritative enablement list and primary currency.** |
| `currency_exchange_rates` (`user_id`, `from_currency_id`, `to_currency_id`, `date`, `rate` decimal(32,12), `user_rate` decimal(32,12) nullable, soft deletes) | `2017_04_13_163623_changes_for_v440.php` | `user_group_id` added in `2022_08_21_104626_add_user_groups.php`, `date_tz` in `2024_11_05_062108_add_date_tz_columns.php`. **No unique index** on `(group, from, to, date)`. Uniqueness is handled in code. |
| `transactions.transaction_currency_id` | `2017_04_13_163623_changes_for_v440.php` | Currency of `amount`. |
| `transactions.foreign_amount` decimal(32,12), `foreign_currency_id` | `2017_06_02_105232_changes_for_v450.php` | Optional second currency. |
| `transaction_journals.transaction_currency_id` | `2016_06_16_000002_create_main_tables.php` | Journal-level currency (nullable since v4.8). |
| `native_*` columns, all decimal(32,12) nullable | `2024_12_19_061003_add_native_amount_column.php` | `accounts.native_virtual_balance`, `account_piggy_bank.native_current_amount`, `auto_budgets.native_amount`, `available_budgets.native_amount`, `bills.native_amount_min/max`, `budget_limits.native_amount`, `piggy_bank_events.native_amount`, `piggy_banks.native_target_amount`, `transactions.native_amount` and `native_foreign_amount`. |
| `transactions.balance_before/after` decimal(32,12), `balance_dirty` | `2024_07_28_145631_add_running_balance.php` | Running balance per (account, currency). |
| `account_balances` (`account_id`, `transaction_currency_id`, `date`, `balance`) | `2024_05_12_060551_create_account_balance_table.php` | Present but **unused** (no model). |
| `period_statistics` (`transaction_currency_id`, `amount` decimal(32,12), polymorphic owners, start/end) | `2025_09_25_175248_create_period_statistics.php` | Cached period sums, also kept per currency. |
| Account currency | `account_meta` row `name='currency_id'` | Not a column (see report 02). |

Every monetary column in the schema reviewed (transactions, budgets, bills, piggy banks, rates and the cache tables) is **`decimal(32,12)`**: 20 integer digits and 12 fractional digits.

### 2.2 ER diagram

```mermaid
erDiagram
    TRANSACTION_CURRENCIES ||--o{ TRANSACTION_CURRENCY_USER_GROUP : "enabled in"
    USER_GROUPS ||--o{ TRANSACTION_CURRENCY_USER_GROUP : "enables (one group_default)"
    TRANSACTION_CURRENCIES ||--o{ TRANSACTION_CURRENCY_USER : "enabled for (legacy-ish)"
    USERS ||--o{ TRANSACTION_CURRENCY_USER : ""
    USER_GROUPS ||--o{ CURRENCY_EXCHANGE_RATES : scopes
    USERS ||--o{ CURRENCY_EXCHANGE_RATES : "created by"
    TRANSACTION_CURRENCIES ||--o{ CURRENCY_EXCHANGE_RATES : "from"
    TRANSACTION_CURRENCIES ||--o{ CURRENCY_EXCHANGE_RATES : "to"
    TRANSACTION_CURRENCIES ||--o{ TRANSACTIONS : "amount currency"
    TRANSACTION_CURRENCIES ||--o{ TRANSACTIONS : "foreign currency"
    TRANSACTION_CURRENCIES ||--o{ TRANSACTION_JOURNALS : "journal currency"
    ACCOUNTS ||--o{ ACCOUNT_META : "currency_id meta"

    TRANSACTION_CURRENCIES {
        int id PK
        string code "unique, <=51"
        string name
        string symbol
        smallint decimal_places "default 2"
        bool enabled "legacy global flag"
        datetime deleted_at
    }
    TRANSACTION_CURRENCY_USER_GROUP {
        bigint user_group_id FK
        int transaction_currency_id FK
        bool group_default "primary currency"
    }
    CURRENCY_EXCHANGE_RATES {
        int id PK
        int user_id FK
        bigint user_group_id FK
        int from_currency_id FK
        int to_currency_id FK
        date date
        string date_tz
        decimal rate "32,12"
        decimal user_rate "32,12 unused in code reviewed"
    }
    TRANSACTIONS {
        int id PK
        int account_id FK
        decimal amount "32,12 signed"
        int transaction_currency_id FK
        decimal foreign_amount "32,12 nullable"
        int foreign_currency_id FK
        decimal native_amount "pc cache"
        decimal native_foreign_amount "pc cache"
    }
```

### 2.3 Models

- `app/Models/TransactionCurrency.php`: fillable `name, code, symbol, decimal_places, enabled`. Relations `userGroups()` (pivot `group_default`) and `users()` (pivot `user_default`). It has transient properties `userGroupEnabled` and `userGroupNative`, filled by `refreshForUser()` or by the repository, so the API can report "enabled" and "primary" for the caller's group.
- `app/Models/CurrencyExchangeRate.php`: `rate` and `user_rate` cast to string. `date` uses `SeparateTimezoneCaster` together with the `date_tz` column.
- `app/Models/UserGroup.php`: `currencies()` (pivot `group_default`) and `currencyExchangeRates()`.
- `app/Models/Transaction.php`: all amount fields (`amount`, `foreign_amount`, `native_amount`, `native_foreign_amount`, `balance_before/after`) are cast to `string`.

---

## 3. Currency catalogue, enablement and the primary currency

### 3.1 Seed data

`database/seeders/TransactionCurrencySeeder.php` inserts 41 currencies. Only EUR is seeded with `enabled=1`. Decimal places are 2 for all of them except **JPY = 0** and **TWD = 0**. The seed does not follow ISO 4217 minor units for every currency: KRW, ISK and CLP (ISO minor unit 0) are seeded with 2. HRK (replaced by EUR in 2023) is still in the seed.

### 3.2 Enable/disable

`app/Repositories/Currency/CurrencyRepository.php`:

| Operation | Implementation |
|---|---|
| `enable($c)` | `userGroup->currencies()->syncWithoutDetaching([$c->id])`, then sets the **global** `$c->enabled = false` and saves. |
| `disable($c)` | Detaches from the group pivot, sets global `enabled=false`. |
| `get()` | The group's enabled currencies (pivot), with `userGroupNative` from `group_default`. |
| `getAll()` | The whole catalogue, annotated with per-group enabled and primary flags. |
| `makePrimary($c)` | Detach `$c`, set `group_default=false` on all, re-attach `$c` with `group_default=true`. If the primary actually changed, fire `UserGroupChangedPrimaryCurrency`. |
| `currencyInUseAt($c)` | Blocks deletion when the currency is used in journals, is the last currency, is an account's `currency_id` meta, or is used in bills, recurrences, available budgets or budget limits, or is the group's default. |
| `destroy($c)` | Owner role only; `CurrencyDestroyService` soft-deletes. |

The global `enabled` column is effectively retired. `UpgradesCurrencyPreferences` copied it into the pivots, and both `enable()` and `AccountServiceTrait::getCurrency()` now reset it to `false`. Enablement is decided per group through the pivot. `CorrectsCurrencies` ("Enables all currencies in use") re-attaches any currency actually in use.

### 3.3 Primary ("native") currency resolution

`app/Support/Amount.php`:

- `getPrimaryCurrency()`: the authenticated user's group primary, or else `getSystemCurrency()`.
- `getPrimaryCurrencyByUserGroup($g)`: the pivot row with `group_default = true`. If there is none, it falls back to the system currency **and writes it with `sync([$id => ['group_default'=>true]])`**. `sync` detaches every other currency of that group, so this fallback quietly resets the group's enabled list. The result is cached.
- `getSystemCurrency()`: hard-coded `code = 'EUR'` (`config('firefly.default_currency')` is also `'EUR'`).

Terminology: the code moved from "native" to "primary" around v6.3 (transformer comments say "structured for 6.3.0"). API fields use `pc_` / `primary_currency_*`. DB columns and observers still use `native_*`.

### 3.4 Account currency

The account currency is stored as meta `currency_id` and is only valid for the types in `config/firefly.php` → `valid_currency_account_types`: Asset, Loan, Debt, Mortgage, Cash, Initial balance, Liability credit and Reconciliation. Expense and Revenue accounts have **no currency** and collect balances in every currency they receive. `AccountRepository::getAccountCurrency()` returns `null` for them, and callers fall back to the primary currency.

---

## 4. Multi-currency transactions: `amount` vs `foreign_amount`

### 4.1 Which currency is "the" currency of a journal

`app/Factory/TransactionJournalFactory.php`:

- `getCurrencyByAccount()` uses the **source** account's currency for Withdrawals and Transfers and the **destination** account's currency for Deposits. Deposits from a liability into an asset are a special case: they use the source (liability) currency (fix #10265). Account currency overrides the requested `currency_id` (`getCurrency()`: `$preference ?? $currency`).
- `compareCurrencies()` drops the foreign currency if it equals the main one.
- `getForeignByAccount()`: for Transfers the foreign currency is forced to the **destination** account's currency.
- `JournalServiceTrait::getAmount()` rejects empty or zero amounts. `getForeignAmount()` turns empty or zero into `null`.

### 4.2 How the two legs are written

```mermaid
flowchart TB
  subgraph W["Withdrawal: EUR asset pays 10 USD to shop"]
    W1["source leg (asset): amount -9.20 EUR, foreign -10.00 USD"]
    W2["dest leg (expense): amount +9.20 EUR, foreign +10.00 USD"]
  end
  subgraph T["Transfer: EUR asset to USD asset"]
    T1["source leg (EUR acct): amount -100.00 EUR, foreign -108.50 USD"]
    T2["dest leg (USD acct): amount +108.50 USD, foreign +100.00 EUR  (swapped)"]
  end
```

- For non-transfers both legs carry the same pair (account currency plus foreign). The effective rate is implicit (`foreign_amount / amount`) and is **not stored as a rate**.
- For **transfers**, and for movements between an asset and a liability, when currencies differ, the destination leg is written with currency and amount swapped. The code comment says this is so "both asset accounts can look at the `amount` and `transaction_currency_id` column and see the currency they expect to see".
- Consequence: `SUM(amount)` per journal is non-zero for cross-currency transfers. `app/Console/Commands/Correction/CorrectsUnevenAmount.php` repairs uneven journals but explicitly exempts these (`isForeignCurrencyTransfer`, `isBetweenAssetAndLiability`). There is no FX clearing or gain/loss leg.

### 4.3 Validation

- `app/Validation/CurrencyValidation.php::validateForeignCurrencyInformation`: a positive `foreign_amount` needs a foreign currency, and a foreign currency needs a non-zero foreign amount.
- `app/Validation/TransactionValidation.php::sanityCheckForeignCurrency`: when both accounts are asset or liability accounts and their currencies differ, a foreign amount is **required**. For Withdrawals and Transfers its currency must equal the destination account's currency; for Deposits from a liability it must equal the destination's currency. Error messages: `require_foreign_currency`, `require_foreign_dest`, `require_foreign_src` (`resources/lang/en_US/validation.php`).
- Amount magnitude and format: `app/Rules/IsValidAmount.php` with `app/Support/Validation/ValidatesAmountsTrait.php`. The value must be numeric, must not use scientific notation, and its absolute value must be below `10019092020`.

So for transfers between accounts in different currencies the user must enter **both** sides. Firefly never derives the second amount from a rate.

---

## 5. Exchange rates

### 5.1 Storage and entry points

| Entry point | File | Behaviour |
|---|---|---|
| API store | `app/Api/V1/Controllers/Models/CurrencyExchangeRate/StoreController.php` | Upsert: if a rate for (from, to, date) exists it is updated, otherwise created. Fires `Created/UpdatedCurrencyExchangeRate`. Rules: `date` between 1970-01-02 and 2038-01-17, `rate > 0`, currency codes must exist. |
| API bulk by currencies/date | `StoreByCurrenciesRequest`, `StoreByDateRequest` | Each rate must be ≥ 0.0000000001. |
| Repository | `app/Repositories/ExchangeRate/ExchangeRateRepository.php` | Get, store, update and delete, scoped to `userGroup->currencyExchangeRates()`. `getRates(from,to)` returns both directions. |
| Download job | `app/Jobs/DownloadExchangeRates.php` via `app/Support/Cronjobs/ExchangeRatesCronjob.php` | For each **enabled** currency, GETs `{cer.url}/{year}/{isoWeek}/{CODE}.json` (`config/cer.php` → `https://ff3exchangerates.z6.web.core.windows.net`). Stores rates for pairs where both currencies are enabled and no rate exists yet for that date. Runs at most once every 12 h per user, unless forced by the owner. Only runs when `enable_external_rates` (env `ENABLE_EXTERNAL_RATES`, default false) is on (`app/Console/Commands/Tools/Cron.php`). |
| Seeder | `database/seeders/ExchangeRateSeeder.php` | For each existing user, seeds EUR→X rates dated `2025-04-15` from `config/cer.php`. |
| Legacy setter | `CurrencyRepository::setExchangeRate()` | Insert. On an integrity violation, returns the existing row. Takes the rate as a PHP `float`. The download job also passes the JSON rate as `float`. |

Granularity is **one rate per pair per date**. There is no time of day, and the rate type (spot/average/closing), source and provider are not recorded. The `user_rate` column exists but no code reviewed reads it.

### 5.2 Rate lookup algorithm (`ExchangeRateConverter::getRate`)

```mermaid
flowchart TD
  A["convert(from, to, date, amount)"] --> B{"enable_exchange_rates or ignoreSettings?"}
  B -- no --> Z1["return amount unchanged"]
  B -- yes --> C{"from == to?"}
  C -- yes --> R1["rate = 1"]
  C -- no --> D["Cache key cer-from-to-date"]
  D -- hit --> R2[cached rate]
  D -- miss --> E["DB: group rate from-to with date <= D, latest first"]
  E -- found, non-zero --> R3[rate]
  E -- none --> F["DB: inverse to-from, rate = 1 / r"]
  F -- found --> R4[1/r]
  F -- none --> G["Triangulate via EUR: rate(from->EUR) * 1/rate(to->EUR)<br/>each leg: DB direct, DB inverse, then config/cer.php backup"]
  G -- both legs known --> R5[cross rate]
  G -- missing --> R6["log warning, return 1"]
  R1 & R2 & R3 & R4 & R5 & R6 --> H["result = bcround(amount * rate, to.decimal_places)"]
```

Key properties:

- **Look-back without a limit.** The rate used is the most recent one *on or before* the date, however old it is.
- **Inverse and cross rates are computed** at `bcscale(12)` (`bcdiv('1', $rate)`), so they are truncated at 12 decimals.
- **The fallback is 1:1.** If no direct, inverse or EUR-triangulated rate exists (including the static backup table), `getRate` logs a warning and returns `'1'`. `getCurrencyRate` also maps a `'0'` rate to `'1'`. Missing data therefore produces wrong but plausible numbers instead of an error.
- **Caching.** The outer cache uses `Cache::forever('cer-{from}-{to}-{Y-m-d}')`. That key does **not** include the user group, while the DB query is group-scoped. Within a request there is a `prepared` array, and per-user `CacheProperties` caching is used in `getFromDB`. `app/Listeners/Model/CurrencyExchangeRate/ProcessesExchangeRates.php` calls `Cache::clear()` on every rate create, update or delete.
- **Rounding.** The result is rounded to the *target* currency's `decimal_places`.

---

## 6. Primary-currency ("native") amounts

### 6.1 When they are written

| Trigger | Code | Effect |
|---|---|---|
| Transaction created or updated | `app/Handlers/Observer/TransactionObserver.php` | `amount` → `native_amount` (from the leg currency); `foreign_amount` → `native_foreign_amount` (from the foreign currency). Date = journal date. |
| Budget limit, available budget, bill, auto budget, piggy bank event saved | `app/Handlers/Observer/*Observer.php` | Same pattern for their `native_*` columns. |
| Primary currency changed (`makePrimary`) or user turns on `convert_to_primary` (`app/Http/Controllers/PreferencesController.php`) | Event `UserGroupChangedPrimaryCurrency` → `app/Listeners/System/RecalculatesPrimaryCurrencyAmounts.php` | `PrimaryAmountRecalculationService::recalculate()` sets all `native_*` to NULL for **all** user groups, then re-touches every affected object so the observers recompute. |
| Rate created, updated or deleted | `ProcessesExchangeRates` | `recalculateForGroupAndCurrency()` re-touches objects in that currency dated on or after the rate date. |
| Upgrade / correction | `app/Console/Commands/Upgrade/UpgradesPrimaryCurrencyAmounts.php` → `correction:recalculate-pc-amounts` (`CorrectsPrimaryCurrencyAmounts.php`) | Full recalculation. |

The conversion itself is `app/Handlers/ExchangeRate/ConvertsAmountToPrimaryAmount.php::convert()`:

1. If `Amount::convertToPrimary($user)` is false, set the primary field to NULL and stop. Conversion requires both the user preference `convert_to_primary` and admin config `enable_exchange_rates`.
2. If the source currency is NULL or equals the primary currency, stop and leave the field untouched. So `native_amount` is **NULL for legs already in the primary currency**, and readers fall back to `amount`.
3. If the amount is empty or zero, set both the amount field and the primary field to NULL.
4. Otherwise `ExchangeRateConverter` (with `ignoreSettings=true`) converts at the journal date, and the result is saved with `saveQuietly()`.

### 6.2 How readers pick an amount

- `app/Helpers/Collector/GroupCollector.php` selects `source.native_amount as pc_amount` and `native_foreign_amount as pc_foreign_amount`.
- `Amount::getAmountFromJournal()` / `getAmountFromJournalObject()`: if converting and the journal currency differs from the primary currency, use `pc_amount` (`native_amount`). **But if the leg's foreign currency *is* the primary currency, use `foreign_amount`.** The real amount paid in the primary currency wins over a rate-converted estimate.
- `app/Support/Http/Api/SummaryBalanceGrouped.php` follows the same rule on the fly: it converts with `ExchangeRateConverter` at the journal date unless `foreign_currency_id` equals the primary currency.

---

## 7. Balances and aggregation across currencies

### 7.1 Account balances (`app/Support/Steam.php`)

`accountsBalancesOptimized($accounts, $date, $primary, $convertToPrimary, $inclusive)`:

1. One SQL query: `SUM(transactions.amount)` grouped by `(account_id, currency code)` for journals up to the date. The sum is done in the DB on `decimal`, and scientific-notation strings are normalised with `floatalize()`.
2. For each account, `balance` = the sum in the **account's currency** (or the primary currency if the account has none) + `virtual_balance`.
3. Each currency's raw sum is also returned under its ISO code (`'EUR' => …, 'USD' => …`).
4. If converting, `pc_balance` = Σ over currencies of `convert(currencySum, primary, $date)` + the converted virtual balance. **All historical flows are translated at the rate on the balance date** (a closing-rate translation), not at their transaction-date rates.

`finalAccountBalanceInRange()` builds a daily series. It converts each day's per-currency delta at **that day's** rate and adds it to `pc_balance`. So the series uses historical rates, while the point-in-time `accountsBalancesOptimized` uses the closing rate. The two methods can disagree for the same date.

The running balance (`app/Support/Models/AccountBalanceCalculator.php`) is kept per **(account, currency)** in `transactions.balance_after` and never converted.

### 7.2 Net worth and summaries

- `app/Helpers/Report/NetWorth.php::byAccounts()` produces one bucket per currency code. With conversion on, accounts not in the primary currency add their `pc_balance` (minus `native_virtual_balance`) to the primary bucket. Without conversion, every currency stays separate. No cross-currency total is ever invented without conversion.
- `SummaryBalanceGrouped` returns `balance-in-pc` (converted) plus `balance-in-{CODE}` for each currency.
- `GroupCollector` sums group totals per currency: `sums[currencyId].amount` and `sums[currencyId].pc_amount`, using `bcadd`.

General pattern: **aggregate per currency first, then optionally add a converted primary-currency total**. This holds across the code reviewed (Steam, NetWorth, SummaryBalanceGrouped, GroupCollector) and is the most reusable design idea here.

---

## 8. Precision, rounding and arithmetic

| Aspect | Implementation | Evidence |
|---|---|---|
| Storage type | `decimal(32,12)` everywhere money is stored | Migrations listed in §2.1 |
| In-memory type | PHP `string`, via model casts and `Attribute` getters | `app/Models/Transaction.php`, `Account.php`, `CurrencyExchangeRate.php` |
| Arithmetic | `bcadd`, `bcsub`, `bcmul`, `bcdiv`, `bccomp` throughout | `app/Support/Steam.php`, `ExchangeRateConverter`, `CreditRecalculateService`, collectors |
| Global scale | `bcscale(12)`, matching the DB scale | `bootstrap/app.php` line 65 |
| Rounding function | `Steam::bcround($n, $p)`: adds or subtracts `0.5 × 10^-p`, then truncates at scale `p`. This is **round half away from zero** (not banker's rounding). Scientific notation is first expanded with `sprintf('%.12f')`, which goes through a float. | `app/Support/Steam.php` |
| When rounding happens | (a) after each currency conversion, to the target currency's `decimal_places`; (b) on display and reconciliation balances. **Stored transaction amounts are not rounded** to `decimal_places`: the factory stores whatever string was submitted. | `ExchangeRateConverter::convert`, `Amount::formatFlat`, `ReconcileController::reconcile` |
| Sign helpers | `Steam::positive`, `negative`, `opposite` use `bcmul(-1)` | `app/Support/Steam.php` |
| Floats | `Amount::formatFlat` casts the rounded string to `(float)` for `NumberFormatter` ("intentional float"). `Steam::floatalize` uses `number_format((float)…)` with a `TODO careless float could break financial math`. The rate setter and the download job take `float $rate`. | `app/Support/Amount.php`, `Steam.php`, `CurrencyRepository::setExchangeRate`, `DownloadExchangeRates::saveRate` |
| Formatting | ICU `NumberFormatter` with the currency symbol and min/max fraction digits = `decimal_places`. Positive and negative values are coloured. | `Amount::formatFlat` |
| Max magnitude (input) | Absolute value < 10,019,092,020 | `ValidatesAmountsTrait::BIG_AMOUNT` |

---

## 9. End-to-end flow

```mermaid
sequenceDiagram
  participant U as User / API
  participant JF as TransactionJournalFactory
  participant TO as TransactionObserver
  participant CV as ConvertsAmountToPrimaryAmount
  participant XR as ExchangeRateConverter
  participant DB as DB
  U->>JF: withdrawal 10 USD from EUR account (amount 9.20 EUR, foreign 10 USD)
  JF->>DB: insert legs (amount, currency, foreign_amount, foreign_currency)
  DB-->>TO: created/updated events
  TO->>CV: amount -> native_amount (from EUR)
  CV->>CV: primary == EUR? yes -> leave NULL
  TO->>CV: foreign_amount -> native_foreign_amount (from USD)
  CV->>XR: convert(USD, EUR, journal date, 10)
  XR->>DB: rate USD->EUR on/before date (or inverse / via EUR / backup / 1)
  XR-->>CV: bcround(10*rate, 2)
  CV->>DB: saveQuietly native_foreign_amount
  Note over U,DB: Later: new rate stored -> ProcessesExchangeRates -> re-touch affected rows from that date
```

---

## 10. Observations and risks (verified in code)

1. **Silent 1:1 fallback** when no rate can be found (`ExchangeRateConverter::getRate` returns `'1'`). Reports can mix currencies without any warning to the user.
2. **The static backup rates are dated 2025-04-15** (`config/cer.php`) and are used whenever the DB has no rate.
3. **No FX gain/loss accounting.** Cross-currency journals do not balance per currency, and nothing posts realised or unrealised differences.
4. **Balance translation is inconsistent**: closing rate for point-in-time `pc_balance`, daily historical rates for range series, and transaction-date rates for `native_amount`.
5. **Global side effects.** Changing the primary currency in one group triggers `recalculate()` over **all** user groups. `getPrimaryCurrencyByUserGroup` may `sync()` away a group's enabled currencies when no default is set.
6. **The outer rate cache key is not group-scoped**, while rate data is per group (`cer-{from}-{to}-{date}` in `getRate`).
7. **No unique index on rates.** Uniqueness of (group, from, to, date) depends on code paths (API upsert, `getExchangeRate` check before download).
8. **Floats on some paths**: rate inputs typed as `float` in the setter and downloader, scientific-notation handling and display formatting.
9. **Seeded decimal places are not ISO-accurate** for some currencies (e.g. KRW, ISK and CLP are seeded with 2).
10. **The legacy `enabled` column** is still present and is actively reset to `false` by `CurrencyRepository::enable()` and `AccountServiceTrait::getCurrency()`. Anyone reading the raw table will be misled.

---

## 11. Lessons for our Finance Module

### 11.1 Adopt

- **Exact decimals end to end.** Use `NUMERIC/DECIMAL` storage (Firefly uses 32,12) and a decimal type in the application, never float, with explicit rounding at defined points. In our stack that means a decimal library or `NUMERIC` in Postgres with integer minor units. The global-scale idea (`bcscale(12)`) works only if every operation goes through it.
- **A dated, directional rate table scoped to the tenant/entity**, with an upsert API, inverse lookup and optional triangulation through a pivot currency.
- **Per-currency aggregation first**, with an optional converted total, and never summing raw amounts across currencies.
- **Cached base-currency amounts on each line**, recomputed by events when rates or the base currency change. This makes reporting fast.
- **Prefer actual paid amounts over estimates**: when the foreign amount on a line is already in the base currency, use it instead of a rate conversion.
- **Running balance per (account, currency)**, rebuildable from the lines.

### 11.2 Do differently

| Topic | Recommendation |
|---|---|
| Base currency | A **functional currency per legal entity** (mandatory, immutable once posted, or changeable only through a controlled migration), plus optional reporting currencies. Never fall back to a hard-coded EUR. |
| Currency master | Seed from ISO 4217 (alpha code, numeric code, minor units). Keep a system-wide catalogue with per-entity activation, no global `enabled` flag, and use codes as natural keys. |
| Line model | Each journal line stores `amount_txn`, `currency_txn`, `fx_rate` (the rate actually used, with source and date) and `amount_base`. Lines must balance **in base currency**. Store the rate itself instead of leaving it implicit in two amounts. |
| Cross-currency transfers | Post through an **FX clearing account** and book differences to **realised FX gain/loss** automatically. Never write "swapped" legs. |
| Missing rates | **Fail loudly.** Block posting, or flag the report as incomplete. Configure a maximum rate age (e.g. 7 days). No silent 1:1 and no stale static backups. |
| Rate metadata | Add `rate_type` (spot, daily average, month-end closing, budget), `source` (manual, ECB, provider), `fetched_at`, and a unique key `(entity, from, to, date, rate_type)`. Store rates with ≥ 10 significant decimals and keep inverses exact. |
| Revaluation | A period-end job revalues open foreign-currency monetary balances (bank, AR, AP) at the closing rate and posts unrealised gain/loss (with reversal next period). Firefly has no equivalent. |
| Translation policy | Document and enforce it: P&L at transaction or average rate, balance sheet at closing rate, equity at historical rate. Firefly mixes these depending on the code path. |
| Rounding | Round each stored line to the currency's minor units at posting. Use a configurable rounding mode (half-up or banker's). Post residual differences to a **rounding account** so journals balance exactly. |
| Recalculation scope | Recompute cached base amounts only for the affected entity, currency and date range, in background jobs, never across all tenants. |
| Caching | Include tenant/entity in every cache key and invalidate narrowly, not with a global `Cache::clear()`. |
| Rate input | Accept rates as decimal strings, never floats. Validate `rate > 0` and sensible bounds. |
| Audit | Keep rate change history (who, when, old and new value) and link each posted line to the rate record it used, so that a later rate edit does not silently change historical base amounts unless the user explicitly revalues. |
