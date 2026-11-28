# 03 — Bookkeeping: How Firefly III Implements Double-Entry

> Source studied: Firefly III, shallow clone at commit `e1a90bf` (Nov 2026, `config/firefly.php` reports version `6.7.9`).
> All paths are relative to the repository root. Statements are limited to what was verified by reading the code; where something is inferred, it is labelled as such.

---

## Executive summary

- **Three-level model.** A *transaction group* (`transaction_groups`) holds one or more *journals* (`transaction_journals`). Each journal holds **exactly two legs** (`transactions`). The source leg has a negative `amount` and the destination leg a positive one. A "split transaction" is a group with several journals. It is never one journal with more than two legs. Before v4.7.8 a journal could have more than two legs; `app/Console/Commands/Upgrade/UpgradesToGroups.php` rewrote those journals into groups.
- **Every leg posts to an account, and every counterparty is an account.** Expenses, revenues, cash, opening balances, reconciliation differences and liability credits are all `accounts` rows with a special `account_type`. Shops ("expense accounts") and income sources ("revenue accounts") are created on the fly by name. So every journal really is two-sided, but the "chart of accounts" is flat and has no hierarchy.
- **The type is a label stored on the journal.** It can be derived from the two account types. `config/firefly.php` holds the rule tables: `source_dests` is the allowed matrix, `account_to_transaction` infers the type, `expected_source_types` sets lookup preference, and `allowed_opposing_types` / `allowed_transaction_types` hold pairing rules. These tables are enforced in PHP by `app/Validation/AccountValidator.php` and its traits in `app/Validation/Account/*`.
- **Balance is enforced only in application code.** The factory always writes `-abs(amount)` and `+abs(amount)` (`app/Factory/TransactionFactory.php`). The database has no CHECK constraint and no trigger. There is also no database transaction anywhere in `app/`: no `DB::transaction` or `beginTransaction`. A failed write is cleaned up with compensating *soft* deletes. Cross-currency transfers and asset↔liability transactions deliberately store legs that do **not** sum to zero in `amount`. Each leg is stored in its own account's currency, and the other currency goes in `foreign_amount`.
- **Repair is done by batch jobs, not prevented.** `firefly-iii:correct-database` (`app/Console/Commands/Correction/CorrectsDatabase.php`) runs about 30 correction commands. Among them they fix uneven amounts, delete journals with an odd number of legs or zero amounts, re-type journals whose account pair is wrong, and remove orphans. `firefly-iii:report-integrity` checks that, per user, `SUM(amount)+SUM(foreign_amount) = 0`.
- **Compared with formal accounting,** Firefly is "double-entry for personal finance". Every movement balances between two accounts, but there is no debit/credit vocabulary, no general ledger hierarchy, no trial balance or closing entries, no period lock, and no immutable journal. Edits mutate rows in place. An audit log records some field changes, but it is deleted together with the journal.

---

## 1. Core data model

### 1.1 Entity-relationship overview

```mermaid
erDiagram
    USERS ||--o{ TRANSACTION_GROUPS : owns
    USER_GROUPS ||--o{ TRANSACTION_GROUPS : "administration (user_group_id)"
    TRANSACTION_GROUPS ||--|{ TRANSACTION_JOURNALS : "has 1..n splits"
    TRANSACTION_TYPES ||--o{ TRANSACTION_JOURNALS : "typed as"
    TRANSACTION_CURRENCIES ||--o{ TRANSACTION_JOURNALS : "journal currency"
    TRANSACTION_JOURNALS ||--|{ TRANSACTIONS : "exactly 2 legs"
    ACCOUNTS ||--o{ TRANSACTIONS : "posted to"
    ACCOUNT_TYPES ||--o{ ACCOUNTS : "typed as"
    TRANSACTION_CURRENCIES ||--o{ TRANSACTIONS : "leg currency / foreign currency"
    TRANSACTION_JOURNALS ||--o{ JOURNAL_META : "key/value meta"
    TRANSACTION_JOURNALS ||--o{ JOURNAL_LINKS : "source_id / destination_id"
    LINK_TYPES ||--o{ JOURNAL_LINKS : "typed as"
    TRANSACTION_JOURNALS ||--o{ AUDIT_LOG_ENTRIES : "auditable (morph)"

    TRANSACTION_GROUPS {
        int id PK
        int user_id FK
        bigint user_group_id FK
        string title "nullable, max 1024"
        datetime deleted_at "soft delete"
    }
    TRANSACTION_JOURNALS {
        int id PK
        int user_id FK
        bigint user_group_id FK
        int transaction_group_id FK "nullable"
        int transaction_type_id FK
        int transaction_currency_id FK "nullable"
        int bill_id FK "nullable"
        string description "max 1024"
        datetime date "wall-clock time"
        string date_tz "e.g. Europe/Amsterdam"
        int order "split order, default 0"
        int tag_count
        bool completed
        datetime deleted_at "soft delete"
    }
    TRANSACTIONS {
        int id PK
        int account_id FK
        int transaction_journal_id FK
        int transaction_currency_id FK
        decimal amount "32,12 signed"
        decimal foreign_amount "32,12 nullable"
        int foreign_currency_id FK "nullable"
        decimal native_amount "primary-currency copy"
        decimal native_foreign_amount
        decimal balance_before "running balance"
        decimal balance_after "running balance"
        bool balance_dirty "default true"
        bool reconciled "default false"
        smallint identifier "legacy split pairing"
        datetime deleted_at "soft delete"
    }
    ACCOUNTS {
        int id PK
        int account_type_id FK
        string name
        decimal virtual_balance
        string iban
        datetime deleted_at
    }
```

### 1.2 Table-by-table schema (from migrations)

#### `transaction_groups`
Created in `database/migrations/2019_01_28_193833_changes_for_v4710.php`.

