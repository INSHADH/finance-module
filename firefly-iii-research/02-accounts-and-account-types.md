# Firefly III Research 02: Financial Accounts and Account Types

Source: Firefly III clone at commit `e1a90bf` (Nov 2026). All file paths are relative to the repository root. Everything below was checked against the code. Where the code looks inconsistent, the report says so instead of guessing what was intended.

---

## 1. Executive summary

- **One table holds every kind of account.** Firefly III keeps bank accounts, payees, income sources, loans and internal balancing accounts in a single `accounts` table. A row in the `account_types` lookup table sets each account's kind. There are 14 types in `app/Enums/AccountTypeEnum.php`. Five of them are user-facing (Asset, Expense, Revenue, and the liabilities Loan/Debt/Mortgage). The rest are system or plumbing types: Cash, Initial balance, Reconciliation, Liability credit, plus the legacy types Default, Credit card, Beneficiary and Import.
- **It is double-entry underneath, but not a chart of accounts.** Every journal writes two `transactions` rows, a negative one on the source account and a positive one on the destination. So money always moves between two accounts. However, there is no account hierarchy, no account codes, no equity section and no debit/credit normal-balance concept. Income and expenses are modelled as *counterparty* accounts (one Expense account per shop, one Revenue account per employer). Categories and budgets carry the P&L-style classification.
- **Attributes use an EAV table.** `account_meta` holds key/value rows with JSON-encoded values: currency, role, IBAN-adjacent data, interest, liability direction and credit-card settings. Which keys an account may store depends on its type and role. Three config arrays in `config/firefly.php` control this.
- **Opening balances are real transactions.** Each opening balance is an "Opening balance" journal against a per-account "Initial balance account". Reconciliation differences become "Reconciliation" journals against a per-account, per-currency "Reconciliation account". Equity-like plugs are therefore scattered across many auto-created hidden accounts, not kept in a single Opening Balance Equity account.
- **Liabilities are first-class accounts with a direction.** `liability_direction` is `debit` ("I owe") or `credit` ("I am owed"). `CreditRecalculateService` walks all transactions and stores a derived `current_debt` in meta. Interest rate and period are stored but never applied (no accrual).
- **Expense and Revenue accounts are created on the fly.** When a transaction names a counterparty that does not exist, it is created automatically (`JournalServiceTrait::getAccount`). Only Expense, Revenue, Initial balance, Reconciliation and Liability credit may be auto-created. Asset accounts never are.
- **Validation is driven by matrices.** Large config tables (`source_dests`, `allowed_opposing_types`, `account_to_transaction`, `expected_source_types`) define which account types may meet in which transaction type. The transaction type is effectively *derived* from the source and destination account types.

**Main lesson for our Finance Module:** copy the ideas of a single ledger-account table and system-generated balancing accounts. Replace the counterparty-as-account model with a proper hierarchical chart of accounts that has an account class (Asset/Liability/Equity/Income/Expense) and a normal balance. Keep counterparties (vendors and customers) as a separate entity. Use one equity account per entity for opening balances and one for FX/rounding.

---

## 2. Data model

### 2.1 Tables

| Table | Created in | Purpose |
|---|---|---|
| `account_types` | `database/migrations/2016_06_16_000000_create_support_tables.php` | Lookup: `id`, `type` (string 50, unique). Seeded from the enum. |
| `accounts` | `database/migrations/2016_06_16_000002_create_main_tables.php` | Core account row. |
| `account_meta` | same | EAV attributes: `account_id`, `name`, `data` (text, JSON-encoded). |
| `object_groups` / `object_groupables` | `database/migrations/2020_06_07_063612_changes_for_v530.php` | Generic user-defined grouping (polymorphic pivot). |
| `account_balances` | `database/migrations/2024_05_12_060551_create_account_balance_table.php` | Per account/currency/date balance cache. **Has no model and is unused.** The only reference is a commented-out line in `app/Support/Models/AccountBalanceCalculator.php`. |
| `transactions.balance_before/after/dirty` | `database/migrations/2024_07_28_145631_add_running_balance.php` | Running balance per transaction leg, kept by `AccountBalanceCalculator`. |

`accounts` columns, after all migrations:

| Column | Type | Notes |
|---|---|---|
| `id` | increments | |
| `created_at`, `updated_at`, `deleted_at` | timestamps / soft delete | Model uses `SoftDeletes`. |
| `user_id` | int FK users (cascade) | Owner. |
| `user_group_id` | bigint FK user_groups | Added by `2021_08_28_073733_user_groups.php`. This is the multi-user "administration" scope. |
| `account_type_id` | int FK account_types (cascade) | |
| `name` | string(1024) | Unique per user and type, enforced in code only (see §7). |
| `virtual_balance` | decimal(32,12) nullable | Only allowed for Asset (`config/firefly.php` → `can_have_virtual_amounts`). |
| `native_virtual_balance` | decimal(32,12) nullable | Virtual balance converted to the primary currency (`2024_12_19_061003_add_native_amount_column.php`). |
| `iban` | string(255) nullable | Kept on the row itself, not in meta. Spaces stripped on read (`Account::iban()`). |
| `active` | bool default 1 | |
| `encrypted` | bool | Legacy, hidden. |
| `order` | int default 0 | Added in `2020_07_24_162820_changes_for_v540.php`. Only Asset and liability accounts are ordered. |

Indices on `user_id`, `user_group_id` and `account_type_id` come from `2024_03_03_174645_add_indices.php`. There is **no DB-level unique constraint** on `(user_id, account_type_id, name)` or on IBAN.

### 2.2 ER diagram

```mermaid
erDiagram
    USERS ||--o{ ACCOUNTS : owns
    USER_GROUPS ||--o{ ACCOUNTS : "scopes (administration)"
    ACCOUNT_TYPES ||--o{ ACCOUNTS : classifies
    ACCOUNTS ||--o{ ACCOUNT_META : "EAV attributes"
    ACCOUNTS ||--o{ TRANSACTIONS : "ledger legs"
    TRANSACTION_JOURNALS ||--|{ TRANSACTIONS : "2 legs (src -, dst +)"
    TRANSACTION_TYPES ||--o{ TRANSACTION_JOURNALS : types
    ACCOUNTS }o--o{ OBJECT_GROUPS : "object_groupables (morph)"
    ACCOUNTS ||--o{ NOTES : "morph"
    ACCOUNTS ||--o{ LOCATIONS : "morph"
    ACCOUNTS ||--o{ ATTACHMENTS : "morph"
    ACCOUNTS }o--o{ PIGGY_BANKS : "account_piggy_bank"

    ACCOUNTS {
        int id PK
        int user_id FK
        bigint user_group_id FK
        int account_type_id FK
        string name
        decimal virtual_balance "32,12"
        decimal native_virtual_balance "32,12"
        string iban
        bool active
        int order
        datetime deleted_at
    }
    ACCOUNT_TYPES {
        int id PK
        string type "unique"
    }
    ACCOUNT_META {
        int id PK
        int account_id FK
        string name
        text data "JSON-encoded"
    }
    TRANSACTIONS {
        int id PK
        int account_id FK
        int transaction_journal_id FK
        decimal amount "signed"
        int transaction_currency_id FK
        decimal foreign_amount
        int foreign_currency_id FK
        bool reconciled
        decimal balance_before
        decimal balance_after
    }
```

### 2.3 Models

- `app/Models/Account.php` has relations `accountMeta`, `accountType`, `attachments`, `locations`, `notes`, `objectGroups` (morphToMany), `piggyBanks`, `transactions`, `user`, `userGroup` and `primaryPeriodStatistics`. Helpers:
  - `accountTypeIn()` scope.
  - `editName` returns `''` for the Cash account.
  - `accountNumber` reads meta `account_number`.
  - Amounts are cast to `string`, never float.
  - `#[ObservedBy(DeletedAccountObserver::class)]`.
- `app/Models/AccountType.php` is only a `type` string plus `accounts()`.
- `app/Models/AccountMeta.php`: `data` is JSON-encoded on write and decoded to a string on read. Every meta value is therefore a string at the model boundary. Booleans are stored as `0`/`1` by the factory.
- `database/seeders/AccountTypeSeeder.php` inserts one row per `AccountTypeEnum` case, idempotently.

---

## 3. Account types

### 3.1 Full list and accounting mapping

Values come from `app/Enums/AccountTypeEnum.php`. Visibility and behaviour come from `config/firefly.php` (`accountTypesByIdentifier`, `shortNamesByFullName`, `dynamic_creation_allowed`, `valid_currency_account_types`, `can_have_opening_balance`, `can_have_virtual_amounts`, `source_dests`).