| Column | Type | Notes |
|---|---|---|
| `id` | increments | |
| `created_at/updated_at` | timestamps | |
| `deleted_at` | softDeletes | |
| `user_id` | int, FK→users (cascade) | |
| `title` | string(1024), nullable | Required by validation when there is more than one split (`validateGroupDescription` in `app/Validation/GroupValidation.php`) |
| `user_group_id` | bigint | Added by `2021_08_28_073733_user_groups.php` (multi-user "administrations") |

The same migration also created a pivot table `group_journals` with a unique pair `(transaction_group_id, transaction_journal_id)`. It was superseded by a direct FK, `transaction_journals.transaction_group_id`, added in `2019_03_22_183214_changes_for_v480.php` with `onDelete('cascade')`. Today `group_journals` appears in `app/` only in the Postgres sequence-repair list (`app/Console/Commands/Upgrade/RepairsPostgresSequences.php`). No domain code uses it.

#### `transaction_journals`
Created in `database/migrations/2016_06_16_000002_create_main_tables.php` and changed later.

| Column | Type | Notes |
|---|---|---|
| `id`, timestamps, `deleted_at` | | soft deletes |
| `user_id` | FK→users cascade | |
| `user_group_id` | bigint | 2021 migration |
| `transaction_type_id` | FK→transaction_types cascade | Withdrawal/Deposit/… |
| `transaction_group_id` | int nullable, FK→transaction_groups **cascade** | 2019_03_22 |
| `bill_id` | nullable FK→bills set null | Only set for withdrawals (`TransactionJournalFactory::createJournal`) |
| `transaction_currency_id` | FK→transaction_currencies; made nullable in 2019_03_22 | "journal currency", i.e. the source leg's currency |
| `description` | string(1024) | The factory truncates to 1000 |
| `date` | originally `date`; changed to `dateTime` in `2019_02_05_055516_changes_for_v4711.php` / `..._v4712.php` | |
| `date_tz` | string(50) nullable | `2024_11_05_062108_add_date_tz_columns.php` |
| `interest_date`, `book_date`, `process_date` | date nullable | **Legacy.** They are still in the 2016 create script and still cast in `app/Models/TransactionJournal.php`, but they are not `$fillable`. The factory writes these dates to `journal_meta` instead (see §6). |
| `order` | int default 0 | Order of splits inside a group |
| `tag_count` | int | Factory writes 0 |
| `encrypted` | bool | Legacy |
| `completed` | bool | `false` while a batch submission still waits for post-processing |

Indices: `2024_03_03_174645_add_indices.php` adds single-column indices on `user_id, user_group_id, date, transaction_group_id, transaction_type_id, transaction_currency_id, bill_id`. `2026_01_28_201901_migrations_01_2026.php` adds `idx_tj_deleted(deleted_at)`.

#### `transactions` (the legs)
| Column | Type | Added by |
|---|---|---|
| `id`, timestamps, `deleted_at` | | 2016 create |
| `account_id` | FK→accounts cascade | 2016 |
| `transaction_journal_id` | FK→transaction_journals cascade | 2016 |
| `description` | string(1024) nullable | 2016; the factory always writes `null` |
| `amount` | **decimal(32,12)**, signed | 2016 |
| `identifier` | smallint default 0 | `2016_10_09_150037_expand_transactions_table.php` (legacy split pairing) |
| `transaction_currency_id` | int nullable, FK | `2017_04_13_163623_changes_for_v440.php` |
| `foreign_amount` | decimal(32,12) nullable | `2017_06_02_105232_changes_for_v450.php` |
| `foreign_currency_id` | int nullable FK set null | same |
| `reconciled` | bool default 0 | `2017_11_04_170844_changes_for_v470a.php` |
| `balance_before`, `balance_after` | decimal(32,12) nullable | `2024_07_28_145631_add_running_balance.php` |
| `balance_dirty` | bool **default true** | same |
| `native_amount`, `native_foreign_amount` | decimal(32,12) nullable | `2024_12_19_061003_add_native_amount_column.php` |

Indices: `account_id, transaction_journal_id, transaction_currency_id, foreign_currency_id` (2024_03_03), plus a composite `idx_tx_journal_amount(transaction_journal_id, amount)` (2026_01_28). The composite index supports the very common "source = amount<0 / destination = amount>0" join.

#### `transaction_types` and `account_types`
`transaction_types(id, type string(50) unique, timestamps, deleted_at)` comes from `2016_06_16_000000_create_support_tables.php`. Rows are seeded from `app/Enums/TransactionTypeEnum.php` by `database/seeders/TransactionTypeSeeder.php`. Account types are seeded the same way from `app/Enums/AccountTypeEnum.php`.

- **Transaction types:** `Withdrawal`, `Deposit`, `Transfer`, `Opening balance`, `Reconciliation`, `Liability credit`, `Invalid`.
- **Account types:** `Asset account`, `Beneficiary account`, `Cash account`, `Credit card`, `Debt`, `Default account`, `Expense account`, `Import account`, `Initial balance account`, `Liability credit account`, `Loan`, `Mortgage`, `Reconciliation account`, `Revenue account`. `Beneficiary`, `Credit card`, `Default` and `Import` do not appear in any of the routing matrices below. They are legacy types.

#### `journal_meta`
`(id, timestamps, transaction_journal_id FK cascade, name string(255), data text, hash string(64))`, plus `deleted_at` from `2016_11_24_210552_changes_for_v420.php`. In the model (`app/Models/TransactionJournalMeta.php`), `data` is **JSON-encoded** on write and `hash = sha256(json)`.

#### `journal_links` / `link_types`
Created in `2017_08_20_062014_changes_for_v470.php`. `journal_links(link_type_id, source_id→journals cascade, destination_id→journals cascade, comment)` has unique key `(link_type_id, source_id, destination_id)`. The seeded link types (`database/seeders/LinkTypeSeeder.php`) are *Related*, *Refund*, *Paid* and *Reimbursement*, each with inward and outward phrasing. Links connect **journals, not groups**. They carry no accounting effect: a "refund" link does not offset amounts.

### 1.3 Soft deletes and what "delete" really does

`TransactionGroup`, `TransactionJournal`, `Transaction`, `TransactionJournalMeta` and `AuditLogEntry` all use `SoftDeletes`. But deleting a journal is **not reversible in practice**:

- `app/Handlers/Observer/DeletedTransactionGroupObserver.php` soft-deletes every journal when a group is deleted.
- `app/Handlers/Observer/DeletedTransactionJournalObserver.php::deleting()` does the following:
  - soft-deletes both legs;
  - **hard-deletes** journal links and the pivot rows in `budget_transaction_journal`, `category_transaction_journal` and `tag_transaction_journal`;
  - destroys attachments;
  - deletes meta, locations, notes **and the journal's `auditLogEntries`**;
  - nulls `piggy_bank_events.transaction_journal_id`.

  So a "restored" journal would come back without category, budget, tags, links or history. The observer also has a comment, "set all transactions AFTER this one to balance_dirty for recalc", but no code follows it.
- `app/Services/Internal/Destroy/JournalDestroyService.php` deletes the group only when `$group->transactionJournals->count() === 0`. It counts *before* the journal itself is deleted, so the condition can never be true for the last split. Empty groups are cleaned up later by `correction:empty-groups` (`RemovesEmptyGroups`).

---

## 2. Transaction types and the account-type matrix

### 2.1 Allowed source → destination combinations (`firefly.source_dests`)

`source_dests` is the matrix that `AccountValidator` loads into `$this->combinations` (`app/Validation/AccountValidator.php::__construct`). `correction:account-types` also uses it to find broken journals.

| Transaction type | Source account type | Allowed destination account types |
|---|---|---|
| **Withdrawal** | Asset | Expense, Loan, Debt, Mortgage, Cash |
| | Loan / Debt / Mortgage | Expense, Cash |
| **Deposit** | Revenue | Asset, Loan, Debt, Mortgage |
| | Cash | Asset, Loan, Debt, Mortgage |
| | Loan / Debt / Mortgage | Asset |
| **Transfer** | Asset | Asset |
| | Loan / Debt / Mortgage | Loan, Debt, Mortgage |
| **Opening balance** | Asset / Loan / Debt / Mortgage | Initial balance |
| | Initial balance | Asset, Loan, Debt, Mortgage |
| **Reconciliation** | Reconciliation | Asset |
| | Asset | Reconciliation |
| **Liability credit** | Loan / Debt / Mortgage | Liability credit |
| | Liability credit | Loan, Debt, Mortgage |
| **Invalid** | — | (not in the matrix; it exists only as a type row) |

Notable design choices visible in this matrix:
- Paying a loan from an asset account is a **Withdrawal** (Asset → Loan), not a Transfer.
- Money borrowed into an asset is a **Deposit** (Loan → Asset).
- Transfers are only Asset↔Asset or Liability↔Liability.

`app/Console/Commands/Correction/CorrectsAccountTypes.php::shouldBeTransfer/shouldBeDeposit` re-types old "transfers" between asset and liability into Withdrawal or Deposit.

### 2.2 Type inference from the account pair (`firefly.account_to_transaction`)

Rows are source types and columns are destination types. An empty cell means "no type", i.e. the pair is not allowed.

| Source ↓ / Dest → | Asset | Cash | Expense | Revenue | Loan | Debt | Mortgage | Initial bal. | Reconciliation | Liab. credit |
|---|---|---|---|---|---|---|---|---|---|---|
| **Asset** | Transfer | Withdrawal | Withdrawal | | Withdrawal | Withdrawal | Withdrawal | Opening bal. | Reconciliation | |
| **Cash** | Deposit | | | | Deposit | Deposit | Deposit | | | |
| **Revenue** | Deposit | | | | Deposit | Deposit | Deposit | | | |
| **Loan/Debt/Mortgage** | Deposit | | Withdrawal | | Transfer | Transfer | Transfer | Opening bal. | | |
| **Initial balance** | Opening bal. | | | | Opening bal. | Opening bal. | Opening bal. | | | |
| **Reconciliation** | Reconciliation | | | | | | | | | |
| **Liability credit** | | | | | Liab. credit | Liab. credit | Liab. credit | | | |
| **Expense** | (cannot be a source) | | | | | | | | | |

Where this table is used:
- `app/Http/Controllers/Transaction/CreateController.php` and `EditController.php` pass it to the frontend as `$accountToTypes`. The create form can then infer the type from the chosen accounts.
- `correction:transaction-types` (`CorrectsTransactionTypes.php`) uses it to re-type journals.

**Inconsistencies verified in config.** Treat them as a warning about keeping several overlapping tables:
- `source_dests` allows Withdrawal Loan/Debt/Mortgage → Cash and Liability → Liability-credit. `account_to_transaction` has no entry for either pair.
- `correction:transaction-types` would therefore compute an empty expected type for such journals. That command is commented out of `CorrectsDatabase` with the note "resource heavy, disabled".

### 2.3 The other rule tables

| Key in `config/firefly.php` | Purpose | Consumer |
|---|---|---|
| `expected_source_types.source/destination[type]` | Account types to search, *in order of preference*, when resolving a source or destination by id, IBAN, number or name | `app/Services/Internal/Support/JournalServiceTrait.php::getAccount()` |
| `allowed_opposing_types.source/destination[accountType]` | Which account types may sit on the other side | Passed to the create/edit screens (`Transaction/CreateController.php`, `EditController.php`) and exposed through the config binder `app/Support/Binder/EitherConfigKey.php` |
| `allowed_transaction_types.source/destination[accountType]` | Which transaction types an account type may take part in | No PHP consumer found in `app/` (config only) |
| `dynamic_creation_allowed` | Expense, Revenue, Initial balance, Reconciliation, Liability credit: types that may be auto-created | `AccountValidator::canCreateType` (a hard-coded list without Reconciliation) and `JournalServiceTrait::getCreatableType` |
| `journal_meta_fields` | Meta keys persisted per journal | `TransactionJournalFactory::storeMetaFields` |