| Enum / DB value | Visible to user? | What it represents | Closest accounting concept | Opening balance? | Own currency? | Auto-created? |
|---|---|---|---|---|---|---|
| `Asset account` | Yes ("asset") | Bank, savings, cash wallet or credit card (via role) | **Asset** (a credit card with the `ccAsset` role is really a liability) | Yes | Yes | No (factory throws: "Cannot create asset account") |
| `Expense account` | Yes ("expense") | A payee, shop or biller that money goes to | **Expense**, but per counterparty, not per expense category | No | No | **Yes**, by name |
| `Revenue account` | Yes ("revenue") | A payer such as an employer that money comes from | **Income**, per counterparty | No | No | **Yes**, by name |
| `Loan` | Yes ("liabilities") | Loan owed or lent | **Liability** (or an asset/receivable if direction = credit) | Yes | Yes | No |
| `Debt` | Yes ("liabilities") | Generic debt | **Liability** / receivable | Yes | Yes | No |
| `Mortgage` | Yes ("liabilities") | Mortgage | **Liability** | Yes | Yes | No |
| `Cash account` | Semi (listed under "cash") | One per user, named "Cash account". Stands for "unknown/cash counterparty" when no name is given | Off-ledger cash counterparty | No | Yes (in list) | Yes (`AccountRepository::getCashAccount()` → `findOrCreate('Cash account', …)`) |
| `Initial balance account` | No (system) | Counter-side of an opening balance. One per real account, named "Initial balance for \"X\"" | **Equity** (opening balance equity) | n/a | Yes | Yes |
| `Reconciliation account` | No (system) | Counter-side of reconciliation adjustments. One per asset account and currency, named ":name reconciliation (:currency)" | Equity / suspense / "reconciliation discrepancies" expense | n/a | Yes | Yes (`AccountRepository::getReconciliation()`) |
| `Liability credit account` | No (system) | Counter-side of a "Liability credit" opening journal, named "Liability credit for \"X\"" | Equity / receivable plug | n/a | Yes | Yes |
| `Credit card` | Legacy | Old liability type | Liability | — | — | No. `app/Console/Commands/Upgrade/UpgradesCreditCardLiabilities.php` converts these to `Debt` |
| `Default account` | Legacy | Pre-v3 asset type | Asset | — | — | No. Only appears next to `ASSET` in filters and lists |
| `Beneficiary account` | Legacy | Old payee type | Expense | — | — | No. Grouped with Expense in `accountTypesByIdentifier` |
| `Import account` | Legacy | Old importer counterparty | Revenue | — | — | No |

The legacy types (Default, Beneficiary, Import, Credit card) do not appear in the `source_dests` matrix. They therefore cannot take part in newly validated transactions; they survive only for reading old data.

### 3.2 How types map to an accounting equation

```mermaid
flowchart LR
  subgraph BalanceSheet["Balance sheet (net worth)"]
    A[Asset account<br/>roles: default/saving/shared/cc/cashWallet]
    L[Loan / Debt / Mortgage<br/>direction debit or credit]
  end
  subgraph PnL["P&L proxies (counterparties)"]
    E[Expense account<br/>one per payee]
    R[Revenue account<br/>one per payer]
  end
  subgraph Plugs["System plugs (equity-like)"]
    IB[Initial balance account<br/>one per account]
    RC[Reconciliation account<br/>one per asset+currency]
    LC[Liability credit account]
    C[Cash account]
  end
  R -- Deposit --> A
  A -- Withdrawal --> E
  A -- Transfer --> A
  IB -- Opening balance --> A
  RC <-- Reconciliation --> A
  LC -- Liability credit --> L
  A -- Withdrawal (pay off) --> L
  L -- Deposit (borrow) --> A
```

Net worth (`app/Helpers/Report/NetWorth.php`, called from `app/Http/Controllers/Json/BoxController.php` and `app/Api/V1/Controllers/Summary/BasicController.php`) sums the active accounts of type Default, Asset, Loan, Debt and Mortgage whose `include_net_worth` meta is null or `'1'`. It subtracts `virtual_balance` again so that only real balances count. Expense and Revenue accounts are never part of net worth. So Firefly's "balance sheet" is simply Asset + Liability accounts. There is no separate equity reporting.

### 3.3 Transaction-type matrix

The transaction type follows from the (source type, destination type) pair, as defined in `config/firefly.php` → `account_to_transaction` and validated by `source_dests`:

| Source ↓ / Destination → | Asset | Expense | Loan/Debt/Mortgage | Cash | Initial bal. | Reconciliation | Liability credit |
|---|---|---|---|---|---|---|---|
| **Asset** | Transfer | Withdrawal | Withdrawal | Withdrawal | Opening balance | Reconciliation | — |
| **Revenue** | Deposit | — | Deposit | — | — | — | — |
| **Loan/Debt/Mortgage** | Deposit | Withdrawal | Transfer | Withdrawal (via `source_dests`) | Opening balance | — | — |
| **Cash** | Deposit | — | Deposit | — | — | — | — |
| **Initial balance** | Opening balance | — | Opening balance | — | — | — | — |
| **Reconciliation** | Reconciliation | — | — | — | — | — | — |
| **Liability credit** | — | — | Liability credit | — | — | — | — |