### 2.4 Validation logic per type (`app/Validation/Account/*`)

`AccountValidator::validateSource/validateDestination` dispatches on the type:

- **Withdrawal** (`WithdrawalValidation.php`): the source must be an existing account whose type is one of the keys of `source_dests[Withdrawal]`. The destination may be created when the allowed list contains a creatable type such as Expense.
- **Deposit** (`DepositValidation.php`):
  - The source may be a not-yet-existing *Revenue* account. The validator then sets a dummy `new Account()` of type Revenue.
  - An IBAN that already belongs to a non-revenue account is rejected (`deposit_src_iban_exists`).
  - The destination must be found unless creatable.
- **Transfer** (`TransferValidation.php`): both accounts must exist (nothing is creatable), and **source ≠ destination**.
- **Opening balance** (`OBValidation.php`): the source may be a dummy *Initial balance* account.
- **Reconciliation** (`ReconciliationValidation.php`): *either* side may be omitted, and the factory fills in the reconciliation account. `TransactionValidation::sanityCheckReconciliation` rejects requests where both sides, or neither side, are given.
- **Liability credit** (`LiabilityValidation.php`): the source must be a liability (or a named dummy). The destination must be a liability when the source is the Liability-credit dummy.
- Any other type falls into `validateGenericSource` or fails the destination check.

---

## 3. Amounts, signs and the zero-sum invariant

### 3.1 Signing convention

`app/Factory/TransactionFactory.php`:

```php
public function createNegative(string $amount, ?string $foreignAmount): Transaction
{   ... return $this->create(Steam::negative($amount), $foreignAmount /* also negated */); }
public function createPositive(string $amount, ?string $foreignAmount): Transaction
{   ... return $this->create(Steam::positive($amount), $foreignAmount /* also abs() */); }
```

- API input must be **strictly positive**. `transactions.*.amount` uses `IsValidPositiveAmount` (`app/Rules/IsValidPositiveAmount.php`), which rejects empty, non-numeric, scientific-notation, ≤0 and over-large values. `foreign_amount` uses `IsValidZeroOrMoreAmount`.
- The direction is carried **entirely by which account is the source**. The source leg is always stored negative and the destination leg always positive. Read paths depend on this: `GroupCollector` joins `source` as `amount < 0` and `destination` as `amount > 0` (`app/Helpers/Collector/GroupCollector.php::startQuery`).
- A *negative* opening balance is expressed by swapping the accounts, not by negating the amount. In `app/Services/Internal/Support/AccountServiceTrait.php::createOBGroupV2`, amount > 0 means Initial-balance → Account, amount < 0 means Account → Initial-balance, and the amount is then forced positive. A zero opening balance throws.
- Amounts are PHP strings handled with **bcmath** (`bcadd`, `bccomp`, `bcmul`) in `app/Support/Steam.php`. They are stored as `DECIMAL(32,12)`. `firefly-iii:force-decimal-size` (`app/Console/Commands/System/ForcesDecimalSize.php`) re-asserts the column size and rounds stored amounts that have more decimals than the currency allows. The command itself warns it is "dangerous and can cause data loss".

### 3.2 Multi-currency legs: when the sum is *not* zero

`TransactionJournalFactory::createJournal` picks the currency as follows:
1. The journal currency is the source account's currency. For deposits it is the destination account's currency (`getCurrencyByAccount`).
2. For transfers, the foreign currency is forced to the destination account's currency (`getForeignByAccount`).
3. When a foreign currency exists **and** the journal is a Transfer or runs between an asset and a liability (`isBetweenAssetAndLiability`), the destination leg is **swapped**. Its `transaction_currency_id` becomes the foreign currency, its `amount` becomes the foreign amount, and its `foreign_*` fields hold the original currency and amount.

So **each leg's `amount` is always in its own account's currency**. Running balances and `SUM(amount)` per account then work without conversion. The cost is that `SUM(amount)` over such a journal is not zero. The invariant the code actually checks is broader. `app/Console/Commands/Integrity/ReportsSums.php` checks, per user:

```
SUM(transactions.amount) + SUM(transactions.foreign_amount) == 0
```

For a swapped transfer of 100 EUR → 108 USD this holds: (−100 + 108) + (−108 + 100) = 0.

For ordinary withdrawals in a foreign currency (for example a card payment of 50 USD from a EUR account), both legs keep `amount = ∓45 EUR` and `foreign_amount = ∓50 USD`. Both sums are zero there.

Validation demands this foreign data. When the source and destination are both asset/liability accounts with different currencies, `TransactionValidation::sanityCheckForeignCurrency` requires a `foreign_amount` and a `foreign_currency_*` that match the **destination** account's currency.

### 3.3 Where the invariant is (and is not) enforced

| Layer | Enforced? | Evidence |
|---|---|---|
| Database (CHECK, trigger, FK on pair) | **No** | Migrations define only FKs and indices. No CHECK or trigger exists. |
| DB transaction around the write | **No** | No `DB::transaction`, `beginTransaction`, `commit` or `rollBack` in `app/` apart from `ForcesMigrations`. |
| Factory | **Yes, by construction** | Always one `createNegative` plus one `createPositive` with the same `$row['amount']`. On failure, `forceDeleteOnError` → `JournalDestroyService::destroy` → **soft** delete, plus `forceTrDelete` of the negative leg. |
| Request validation | Indirectly | Positive amount; same type across splits; account pair valid for type; same source (withdrawal), same destination (deposit) or both (transfer) across splits (`validateEqualAccounts`). |
| Update service | **Yes, by construction** | `JournalUpdateService::updateAmount` rewrites both legs as `negative($amount)` / `positive($amount)`. `updateCurrency` sets the same currency on journal and both legs. |
| Post-hoc repair | Yes | `correction:uneven-amounts`, `correction:empty-journals`, `correction:zero-amounts`, `integrity:total-sums` (see §8). |

**Takeaway:** The two-leg, zero-sum invariant holds because there is exactly one code path that writes legs and it always writes a matched pair. Several *other* paths write `transactions` directly with `update()`:
- the bulk `account_id` rewrite in `ProcessesUpdatedTransactionGroup::unifyAccountsForGroup`;
- `reconcileById`;
- the opening-balance update in `AccountServiceTrait::updateOBGroupV2` / `updateCreditTransaction`;
- correction commands.

These paths are trusted to preserve the pair.

---

## 4. Splits (groups with multiple journals)

- A split is a `transaction_groups` row with *n* journals, each with its own two legs, description, category, budget, tags, meta, notes and `order`.
- Rules enforced in `app/Validation/TransactionValidation.php` and `app/Validation/GroupValidation.php`:
  - All splits must have the **same type** (`validateTransactionTypes` → `transaction_types_equal`).
  - **Withdrawal** splits share one source; **deposit** splits share one destination; **transfer** splits share both (`validateEqualAccounts`, with `validateEqualAccountsForUpdate` for edits).
  - A group with more than one split needs a group title (`validateGroupDescription`). At least one split must have a description (`validateDescriptions`). Splits without one are stored as "(empty description)" (`TransactionJournalFactory::getDescription`).
- After every update, `app/Listeners/Model/TransactionGroup/ProcessesUpdatedTransactionGroup.php::unifyAccountsForGroup` takes the first journal (ordered date DESC, order ASC, id DESC, description DESC). It then **overwrites `account_id`** on all other splits' source legs (withdrawal/transfer) and/or destination legs (deposit/transfer) to match. `correction:group-accounts` fires the same logic for every multi-journal group.
- Legacy: before v4.7.8 a split was one journal with 2n legs. The `identifier` column paired the legs (`AddsTransactionIdentifiers`), and `UpgradesToGroups` converted those journals into groups. In current code `identifier` is always written as `0`.

Type inference for splits during update: if a new split arrives without `type`, `GroupUpdateService::updateTransactions` copies the type of a random existing journal in the group (`inRandomOrder()`).

---

## 5. Creation flow

```mermaid
sequenceDiagram
    autonumber
    participant C as Client (v3 JS / API)
    participant R as Api V1 StoreRequest
    participant V as TransactionValidation + AccountValidator
    participant Repo as TransactionGroupRepository::store
    participant GF as TransactionGroupFactory
    participant JF as TransactionJournalFactory
    participant TF as TransactionFactory
    participant DB as DB (no transaction)
    participant EV as Events/Listeners

    C->>R: POST /api/v1/transactions {transactions:[...]}
    R->>V: rules() + withValidator(): array, >=1 split, descriptions,<br/>same type, foreign currency, account pairs, equal accounts, group title
    V-->>R: ok / 422
    R->>Repo: getAll()
    Repo->>GF: create(data)
    GF->>JF: create(data) - loop over splits
    loop per split
        JF->>JF: import_hash_v2 = sha256(json(row)); optional duplicate check
        JF->>JF: findTransactionType, currency, foreign currency, bill (withdrawal only)
        JF->>V: validateAccounts(row) (again)
        JF->>JF: getAccount(source/destination) find by id/IBAN/number/name, else create Expense/Revenue/..., else Cash account
        JF->>DB: INSERT transaction_journals (date, date_tz, order, completed)
        JF->>TF: createNegative(amount, foreign) on source
        TF->>DB: INSERT transactions (amount<0)
        JF->>TF: createPositive(amount or swapped foreign) on destination
        TF->>DB: INSERT transactions (amount>0)
        JF->>DB: budget, category, notes, piggy event, tags, journal_meta, location
    end
    GF->>DB: INSERT transaction_groups; set journals.transaction_group_id
    Repo->>EV: Preferences::mark(); event CreatedSingleTransactionGroup(flags, objects)
    EV->>EV: rules, credit recalculation, webhooks, delete period_statistics,<br/>AccountBalanceCalculator (running balance), mark journals completed
```

Points worth copying or avoiding:
- **Validation runs twice.** It runs once in the request (`StoreRequest::withValidator`) and once in the factory (`TransactionJournalFactory::validateAccounts`). The second run protects internal callers, such as recurring transactions, rules and the reconcile controller, that bypass the HTTP request.
- **Journals are inserted before their group exists.** The group is saved last (`TransactionGroupFactory::create`) and attached via `saveMany`. A crash in between leaves journals with `transaction_group_id = NULL`.
- **Duplicate detection** is optional (`error_if_duplicate_hash`). The SHA-256 of the incoming row is always stored as `journal_meta.import_hash_v2`. When the flag is set, `errorIfDuplicate` looks it up, including in soft-deleted rows.
- **Counterparty auto-creation.** `JournalServiceTrait::getAccount()` searches by id, then IBAN, then account number, then name, within the `expected_source_types` preference list. If nothing is found, it creates an account of the first creatable type, and asset accounts are never auto-created. As a last resort it uses the user's single "Cash account" (`AccountRepository::getCashAccount`).
- **Post-processing is event-driven.** `ProcessesNewTransactionGroup` implements `ShouldQueue`, but the default `QUEUE_CONNECTION` is `sync` (`config/queue.php`). Rules, webhooks and balance recalculation therefore run inside the request unless a queue is configured.
- **Batch mode.** With `batch_submission` and `enable_batch_processing`, journals are written with `completed = false` and the listener returns early. A later `UserRequestedBatchProcessing` event processes the batch plus `getAllUncompletedJournals()`.
- **Other creators.**
  - Opening balance and liability credit groups are created from account create/update (`AccountServiceTrait::createOBGroupV2`, `createCreditTransaction`).
  - Reconciliation groups are created by `app/Http/Controllers/Account/ReconcileController.php::createReconciliation`. That method calls `TransactionGroupFactory` **directly**, so no `CreatedSingleTransactionGroup` event fires.
  - The API `type` rule only accepts `withdrawal, deposit, transfer, opening-balance, reconciliation`. *Liability credit* cannot be posted through the transactions API.