The Expense type is never allowed as a source, and Revenue and Liability credit are never allowed as destinations (`allowed_opposing_types`, `allowed_transaction_types`).

---

## 4. Account roles, meta fields and groups

### 4.1 Roles (Asset accounts only)

`config/firefly.php` → `accountRoles = ['defaultAsset','sharedAsset','savingAsset','ccAsset','cashWalletAsset']`.

| Role | Label (`resources/lang/en_US/firefly.php`) | Behavioural effect found in code |
|---|---|---|
| `defaultAsset` | Default asset account | Created for the user's bank during onboarding (`app/Support/Http/Controllers/CreateStuff.php`). Otherwise only used for grouping. |
| `savingAsset` | Savings account | Created during onboarding. Used for grouping and piggy-bank context. |
| `sharedAsset` | Shared asset account | Grouping in selectors (`opt_group_sharedAsset`). |
| `ccAsset` | Credit card | Changes the allowed meta set to `valid_cc_fields` (adds `cc_type`, `cc_monthly_payment_date`). The API requires `credit_card_type` and `monthly_payment_date` (`app/Api/V1/Requests/Models/Account/StoreRequest.php`). |
| `cashWalletAsset` | Cash wallet | Created during onboarding with no opening balance. |

The factory and update service wipe the role (set it to `''`) for any non-Asset type (`AccountFactory::cleanMetaDataArray`, `AccountServiceTrait::updateMetaData`). Roles are mostly a presentation and grouping concern. The only role with logic attached is `ccAsset`, and that logic is just extra metadata.

### 4.2 Meta keys

Which keys may be written depends on the type (`config/firefly.php`):

- `valid_asset_fields`: `account_role`, `account_number`, `currency_id`, `BIC`, `include_net_worth`
- `valid_cc_fields`: the asset fields plus `cc_monthly_payment_date`, `cc_type` (`ccTypes` only allows `monthlyFull`)
- `valid_account_fields` (everything else, including liabilities): `account_number`, `currency_id`, `BIC`, `interest`, `interest_period`, `include_net_worth`, `liability_direction`

`currency_id` is removed from the list when the type is not in `valid_currency_account_types`. That list is Asset, Loan, Debt, Mortgage, Cash, Initial balance, Liability credit and Reconciliation. **Expense and Revenue accounts therefore have no currency.** They can receive transactions in any currency.

Keys written by the system rather than the user:

| Key | Written by | Meaning |
|---|---|---|
| `start_of_debt` | `CreditRecalculateService::processWorkAccount` | Opening amount of the liability |
| `current_debt` | same | Derived outstanding amount, shown as `debt_amount` in the API |
| `is_multi_currency` | (read only) | Read in piggy-bank validation and `UpgradesVariousCurrencyInformation`. No write path found in the factory or update services, and it is compared inconsistently (`'true'` vs `'1'`). |

`AccountMetaFactory::crud()` (`app/Factory/AccountMetaFactory.php`) is the single writer. A non-empty value creates or updates the row, an empty string deletes it, and `account_number` has whitespace stripped.

Field notes:

- **IBAN** lives on `accounts.iban`, not in meta. `AccountServiceTrait::filterIban()` validates it with the `iban` rule and silently drops invalid values to `null` on create.
- **BIC** and **account_number** are stored in meta.
- **Interest** (0–100) and **interest_period** (`daily, weekly, monthly, quarterly, half-year, yearly`) are informational only. Apart from requests, transformer, enrichment and export, no code reads them: no accrual and no amortisation.
- **Opening balance** is not a column. It is derived from the Opening balance journal (`AccountRepository::getOpeningBalanceAmount/Date`).
- **Virtual balance** is a per-account offset (e.g. an overdraft or credit limit) added to displayed balances (`Steam::accountsBalancesOptimized`) and subtracted again for net worth. Only Asset accounts may have one.

### 4.3 Object groups

`object_groups` (`title`, `order`, `user_id`, `user_group_id`) and the polymorphic `object_groupables` pivot provide free-form grouping. `Account::objectGroups()` exists, and `app/Support/JsonApi/Enrichments/AccountEnrichment.php` exposes `object_group_id/title/order` in the API. However, **no write path for accounts was found**: neither `AccountFactory`, `AccountUpdateService` nor the account requests set object groups. Only bills and piggy banks are assigned groups (`app/Factory/BillFactory.php`, `app/Factory/PiggyBankFactory.php`). For accounts, grouping is read-only in practice.

---

## 5. Lifecycle

### 5.1 Components

| Layer | File | Responsibility |
|---|---|---|
| Requests | `app/Api/V1/Requests/Models/Account/StoreRequest.php`, `app/Http/Requests/AccountFormRequest.php` | Validation and normalisation. `type=liabilities` plus `liability_type` gets resolved to Loan/Debt/Mortgage. |
| Repository | `app/Repositories/Account/AccountRepository.php` | Queries, `store()` → factory, `update()` → update service, `destroy()` → destroy service, `getCashAccount()`, `getReconciliation()`, opening-balance getters |
| Factory | `app/Factory/AccountFactory.php` | Create (or return an existing account with the same name and type) |
| Shared logic | `app/Services/Internal/Support/AccountServiceTrait.php` | Meta, notes, IBAN filtering, opening-balance and liability-credit journals |
| Update | `app/Services/Internal/Update/AccountUpdateService.php` | Update, reorder, liability type change, OB update |
| Destroy | `app/Services/Internal/Destroy/AccountDestroyService.php` + `app/Handlers/Observer/DeletedAccountObserver.php` | Delete, or move transactions to another account and then delete |
| Debt calc | `app/Services/Internal/Support/CreditRecalculateService.php` | Derives `current_debt` for liabilities |

### 5.2 Create flow

```mermaid
sequenceDiagram
  participant Req as StoreRequest / AccountFormRequest
  participant Repo as AccountRepository::store
  participant F as AccountFactory::create
  participant Meta as AccountMetaFactory
  participant TG as TransactionGroupFactory
  Req->>Repo: data (name, type, currency, OB, role, ...)
  Repo->>F: create(data)
  F->>F: getAccountType(); filterIban()
  F->>F: find(name, type) -- if exists, RETURN it (idempotent)
  F->>F: createAccount(): Account::create (order=25000, virtual only for Asset)
  F->>Meta: storeMetaData() (type/role-specific whitelist)
  F->>TG: storeOpeningBalance() -> "Opening balance" journal (Asset/Loan/Debt/Mortgage)
  F->>TG: storeCreditLiability() -> "Liability credit" journal (Loan/Debt/Mortgage)
  F->>F: updateNote, storeNewLocation, storeOrder (via AccountUpdateService)
  F-->>Repo: Account  (event CreatedNewAccount)
```

Notable behaviours:

1. **Silent idempotency.** `AccountFactory::create()` returns the existing account when one with the same name and type already exists for the user, without updating it. The request layer prevents this for user-created accounts (`uniqueAccountForUser`). For auto-created counterparties it acts as get-or-create.
2. **Currency fallback.** `cleanMetaDataArray()` resolves `currency_id`/`currency_code` and falls back to the user group's primary currency, so every currency-capable account ends up with a `currency_id` meta row. (Side effect: `AccountServiceTrait::getCurrency()` sets the *global* `transaction_currencies.enabled` flag to `false` and saves it. Per-group enablement now lives in a pivot; see report 08.)
3. **Ordering.** `resetAccountOrder()` then `storeOrder()` gives the new account `maxOrder+1` within its group (Asset vs liabilities).

### 5.3 Opening balances

`AccountServiceTrait::createOBGroupV2()` / `updateOBGroupV2()`:

- Only for types in `can_have_opening_balance` (Asset, Loan, Debt, Mortgage), and only when `validOBData()` holds: amount non-empty and non-zero, and the date is a `Carbon`.
- **Positive amount:** source = new Initial balance account named `Initial balance for "X"`, destination = the account.
- **Negative amount:** source = the account, destination = an Initial balance account named `Initial balance account of X`. (The positive and negative paths use two different translation strings, so the counter-account name depends on the sign.)
- The amount is stored as positive, and the legs are signed by `TransactionFactory`. The currency is the account's currency, or the primary currency as fallback. The journal is created through the normal `TransactionGroupFactory` with rules and webhooks turned off.
- The Initial balance account is created dynamically because `INITIAL_BALANCE` is in `dynamic_creation_allowed` and is the preferred source/destination type for `Opening balance` in `expected_source_types`.
- **Update:** the same journal is edited in place (date, currency, both legs' amounts). An explicitly empty OB in the request deletes the OB group. Changing to a type that cannot have an OB also deletes it.
- **Delete account:** `AccountDestroyService::destroyOpeningBalance()` deletes the OB journal **and** the Initial balance account behind it.
- `app/Console/Commands/Correction/CorrectsOpeningBalanceCurrencies.php` and `UpgradesAccountCurrencies.php` repair OB journals whose currency does not match the account's currency.

Accounting reading: each Initial balance account is an equity sub-account per real account. A reporting layer would need to sum all of them to get "Opening Balance Equity".

### 5.4 Liabilities and direction

- The types are Loan, Debt and Mortgage (`valid_liabilities`). The API requires `liability_type ∈ {loan,debt,mortgage}` and `liability_direction ∈ {credit,debit}` when `type=liabilities`. The update service lets a liability switch between liability types but never become a non-liability (`AccountUpdateService::updateAccount`).
- **Direction semantics** (comments in `CreditRecalculateService`): `debit` = "I owe this amount"; `credit` = "I am owed this amount" (money lent out, which is effectively a receivable).
- **Opening balance for liabilities.** The web form forces a positive OB for liabilities (`AccountFormRequest::getAccountData`). On update, `AccountUpdateService::updateOpeningBalance` makes it positive for `credit` and negative for `debit`. For a `debit` liability, `CreditRecalculateService::validateOpeningBalance` also reverses the OB legs if money flows *into* the liability.
- **Liability credit journal.** `AccountServiceTrait::updateCreditTransaction/createCreditTransaction` creates a `Liability credit` journal between the liability and an auto-created Liability credit account. **Inconsistency to note:** `AccountFactory::createAccount()` calls both `storeOpeningBalance()` and `storeCreditLiability()` for liabilities with OB data. Meanwhile `AccountUpdateService::update()` always calls `deleteCreditTransaction()` with the comment "Since 5.8.0, delete liability credit transactions". The 6.0 upgrade command `UpgradesLiabilitiesEight` also deletes credit transactions that duplicate an OB on the same day. The intended model has clearly changed over time. Anyone reproducing this should not copy it without runtime testing.
- **Debt tracking.** `CreditRecalculateService` (gated by `feature_flags.handle_debts = true`) loops over all of a liability's transactions in date order. Starting from `|opening balance|`, it adds or subtracts according to 10 documented cases: withdrawal in/out, deposit in/out and transfer in/out, each for credit vs debit. It skips OB and Liability credit journals, and when the foreign currency equals the liability's currency it uses `foreign_amount`. The result is written to meta `current_debt`. This is a derived, denormalised number that is recalculated on demand, not a ledger balance.

### 5.5 Auto-creation of Expense and Revenue accounts

`app/Services/Internal/Support/JournalServiceTrait.php::getAccount()` runs for each side of every stored transaction:

1. Find by ID (must be of an expected type for this transaction type and direction, from `expected_source_types`).
2. Otherwise find by IBAN (preferred type first, then any expected type).
3. Otherwise find by account number (meta).
4. Otherwise find by name. If found by name but the IBANs differ, retry with the name `"Name (IBAN)"`.
5. If still not found, take the first expected type that appears in `dynamic_creation_allowed` and create it with `createAccount()`. Asset accounts are never created ("Cannot create asset account"). Name falls back to IBAN, then to account number. An IBAN already in use is dropped quietly. BIC and number are stored as meta.
6. If nothing can be created and the name is empty, use the user's single Cash account.

For a Withdrawal the expected destinations are `[Loan, Debt, Mortgage, Expense, Cash]`, so a new name becomes an **Expense** account. For a Deposit the expected sources are `[Loan, Debt, Mortgage, Revenue, Cash]`, so a new name becomes a **Revenue** account. This is why Firefly III ends up with hundreds of payee "accounts".

### 5.6 Update and delete

- **Update** (`AccountUpdateService::update`): name, active, IBAN (spaces stripped), liability type, virtual balance, order (shifts siblings up or down within Asset or within liabilities), meta, location, OB, notes. Deactivating an account removes it from the `frontpageAccounts` preference. Fires `UpdatedExistingAccount`.
- **Delete** (`AccountDestroyService::destroy`):
  - Removes the OB journal and its Initial balance account.
  - If `moveTo` is given, re-points all `transactions.account_id` rows and recurrences. Any journal that ends up with the same account on both sides is destroyed.
  - Otherwise destroys the recurrences that use the account.
  - Deletes piggy banks and meta, then soft-deletes the account.
  - `DeletedAccountObserver::deleting` soft-deletes **every journal and group that touched the account**, which removes the counter-legs on other accounts too. It also deletes the pivot rows, attachments, notes and locations.
  - Accounting impact: deleting an account rewrites history on every other account it traded with. No "close/archive with balance" concept exists beyond `active=false`.

---

## 6. Reconciliation

Code: `app/Http/Controllers/Account/ReconcileController.php`, `app/Http/Controllers/Json/ReconcileController.php`, `app/Repositories/Journal/JournalRepository.php::reconcileById`, and `app/Validation/Account/ReconciliationValidation.php`.

1. **Asset accounts only.** Any other type is redirected with `must_be_asset_account`.
2. **Show the period.** The start balance is the balance just before `start` (`accountsBalancesOptimized(..., inclusive:false)`) and the end balance is at `end`. Both are rounded to the currency's `decimal_places` with `Steam::bcround`. The JSON endpoints list transactions in the period and compute the difference against the statement balance the user enters.
3. **Submit.**
   - Every ticked journal gets `transactions.reconciled = true` on all its legs. The column was added in `2017_11_04_170844_changes_for_v470a.php`.
   - If the user chose "create" and there is a difference, a `Reconciliation` journal for that difference is created on the period's end date, with `reconciled=true`.
   - Its counter-account is `AccountRepository::getReconciliation()`: an account of type `Reconciliation account` named `":name reconciliation (:currency)"`, created on demand with the account's currency.
   - A positive difference flows asset → reconciliation, a negative one flows reconciliation → asset.
4. **Validation.** `source_dests` only allows Reconciliation ↔ Asset.

What it is *not*: there is no reconciliation record (statement date, statement balance, who reconciled, lock). The only persisted outputs are the `reconciled` boolean per leg and the adjustment journal. Nothing in the reviewed code prevents editing a reconciled transaction later.

---

## 7. Validation rules about accounts

| Rule | Where | What it enforces |
|---|---|---|
| `uniqueAccountForUser` | `app/Validation/FireflyValidator.php::validateUniqueAccountForUser` and `validateByAccountTypeString` | Name unique per user **within the type group** (for example, an Expense and a Revenue account can share a name). Only checked at application level. |
| `UniqueIban` | `app/Rules/UniqueIban.php` | IBAN unique per user within Asset, Expense, Revenue and liabilities. It may appear **once** in Revenue when the target is Expense, and once in Expense when the target is Revenue, so the same counterparty can be both payee and payer. |
| `UniqueAccountNumber` / `uniqueAccountNumberForUser` | `app/Rules/UniqueAccountNumber.php`, `FireflyValidator` | Account number uniqueness. |
| `iban`, `bic` | Request rules | Format validation. Invalid IBANs from auto-creation are dropped to null. |
| `type` ∈ asset, expense, revenue, cash, liabilities, liability | `StoreRequest` (`array_keys(subTitlesByIdentifier)`) | Users cannot create system types through the API. |
| `account_role` required if type=asset | `StoreRequest` | Role must be in `accountRoles`. |
| `credit_card_type`, `monthly_payment_date` required for `ccAsset` | `StoreRequest` | CC metadata. |
| `liability_type` ∈ loan, debt, mortgage; `liability_direction` ∈ credit, debit | `StoreRequest` | Required when type=liabilities. |
| `interest` 0–100 numeric; `interest_period` in config list | `StoreRequest` | Informational fields. |
| `opening_balance` numeric ⇔ `opening_balance_date` | Both requests (`required_with`) | Pairing. The web form uses `IsValidAmount` (not scientific notation, magnitude below 10,019,092,020 per `app/Support/Validation/ValidatesAmountsTrait.php`). |
| `currency_id` / `currency_code` exists | `StoreRequest` | Currency must exist (not necessarily be enabled). |
| Source/destination type matrix | `app/Validation/AccountValidator.php` + traits in `app/Validation/Account/*` + `config/firefly.php` (`source_dests`, `expected_source_types`) | Which account types may meet in which transaction type. Liability credit sources must be a liability or a (dummy) Liability credit account. |
| Cross-currency asset/liability pairs | `app/Validation/TransactionValidation.php::sanityCheckForeignCurrency` | When source and destination currencies differ, a foreign amount in the destination's currency is required (see report 08). |

---

## 8. Balances (brief, account-centric)

- Balances are **never stored as an authoritative column**. They are summed from `transactions.amount` grouped by account and currency (`app/Support/Steam.php::accountsBalancesOptimized`), plus `virtual_balance`.
- An optional running balance per transaction leg (`balance_before/after`) is maintained by `app/Support/Models/AccountBalanceCalculator.php` per **(account, currency)**, ordered by date, journal order, id, description and amount. It is gated by the `use_running_balance` configuration.
- An account can therefore hold balances in several currencies at once (an Expense account almost always does). The account's `currency_id` only says which bucket is the "main" balance.

---

## 9. Lessons for our Finance Module

### 9.1 What to adopt

1. **A single ledger-account table plus a type lookup.** It keeps the posting engine uniform: every movement is two or more legs on accounts, and the legs must sum to zero per currency. Firefly enforces this after the fact with `app/Console/Commands/Correction/CorrectsUnevenAmount.php`. We should enforce it transactionally.
2. **System-generated counter-accounts for opening balances and reconciliation adjustments.** Making the opening balance a real journal is the correct double-entry approach.
3. **Config-driven matrices of allowed account-type pairs** for user-friendly transaction types (Withdrawal, Deposit, Transfer). These can sit as a UX layer on top of a general journal.
4. **String/decimal amounts end to end** (`decimal(32,12)`, cast to string, bcmath). See report 08.
5. **Per-account currency plus a per-account, per-currency running balance cache**, recomputable from legs.
6. **A "move transactions to another account, then delete" option** as a merge tool. For accounts with history, prefer closing over deleting.

### 9.2 What to change for business accounting

| Gap in Firefly III | Recommendation for our module |
|---|---|
| No chart of accounts: no codes, hierarchy or parent/child | Add `code`, `parent_id`, `level`, `is_postable` (leaf vs header), and seed per-entity CoA templates. |
| No account class or normal balance | Add `class ∈ {asset, liability, equity, income, expense}` and `normal_balance ∈ {debit, credit}`. Derive the statement section from the class, not from ad-hoc type lists. |
| Income/expense modelled as counterparties (one account per payee) | Separate **Counterparty** (vendor/customer, with IBAN, tax ID, terms) from **GL account** (e.g. 6100 Office supplies). A posting line references both. Firefly's categories are effectively our expense/income GL accounts. |
| Equity scattered across per-account Initial balance and Reconciliation accounts | One "Opening Balance Equity" account per entity, one "Reconciliation differences" account, one "FX gain/loss" account and one "Rounding" account, all configurable. |
| Liabilities with direction flag and derived `current_debt` meta | Model receivables (loans given) as **assets** and payables (loans taken) as **liabilities**. Outstanding balance = ledger balance; no separate debt calculator. Add sub-ledgers (AR/AP) for invoices. |
| Interest stored but never accrued | Optional amortisation schedules and accrual journals (interest expense vs principal split). |
| Credit card as an Asset role (`ccAsset`) | Treat a credit card as a liability account (class = liability) with a statement cycle and payment-due metadata. |
| EAV `account_meta` with string-typed JSON values and fragile key lists | Typed columns for core attributes (currency, IBAN, BIC, number, tax code). Keep a JSONB extension column for truly optional extras. |
| Uniqueness only enforced in code; no DB unique indices | DB unique constraints on `(entity_id, code)` and on IBAN per entity where required. |
| Reconciliation = boolean on legs plus an adjustment journal | A `reconciliation` entity (account, statement date, statement balance, cleared lines, status, user, locked) that locks cleared lines against edits. |
| Deleting an account soft-deletes every journal that touched it | Forbid deleting accounts with postings. Use close/deactivate, or a merge operation. Never cascade into other accounts' history. |
| `user_group_id` scope ("administration") | Keep the idea, but call it **legal entity / company** and require it on every row, with entity-level base currency and fiscal calendar. |
| No period locking or audit trail on accounts | Fiscal periods with close/lock, an audit log of account changes, and approval workflows for business use. |
| Legacy types kept in the enum forever | Version the type taxonomy and migrate data instead of carrying dead enum cases. |

### 9.3 Proposed minimal account schema (for discussion)

```mermaid
erDiagram
  ENTITY ||--o{ GL_ACCOUNT : has
  GL_ACCOUNT ||--o{ GL_ACCOUNT : "parent"
  GL_ACCOUNT ||--o{ JOURNAL_LINE : posts
  COUNTERPARTY ||--o{ JOURNAL_LINE : "optional"
  JOURNAL ||--|{ JOURNAL_LINE : "balanced per currency"
  GL_ACCOUNT {
    uuid id
    uuid entity_id
    string code "unique per entity"
    string name
    enum class "asset|liability|equity|income|expense"
    enum normal_balance "debit|credit"
    enum subtype "bank|cash|card|ar|ap|loan|..."
    uuid parent_id
    bool is_postable
    char3 currency "null = multi-currency"
    bool is_system "opening equity, FX, rounding, recon"
    bool active
  }
  COUNTERPARTY {
    uuid id
    string name
    string iban
    string tax_id
    enum role "vendor|customer|both"
  }
```