---

## 6. Journal meta, dates and links

`config/firefly.php` → `journal_meta_fields` lists the keys that `TransactionJournalFactory::storeMetaFields` tries to persist for every split:

| Group | Keys |
|---|---|
| SEPA | `sepa_cc, sepa_ct_op, sepa_ct_id, sepa_db, sepa_country, sepa_ep, sepa_ci, sepa_batch_id, external_url` |
| Dates | `interest_date, book_date, process_date, due_date, payment_date, invoice_date` |
| Other | `recurrence_id, internal_reference, bunq_payment_id, import_hash, import_hash_v2, external_id, original_source` |
| Recurring | `recurrence_total, recurrence_count, recurrence_date` |

Storage rules:
- Each key is a row in `journal_meta` (`TransactionJournalMetaFactory::updateOrCreate`).
- Empty strings are not stored, and an existing row is deleted when the new value is blank or null.
- Carbon dates are converted to the app timezone and stored as `Y-m-d H:i:s` (`storeMeta`). The value is JSON-encoded by the model mutator.
- The API accepts the six date fields with bounds `after:1970-01-02`, `before:2038-01-17`.
- There is also an internal key, `_internal_previous_date`. `JournalUpdateService::updateField('date')` writes the *old* date whenever a journal's date moves **later**. The running-balance recalculation uses it to start from the earlier of the old and new dates.

The *booking* date that drives ledgers and balances is `transaction_journals.date` together with `date_tz`. The other dates are informational and stored only as meta.

Links (`journal_links`) are created by `app/Repositories/LinkType/LinkTypeRepository.php::storeLink`, which is idempotent per (type, inward, outward) and can carry a note. As noted in §1.3, links are hard-deleted when either journal is deleted.

---

## 7. Update, delete and type conversion

### 7.1 Update
- `GroupUpdateService::update` (`app/Services/Internal/Update/GroupUpdateService.php`):
  - updates the title and audits it (`update_group_title`);
  - with one split in and one split stored, updates it in place;
  - otherwise matches incoming rows by `transaction_journal_id`, updates the matches, **creates** journals for rows without an id, and **destroys** stored journals that are missing from the request. A split edit is therefore a set replacement.
- `JournalUpdateService::update` runs the following steps in order:
  1. account and type changes, only if `hasValidAccounts()` (it refuses when the new source equals the new destination);
  2. bill (withdrawals only);
  3. description, date and order;
  4. category, budget (budgets are removed from transfers), tags, reconciled, notes, meta;
  5. currency (forced onto journal and both legs), amount (both legs rewritten, `balance_dirty = true`), foreign amount;
  6. location.
- **Audit entries** (`TransactionGroupRequestsAuditLogEntry`) are raised for `update_description`, `update_date`, `update_order`, `update_amount` (before/after with currency symbol) and the foreign amount, among others. Rule actions also raise them (`app/TransactionRules/Actions/*`, for example `ConvertToDeposit`, `DeleteTransaction`, `AddTag`).
- **Reconciled legs are only partly protected.** `GroupValidation::preventUpdateReconciled` (API update) blocks amount, currency and account fields on a reconciled group, but only for request rows that themselves contain `reconciled: true`. A row that omits `reconciled`, or sends `false`, passes the check.

### 7.2 Delete
`TransactionGroupDestroyService` collects the affected objects, soft-deletes each journal via `JournalDestroyService` (observers cascade as in §1.3), soft-deletes the group, and fires `DestroyedSingleTransactionGroup`. Deleting a *single split* through `DELETE /api/v1/transaction-journals/{id}` (`DestroyController::destroyJournal`) calls only `JournalDestroyService`. **No event fires**, so no running-balance recalculation, credit recalculation or webhook happens for that path.

### 7.3 Type conversion
`app/Http/Controllers/Transaction/ConvertController.php`:
- Only Withdrawal, Deposit, Transfer and Reconciliation groups are convertible or editable (`UserNavigation::isEditableGroup`). Opening balances are edited through the account.
- `postIndex` converts each journal separately. It re-validates the new source and destination with `AccountValidator` for the target type, then sends `{source, destination, type}` to `JournalUpdateService`.
- For Withdrawal→Transfer and Deposit→Transfer between accounts with different currencies, it sets `currency_id`, `foreign_currency_id` and `foreign_amount = abs(source amount)`. The code itself comments that this is "not the best solution", because the true converted amount is unknown.
- Finally it fires `UpdatedSingleTransactionGroup`.

Rule actions `ConvertToDeposit`, `ConvertToTransfer` and `ConvertToWithdrawal` do the same automatically and audit the change.

---

## 8. Integrity and correction commands

`firefly-iii:upgrade-database` (run by Composer `post-update-cmd`) ends by calling `firefly-iii:correct-database`. That command runs the correction commands below in sequence and finishes with `firefly-iii:report-integrity`. The double-entry related ones are:

| Command (class) | Invariant protected | What it does |
|---|---|---|
| `correction:uneven-amounts` (`CorrectsUnevenAmount`) | Per journal Σ`amount` = 0, unless it is a legitimate foreign-currency transfer or asset↔liability journal; legs use the journal currency | Groups non-deleted legs by journal and checks the SUM. If there is no negative leg or no positive leg, it **hard-deletes** the journal and its legs. Otherwise it sets `destination.amount = -source.amount`, skipping cross-currency transfers and asset↔liability journals. It also migrates "old-style" foreign transfers to the swapped layout (`convertOldStyleTransfers`) and asset/liability journals to "amount in own account currency" (`convertOldStyleTransactions`). `matchCurrencies` forces leg currency = journal currency where neither exception applies. Then it recalculates running balances. |
| `correction:empty-journals` (`RemovesEmptyJournals`) | Legs come in pairs; a journal has legs | Deletes journals whose number of non-deleted legs is **odd**, and journals with **no** legs. |
| `correction:zero-amounts` (`RemovesZeroAmount`) | No zero legs (they would match neither `amount<0` nor `amount>0`) | Deletes journals with any `amount = 0` leg. |
| `correction:orphaned-transactions` (`RemovesOrphanedTransactions`) | No live child under a deleted parent | Deletes journals in deleted groups, legs of deleted journals, and journals that touch a deleted account. |
| `correction:empty-groups` (`RemovesEmptyGroups`) | Group has ≥1 journal | Soft-deletes empty groups. |
| `correction:account-types` (`CorrectsAccountTypes`) | Account pair valid for type (`source_dests`) | A single SQL query finds journals whose (type, source type, dest type) is not allowed. Each one is re-inspected: it must have exactly 2 legs or it is reported. It may be converted (Transfer→Withdrawal/Deposit), given a new Expense or Revenue account, or moved to an alternative account with the same name and correct type. Unfixable cases are reported. |
| `correction:transaction-types` (`CorrectsTransactionTypes`) | Type = `account_to_transaction[src][dst]` | Re-types journals; also fails on 0 or >1 source/destination legs. **Disabled** in `CorrectsDatabase`. |
| `correction:amounts` (`CorrectsAmounts`) | Transfers between same-currency accounts carry no foreign data; foreign currency = destination currency | Fixes transfer currencies and forces positive values on budgets, bills, piggy banks, etc. |
| `correction:clears-empty-foreign-amounts` | `foreign_currency_id` only when `foreign_amount` exists | Nulls dangling foreign currency references. |
| `correction:opening-balance-currencies` | OB leg currency = account currency | Aligns currencies. |
| `correction:transfer-budgets`, `correction:bills` | Budgets never on transfers; bills only on withdrawals | Removes invalid associations. |
| `correction:group-accounts` (`CorrectsGroupAccounts`) | All splits share source/destination as the type requires | Fires `UpdatedSingleTransactionGroup` with `unifyOnly` for all multi-split groups. |
| `correction:group-information` | Every object belongs to a `user_group` | Back-fills `user_group_id`. |
| `correction:recalculates-liabilities` (`TriggersCreditCalculation`) | Liability "current debt" meta matches its legs | Runs `CreditRecalculateService`. |
| `integrity:total-sums` (`ReportsSums`) | Σamount + Σforeign_amount = 0 per user | Reports only. |
| `integrity:empty-objects` | — | Reports empty budgets, categories, etc. |

Observations:
- Several "deletes" here are Eloquent soft deletes (`$journal->delete()`). `CorrectsUnevenAmount::fixJournal` uses `forceDelete()` (permanent) for one-legged journals.
- The repair logic encodes *knowledge of past bugs*: old transfer layouts, liability conventions and long descriptions. That is the price of not having DB-level constraints from day one.

---

## 9. Worked examples (rows actually written)

Assumptions: user 1, user_group 1, primary currency EUR (id 1), USD id 2. Asset "Checking" (id 10, EUR), asset "Savings USD" (id 11, USD), expense "Supermarket" (id 20), expense "Pharmacy" (id 21). Transaction type ids follow the seeder order of `TransactionTypeEnum::cases()`: in `app/Enums/TransactionTypeEnum.php` that is DEPOSIT=1, INVALID=2, LIABILITY_CREDIT=3, OPENING_BALANCE=4, RECONCILIATION=5, TRANSFER=6, WITHDRAWAL=7. The real ids depend on the installation. "Convert to primary currency" is off, so `native_*` = NULL (`ConvertsAmountToPrimaryAmount::convert`). Running-balance columns are shown *after* the listener ran. Immediately after INSERT they are NULL with `balance_dirty = 1`. Checking held 1,000.00 EUR before 2026-11-20.

### 9.1 Withdrawal: 42.50 EUR at "Supermarket"

API payload: `{"transactions":[{"type":"withdrawal","date":"2026-11-20","amount":"42.50","description":"Groceries","source_id":10,"destination_name":"Supermarket","category_name":"Food"}]}`

`transaction_groups`

| id | user_id | user_group_id | title |
|---|---|---|---|
| 500 | 1 | 1 | NULL |

`transaction_journals`

| id | transaction_group_id | transaction_type_id | transaction_currency_id | description | date | date_tz | order | bill_id | completed |
|---|---|---|---|---|---|---|---|---|---|
| 900 | 500 | 7 (Withdrawal) | 1 (EUR) | Groceries | 2026-11-20 00:00:00 | UTC (app timezone; `TZ` env, default UTC in `config/app.php`) | 0 | NULL | 1 |

`transactions`

| id | journal | account_id | currency | amount | foreign_amount | foreign_cur | reconciled | balance_before | balance_after | balance_dirty |
|---|---|---|---|---|---|---|---|---|---|---|
| 1800 | 900 | 10 Checking | EUR | **-42.500000000000** | NULL | NULL | 0 | 1000.00 | 957.50 | 0 |
| 1801 | 900 | 20 Supermarket | EUR | **42.500000000000** | NULL | NULL | 0 | (expense acct running total) | … | 0 |

Side rows:
- `journal_meta(900, 'import_hash_v2', '"<sha256>"')`. Other meta keys are blank and therefore not stored.
- `category_transaction_journal(category Food, 900)`, with the category created by name if needed.
- If "Supermarket" did not exist, an `accounts` row of type *Expense account* is created first.

Σamount = 0.

### 9.2 Cross-currency transfer: 100.00 EUR from Checking to Savings USD (108.00 USD arrives)

Payload: `type: transfer, source_id: 10, destination_id: 11, amount: 100, foreign_amount: 108, foreign_currency_code: USD`. Validation requires the foreign data because the account currencies differ.

`transaction_journals`: id 901, type Transfer, `transaction_currency_id = 1 (EUR)`, i.e. the source currency.

`transactions`

| id | account | transaction_currency | amount | foreign_currency | foreign_amount |
|---|---|---|---|---|---|
| 1802 | 10 Checking | EUR | **-100.00** | USD | -108.00 |
| 1803 | 11 Savings USD | **USD** | **+108.00** | **EUR** | +100.00 |

The destination leg is *swapped* (`TransactionJournalFactory::createJournal`, branch "Swap primary/foreign amounts in transfer"):
- Σamount = +8, Σforeign_amount = −8, total = 0. This is the invariant `integrity:total-sums` checks.
- Checking's running balance moves by −100 EUR, and Savings USD's by +108 USD, each in its own currency.

Same-currency transfer: both legs EUR ∓100 and `foreign_*` NULL. `correction:amounts` removes stray foreign data on same-currency transfers.

### 9.3 Split withdrawal: one receipt, three splits

Payload: `group_title: "Weekend shopping"` with three withdrawal splits that all have `source_id: 10` (required for withdrawal splits):
- split 0: 40.00 to Supermarket, category Food;
- split 1: 15.00 to Supermarket, category Household;
- split 2: 10.00 to Pharmacy, category Health.

Orders are 0, 1, 2 as sent.

`transaction_groups`: id 502, title "Weekend shopping".

`transaction_journals`

| id | group | type | description | date | order |
|---|---|---|---|---|---|
| 902 | 502 | Withdrawal | Food | 2026-11-21 | 0 |
| 903 | 502 | Withdrawal | Household | 2026-11-21 | 1 |
| 904 | 502 | Withdrawal | Health | 2026-11-21 | 2 |

`transactions` (six legs, two per journal)

| id | journal | account | amount |
|---|---|---|---|
| 1804 | 902 | 10 Checking | -40.00 |
| 1805 | 902 | 20 Supermarket | 40.00 |
| 1806 | 903 | 10 Checking | -15.00 |
| 1807 | 903 | 20 Supermarket | 15.00 |
| 1808 | 904 | 10 Checking | -10.00 |
| 1809 | 904 | 21 Pharmacy | 10.00 |

Each journal sums to zero on its own, so the group does too. Each split has its own category pivot row and `import_hash_v2`. The register sorts by `order ASC` within a date, so split 0 appears on top. The running-balance calculator walks the *reverse* order (date ASC, **order DESC**, id ASC; see report 04).

Checking's legs therefore get these balances, starting from 957.50 after §9.1 (the transfer of §9.2 on its own date is ignored here for simplicity):
- 1808: 957.50 → 947.50
- 1806: → 932.50
- 1804: → 892.50

---

## 10. Comparison with formal double-entry accounting

| Formal concept | Firefly III equivalent | Gap / difference |
|---|---|---|
| General journal entry (balanced set of debit/credit lines) | `transaction_journals` with exactly 2 `transactions`; a *group* bundles several journals | An entry is always exactly 2 lines. A 1-to-n entry (one credit, n debits) is modelled as n journals that repeat the shared side. There is no free-form compound entry. |
| Debit / credit | Sign of `amount`: source = negative, destination = positive | No debit/credit columns or vocabulary. The sign means "money left / entered this account". For asset accounts negative ≈ credit, but for liabilities the meaning flips: a payment *to* a loan is positive. |
| Chart of accounts (hierarchical, Assets/Liabilities/Equity/Income/Expense) | Flat `accounts` typed by `account_types` (Asset, Loan/Debt/Mortgage, Expense, Revenue, Cash, Initial balance, Reconciliation, Liability credit) | No account codes, parent/child structure or equity accounts. Categories, budgets and tags are a separate, orthogonal classification on journals, not accounts. Expense and Revenue accounts are *counterparties* (shops, employers), not P&L lines. |
| Equity / opening balance equity | "Initial balance account" per asset/liability, auto-created | Acts like an opening-balance equity account, one per account. |
| Suspense / adjustment | "Reconciliation account" per asset account and currency (`AccountRepository::getReconciliation`) | Holds reconciliation differences. |
| Entry immutability; corrections by reversal | Rows are **updated in place**; deletes are soft but strip meta | No reversal entries. Edits are partly audited, and audit rows are deleted with the journal (see report 04 §7). |
| Trial balance | `integrity:total-sums` (global zero check per user) | No per-account debit/credit trial balance report. Per-account balances are SUMs (report 04). |
| Period close / closing entries / retained earnings | None | No closing process. Income and expense never "close" into equity. |
| Multi-currency (functional currency, revaluation) | Leg-level currency + `foreign_amount`; `native_amount` cached at the transaction date's rate | No realized/unrealized FX gain entries. Cross-currency transfers are allowed to be "unbalanced" in `amount`. |
| Subledgers (AR/AP) | Bills/subscriptions linked via `bill_id`; liabilities with `current_debt` meta | No invoices or receivables ledger. |

### What a Finance Module can borrow
1. **Make the counterparty an account.** Firefly's "every leg hits an account, and expense and revenue counterparties are auto-created accounts" removes single-entry shortcuts while staying user-friendly.
2. **Keep a declarative account-type × transaction-type matrix** for validation and inference, but keep **one** source of truth. Firefly's four overlapping tables already disagree.
3. **Enforce the balance in the database too.** Use a deferred constraint or trigger on Σ per journal per currency, or keep the pair in one row. Wrap creation in a DB transaction. Firefly relies on compensating soft deletes and nightly repair commands.
4. **Store each leg in its own account currency** with an explicit counter-currency amount. That keeps per-account balances simple. Define the cross-currency invariant explicitly, as Firefly's Σamount + Σforeign = 0, or better, per-journal via a stored rate.
5. **Use reversals rather than updates** if auditability matters. Keep the audit log independent of the lifecycle of the audited row.
