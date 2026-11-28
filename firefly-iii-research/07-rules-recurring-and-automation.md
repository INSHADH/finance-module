# 07 — Rules, Recurring Transactions & Automation in Firefly III

> Source: Firefly III shallow clone, commit `e1a90bf` (version string `6.7.9` in `config/firefly.php`). All file paths are relative to the repo root. Everything here was checked against the code. Where the code does something surprising, it is marked **Observation**.

---

## 1. Executive summary

Firefly III automates four things: **rules** (if-this-then-that on transactions), **recurring transactions** (templates that create transactions on a schedule), **bills/subscriptions** (expected payments with due-date tracking and alerts), and **auto-budgets** (budget limits created each period). All scheduled work runs through one cron entry point.

Key design facts:

1. **The rules engine reuses the search engine.** `app/TransactionRules/Engine/SearchRuleEngine.php` evaluates no trigger in PHP itself. It turns each rule's triggers into a query string such as `description_contains:"netflix" amount_more:"10" journal_id:"123"` and runs it through `app/Support/Search/OperatorQuerySearch.php`. That class maps each operator onto the SQL-building `GroupCollector`. The **trigger vocabulary is therefore the search-operator vocabulary**: 145 root operators and 90 aliases in `config/search.php`. To run a rule "on a new transaction", the engine adds a `journal_id:<id>` operator so the search returns only that transaction. A few operators (attachments, tags, meta-dates, account balances) are filtered in PHP after the SQL query.
2. **Strict vs non-strict.** In a strict rule all triggers must match: they are ANDed into one search. A non-strict rule runs one search per trigger and unions the results (OR). Negation is a `-` prefix on the trigger type, e.g. `-description_contains`.
3. **There are three `stop_processing` flags in the engine**: on the trigger (non-strict only), the rule (only inside a group) and the action. The `rule_groups.stop_processing` column also exists, but the engine never reads it.
4. **Rules fire from domain events.** `CreatedSingleTransactionGroup` and `UpdatedSingleTransactionGroup` are handled by listeners in `app/Listeners/Model/TransactionGroup/`. Each rule carries a `user_action` pseudo-trigger with the value `store-journal`, `update-journal` or `manual-activation`, which says when it runs. Rule actions emit update events with `applyRules=false`, so rules cannot trigger themselves recursively.
5. **Existing transactions are reprocessed synchronously**, with no queued job, through the web UI, the API (`POST /api/v1/rules/{id}/trigger`, `/rule-groups/{id}/trigger`) or the CLI command `firefly-iii:apply-rules`. In each case the engine adds `date_after`, `date_before` and `account_id` operators.
6. **Recurring transactions** are a header (`recurrences`), one or more schedules (`recurrences_repetitions`: daily / weekly / ndom / monthly / yearly + skip + weekend policy) and one or more transaction templates (`recurrences_transactions` + `rt_meta`). The job `app/Jobs/CreateRecurringTransactions.php` creates a transaction **only when an occurrence falls exactly on the run date**. It does not catch up on missed days. Four overlapping checks prevent duplicates (details in §4.4).
7. **Bills are no longer matched by their own fields.** The legacy `match` and `automatch` columns are now set to `MIGRATED_TO_RULES`. A bill is linked to transactions by an ordinary rule with a `link_to_bill` action. Due dates are computed on the fly from `date + repeat_freq + skip` (`app/Support/Models/BillDateCalculator.php`), and "paid" means "a journal with `bill_id` exists in the period".
8. **Cron** is one Artisan command (`firefly-iii:cron`) or the HTTP endpoint `GET /api/v1/cron/{cliToken}`. Both run the cronjob classes in `app/Support/Cronjobs/`: recurring, auto-budget, bill warnings, exchange rates, webhooks and the update check. Each job is throttled per user by a last-run Unix timestamp stored in the `configuration` table (`last_rt_job_{userId}` etc., 12 h window; 10 min for webhooks; 1 week for the update check).

**Main lesson for our Finance Module:** a single predicate language shared by search, rules, bill matching and reporting is very valuable. Firefly's scheduler, though, is a "fire on today only" design with no catch-up and no ledger of runs. For business automation (recurring invoices, approvals) we should use an occurrence ledger with idempotency keys, and an explicit evaluation pipeline that can say *why* a rule matched.

---

## 2. Rules engine

### 2.1 Data model

Tables come from `database/migrations/2016_06_16_000002_create_main_tables.php`, later extended (`strict` in `2018_04_07_210913_changes_for_v473.php`, `rule_groups.stop_processing` in `2019_03_22_183214_changes_for_v480.php`, `user_group_id` in the user-group migrations).

| Table / Model | Key columns | Notes |
|---|---|---|
| `rule_groups` / `app/Models/RuleGroup.php` | `user_id`, `user_group_id`, `title`, `description`, `order`, `active`, `stop_processing` | Soft-deletes. Has many `rules`. **Observation:** `stop_processing` is fillable and cast, but `SearchRuleEngine` never reads it. |
| `rules` / `app/Models/Rule.php` | `rule_group_id` (FK cascade), `title`, `description`, `order`, `active`, `stop_processing`, `strict` (default `true`), `user_id`, `user_group_id` | Soft-deletes. Has many `ruleTriggers` and `ruleActions`. |
| `rule_triggers` / `app/Models/RuleTrigger.php` | `rule_id` (FK cascade), `trigger_type` (varchar 50), `trigger_value` (varchar 255), `order`, `active`, `stop_processing` | `trigger_type` is a search operator, optionally prefixed with `-` for negation. |
| `rule_actions` / `app/Models/RuleAction.php` | `rule_id` (FK cascade), `action_type` (varchar 50), `action_value` (varchar 255), `order`, `active`, `stop_processing` | `RuleAction::getValue($journal)` evaluates the expression language (§2.7). |

**When-to-fire pseudo-trigger.** A rule's "when" is stored as an ordinary trigger row: `trigger_type='user_action'`, `trigger_value ∈ {store-journal, update-journal, manual-activation}`. The value is validated in `app/Api/V1/Requests/Models/Rule/StoreRequest.php` and `app/Http/Requests/RuleFormRequest.php` and written by `RuleRepository::setRuleTrigger()` (`app/Repositories/Rule/RuleRepository.php`). During a search, `OperatorQuerySearch::updateCollector()` ignores `user_action` (returns `false`), and non-strict evaluation skips it outright.

### 2.2 Code layout (`app/TransactionRules`)

| Path | Role |
|---|---|
| `Engine/RuleEngineInterface.php`, `Engine/SearchRuleEngine.php` | The only engine implementation (bound in `app/Providers/FireflyServiceProvider.php`). API: `setUser`, `setRules`, `setRuleGroups`, `addOperator`, `removeOperator`, `setRefreshTriggers`, `find()` (dry run), `fire()` (execute), `getResults()`. |
| `Engine/CustomExpressionLanguage.php` | Subclass of Symfony `ExpressionLanguage` with a whitelist of PHP functions. |
| `Expressions/ActionExpression.php`, `Expressions/ActionExpressionLanguageProvider.php` | Expression parsing, linting and evaluation for action values. |
| `Factory/ActionFactory.php` | Maps `action_type` to a class through `config('firefly.rule-actions')` (via `app/Support/Domain.php::getRuleActions()`). Throws `FireflyException` for unknown types. |
| `Actions/*.php` (31 classes) | Each implements `ActionInterface::actOnArray(array $journal): bool`. The return value means "I changed something". |
| `Traits/RefreshNotesTrait.php` | Helper for note-mutating actions. |

### 2.3 Turning triggers into search queries

Triggers are compiled into a query and run, not evaluated one by one in PHP:

- **Strict** (`findStrictRule`): every active trigger becomes `type:"value"`. If `config("search.operators.$type.needs_context")` is `false`, the value becomes `true`, as with `has_any_category:true`. A leading `-` is stripped only to look up `needs_context`. "Local" operators added with `addOperator()` are appended, e.g. `journal_id`, `date_after`, `account_id`. Every term goes into one `OperatorQuerySearch` instance, so the terms are **ANDed**. The search runs with `setLimit(31_337)` and page 1.
- **Non-strict** (`findNonStrictRule`): **one search per trigger**, each with the local operators added, then `merge()` and a unique-by-group-and-journal-ids pass. This gives OR semantics. If a trigger has `stop_processing=true` and found results, the remaining triggers are skipped.
- **Date anchoring:** if the search has exactly one `journal_id` plus a date trigger, `setDateFromJournalTrigger()` sets the search date to the journal's own date (`hasSpecificJournalTrigger`). **Observation:** `OperatorQuerySearch::setDate()` stores the value, but no other code in that file reads `$this->date`. Relative keywords (`today`, `start of this month`, `-1m` …) in `app/Support/ParseDateString.php` are resolved against `today()`.

`OperatorQuerySearch::parseQuery()` (`app/Support/Search/OperatorQuerySearch.php`) parses the query with `QueryParserInterface` (`app/Support/Search/QueryParser/*`: field nodes, string nodes, groups and prohibited `-` flags), then applies a ~1,700-line `switch` in `updateCollector()`. Each operator and its negation calls the `GroupCollector`:

| Operator family | How it is executed |
|---|---|
| `description_contains` | Collected as "words" → `collector->setSearchWords()` (SQL LIKE). `-description_contains` → `excludeSearchWords()` |
| `notes_contains` | `MetaCollection::notesContain()` → `whereLike('notes.text', …)` |
| `amount_more/less/is` | `collector->amountMore()` etc. after `Steam::positive()` normalisation |
| `journal_id` | `collector->setJournalIds()` (this is how a rule is scoped to one transaction) |
| `category_is`, `budget_is`, `bill_is` | Repository lookup by name, then a collector filter |
| `date_on/before/after` and meta dates | `parseDateRange()` with ranges such as `2024-xx-01`, then `setExactDateParams()` etc. |
| `exists` / `-exists` | Matches everything / `findNothing()` |
| `source_balance_*`, `destination_balance_*` | `AccountCollection::accountBalanceIs()`: a PHP post-filter; the code logs "GroupCollector will be SLOW" |

**SQL vs PHP post-filtering.** Most operators become SQL. A subset adds closures to `GroupCollector::$postFilters`, which run after the SQL fetch: attachment name and notes operators, tag sets (`setTags`, `setAllTags`, `setWithoutSpecificTags`), meta-date day/month/year operators and account-balance operators (all in `app/Helpers/Collector/Extensions/*.php`). When post-filters exist, pagination is done in PHP (`GroupCollector.php` around lines 446–467).

### 2.4 Trigger vocabulary (from `config/search.php`)

`app/Support/Domain.php::getRuleTriggers()` returns `array_keys(config('search.operators'))`. The UI trigger picker (`app/Http/Controllers/Json/RuleController.php::trigger`) lists every non-alias operator except `user_action`. Any trigger can be negated with `-`.

| Family | Root operators (non-alias) |
|---|---|
| Meta / control | `user_action`, `exists`, `reconciled`, `id`, `journal_id`, `recurrence_id`, `transaction_type` |
| Description | `description_is`, `_contains`, `_starts`, `_ends` |
| Notes | `notes_is`, `_contains`, `_starts`, `_ends`, `any_notes`, `no_notes` |
| Accounts (source / destination / either) | `{source_,destination_,}account_{is,contains,starts,ends}`, `{…}account_nr_{is,contains,starts,ends}`, `account_id`, `source_account_id`, `destination_account_id`, `source_is_cash`, `destination_is_cash`, `account_is_cash` |
| Category / budget / bill / tag | `category_{is,contains,starts,ends}`, `budget_…`, `bill_…`, `tag_is`, `tag_is_not`, `tag_{contains,starts,ends}`, `has_any_*`, `has_no_*` (category, budget, bill, tag) |
| References | `external_id_*`, `internal_reference_*`, `external_url_*`, `any_external_url`, `no_external_url`, `any_external_id`, `no_external_id`, `sepa_ct_is` |
| Currency & amount | `currency_is`, `foreign_currency_is`, `has_foreign_amount`, `amount_{is,less,more}`, `foreign_amount_{is,less,more}` |
| Dates | `date_{on,before,after}`, and the same for `interest_date`, `book_date`, `process_date`, `due_date`, `payment_date`, `invoice_date`, `created_at`, `updated_at` |
| Attachments | `has_attachments`, `has_no_attachments`, `attachment_name_{is,contains,starts,ends}`, `attachment_notes_{are,contains,starts,ends}` |
| Balances (slow) | `source_balance_{gte,gt,lte,lt,is}`, `destination_balance_{gte,gt,lte,lt,is}` |

There are 145 root operators (`'alias' => false`) and 90 aliases, e.g. `from` → `source_account_contains`, `tag` → `tag_is`, `notes` → `notes_contains`. Each operator has a `needs_context` flag that says whether it takes a value.

### 2.5 Action vocabulary (`config/firefly.php` → `'rule-actions'`)

| Active action key | Class | Takes value? (`context-rule-actions`) |
|---|---|---|
| `set_category` / `clear_category` | `SetCategory`, `ClearCategory` | yes / no |
| `set_budget` / `clear_budget` | `SetBudget`, `ClearBudget` | yes / no |
| `add_tag` / `remove_tag` / `remove_all_tags` | `AddTag`, `RemoveTag`, `RemoveAllTags` | yes / yes / no |
| `set_description` | `SetDescription` | yes |
| `set_source_account` / `set_destination_account` | `SetSourceAccount`, `SetDestinationAccount` | yes |
| `set_source_to_cash` / `set_destination_to_cash` | `SetSourceToCashAccount`, `SetDestinationToCashAccount` | no |
| `set_notes` / `clear_notes` | `SetNotes`, `ClearNotes` | yes / no |
| `link_to_bill` | `LinkToBill` | yes (bill **name**) |
| `convert_withdrawal` / `convert_deposit` / `convert_transfer` | `ConvertTo*` | value used for counter-account |
| `switch_accounts` | `SwitchAccounts` | no |
| `update_piggy` | `UpdatePiggyBank` | yes (piggy-bank name) |
| `delete_transaction` | `DeleteTransaction` | no |
| `set_amount` | `SetAmount` | yes |

That is 22 active actions. These are commented out of the map: `append_description`, `prepend_description`, `append_notes`, `prepend_notes`, `append_descr_to_notes`, `append_notes_to_descr`, `move_descr_to_notes`, `move_notes_to_descr`, `set_foreign_amount` and `set_foreign_currency`. The command `app/Console/Commands/Upgrade/UpgradesRuleActions.php` rewrites the obsolete append/prepend/move actions into `set_description`/`set_notes` with expressions. For example, `append_description X` becomes `set_description` with value `=description~"X"`. In other words, the expression language replaced a family of narrow actions.

Actions refer to bills, piggy banks, budgets and categories **by name**. Renaming is handled by listeners: `app/Listeners/Model/Bill/UpdatesRulesForChangedBill.php` rewrites `bill_*` triggers and `link_to_bill` values, and `app/Listeners/Model/PiggyBank/UpdatesRulesForChangedPiggyBankName.php` rewrites `update_piggy` values.

When an action cannot be applied (tag already present, piggy not found, bill already linked, …), it fires `RuleActionFailedOnArray` (or `RuleActionFailedOnObject`). There are about 80 `event(new RuleActionFailed…)` lines in `app/`, a few of them commented out. `app/Listeners/Model/Rule/NotifiesUserAboutFailedRuleAction.php` turns these into a user notification, unless the preference `notification_rule_action_failures` is off.

### 2.6 Execution semantics and `stop_processing`

From `SearchRuleEngine::fire()`, `fireGroup()`, `fireRule()` and `processRuleAction()`:

| Level | Behaviour |
|---|---|
| Rule group | Groups run in the order given. Rules inside a group run by `rules.order`, active only. **Group `stop_processing` is not consulted.** |
| Rule `stop_processing` | Honoured **only when firing groups**. If the rule *matched at least one transaction* (`collection->count() > 0`, whether or not any action changed anything), the rest of that group is skipped. When rules are passed directly with `setRules()`, the flag is only logged. |
| Trigger `stop_processing` | Non-strict rules only: once this trigger has results, later triggers are not searched. |
| Action `stop_processing` | Remaining actions for that journal are skipped **only if this action reported a change** (`actOnArray()` returned `true`). |
| Inactive rows | Inactive rules, triggers and actions are skipped. |
| Post-action event | After each rule, the engine fires `UpdatedSingleTransactionGroup` with `applyRules=false` and `fireWebhooks=false`. Running balances and statistics are recomputed, but rules do not cascade. |

Actions run per **journal** (split), on the array form of the transaction, with notes loaded into it (`addNotes`). The engine counts changed journals in `$resultCount`.

### 2.7 Expression language

Action values can be computed expressions. This depends on the admin setting `enable_expression_engine`: it lives in the `configuration` table, defaults to `false`, and is toggled in `app/Http/Controllers/Admin/ConfigurationController.php`. There is also a feature flag `feature_flags.expression_engine` in `config/firefly.php`.

- An `action_value` starting with `=` (and longer than one character) is an expression. A value starting with `\=` is a literal `=` string (`RuleAction::getValue`).
- Expressions use Symfony ExpressionLanguage (`CustomExpressionLanguage`). The allowed functions are `min`, `max`, `substr`, `strlen`, `strpos`, `strtolower`, `strtoupper`, `ucfirst` and `ucwords`. `registerFunctions()` is overridden without calling the parent, so Symfony's default functions are not registered.
- Variables are whitelisted in `ActionExpression::$NAMES` and enforced by linting: `description`, `amount`, `date`, `notes`, `tags`, `category_name`, `budget_name`, source and destination account name/IBAN/type/id, currency and foreign-currency fields, `transaction_type_type`, `transaction_group_title`, the meta dates (`interest_date` … `due_date`), and `created_at`/`updated_at`.
- Values are validated at save time (`app/Rules/IsValidActionExpression.php`, `app/Validation/FireflyValidator.php`). At runtime, a `SyntaxError` falls back to the raw string and is logged.
- Example: `set_description` with `=description~" ("~source_account_name~")"`.
- **Observation:** `FireflyServiceProvider` registers `ActionExpressionLanguageProvider`, whose `constant`/`constant2` are stubs that just lowercase, on a singleton bound to `ExpressionLanguage`. `ActionExpression` resolves `CustomExpressionLanguage::class` directly, so it is unclear whether those stubs are active on the action path.

### 2.8 When rules fire

Listeners are auto-discovered from `app/Listeners` (`bootstrap/app.php`, `withEvents(discover: …)`).

| Event | Listener | Rule filter |
|---|---|---|
| `CreatedSingleTransactionGroup`, `UserRequestedBatchProcessing` | `app/Listeners/Model/TransactionGroup/ProcessesNewTransactionGroup.php` (`ShouldQueue`; the queue defaults to `sync` via `QUEUE_CONNECTION`) | `store-journal` |
| `UpdatedSingleTransactionGroup` | `ProcessesUpdatedTransactionGroup.php` (synchronous) | `update-journal` |

Shared logic lives in `SupportsGroupProcessingTrait::processRules()`:
1. `RuleGroupRepository::getRuleGroupsWithRules($type)` loads active groups, eager-loads active rules ordered by `order`, and keeps only rules whose `user_action` trigger equals `$type`.
2. For **each journal id**: `removeOperator('journal_id')`, then `addOperator(['type'=>'journal_id','value'=>$id])`, then `fire()`. Cost is roughly *journals × matching rules × (1 search for strict, N searches for non-strict)*.

**Event flags** (`app/Events/Model/TransactionGroup/TransactionGroupEventFlags.php`): `applyRules`, `fireWebhooks`, `batchSubmission`, `recalculateCredit`, `unifyOnly`. API and web callers can send `apply_rules=false` (`TransactionGroupRepository::store()` reads `$data['apply_rules'] ?? true`).

**Batch mode.** Bulk imports can submit with `batch_submission=true`. The journal is then stored with `completed=false` (`app/Factory/TransactionJournalFactory.php`), and the new-group listener does nothing, provided the admin setting `enable_batch_processing` is on. A later `POST /api/v1/batch/finish` (`app/Api/V1/Controllers/System/BatchController.php`) fires `UserRequestedBatchProcessing`. The listener then processes all uncompleted journals (`JournalRepository::getAllUncompletedJournals()`) and marks them `completed=true`. The 2016 `transaction_journals.completed` column is reused as a "post-processing pending" marker.

### 2.9 Applying rules to existing transactions

All paths are synchronous. They use `setRules()` or `setRuleGroups()` plus scoping operators:

| Entry point | File | Scoping |
|---|---|---|
| CLI `firefly-iii:apply-rules --user --token --accounts --rule_groups --rules --all_rules --start_date --end_date` | `app/Console/Commands/Tools/ApplyRules.php` | `account_id`, `date_after`, `date_before` |
| Web "apply rule / rule group" | `app/Http/Controllers/Rule/SelectController.php`, `app/Http/Controllers/RuleGroup/ExecutionController.php` | same |
| API test (dry run, `find()`) | `GET /api/v1/rules/{id}/test`, `GET /api/v1/rule-groups/{id}/test` | start, end, accounts |
| API execute | `POST /api/v1/rules/{id}/trigger`, `POST /api/v1/rule-groups/{id}/trigger` (`app/Api/V1/Controllers/Models/Rule*/TriggerController.php`) | same |
| Unsaved-rule preview | `SelectController::testTriggers()` builds in-memory `RuleTrigger` objects, calls `setRefreshTriggers(false)`, then `find()`, and returns up to 20 results | — |
| Bill "rescan" | `app/Http/Controllers/Bill/ShowController.php`: `unlinkAll($bill)`, then fires every rule that has `link_to_bill = bill name` | none (all history) |

### 2.10 Rule evaluation flow

```mermaid
flowchart TD
    A[Transaction group stored / updated] --> B{Event flags.applyRules?}
    B -- no --> Z[skip rules; recalc balances, webhooks]
    B -- yes --> C[Listener: ProcessesNew/UpdatedTransactionGroup]
    C --> D["RuleGroupRepository::getRuleGroupsWithRules(store-journal | update-journal)<br/>active groups → active rules with matching user_action"]
    D --> E[For each journal id: addOperator journal_id=ID]
    E --> F[SearchRuleEngine::fire → for each group in order]
    F --> G[for each rule in group order]
    G --> H{rule.strict?}
    H -- yes --> I["Build ONE query: all triggers ANDed + journal_id<br/>OperatorQuerySearch → GroupCollector (SQL + post-filters)"]
    H -- no --> J["One query PER trigger (+ journal_id), union results<br/>trigger.stop_processing & hits → stop scanning triggers"]
    I --> K{matches > 0?}
    J --> K
    K -- no --> G
    K -- yes --> L["For each journal in result: run active actions in order<br/>ActionFactory → Action::actOnArray(journal)<br/>value may be '=expression'"]
    L --> M{action.stop_processing AND action changed something?}
    M -- yes --> N[skip remaining actions for this journal]
    M -- no --> L
    N --> O["Fire UpdatedSingleTransactionGroup(applyRules=false, fireWebhooks=false)"]
    L --> O
    O --> P{rule.stop_processing?}
    P -- yes --> Q[stop this group; continue with next group]
    P -- no --> G
    L -. failure .-> R[RuleActionFailedOnArray → user notification]
```

---

## 3. Recurring transactions

### 3.1 Schema (`database/migrations/2018_06_08_200526_changes_for_v475.php`, plus `_tz` columns in `2024_11_05_062108_add_date_tz_columns.php`)

| Table / Model | Columns | Purpose |
|---|---|---|
| `recurrences` / `app/Models/Recurrence.php` | `user_id`, `user_group_id`, `transaction_type_id`, `title`, `description`, `first_date`, `repeat_until` (nullable), `latest_date` (nullable), `repetitions` (0 = unlimited), `apply_rules`, `active`, `*_tz` | Header and lifecycle. `latest_date` = last date on which it fired. |
| `recurrences_repetitions` / `RecurrenceRepetition.php` | `repetition_type`, `repetition_moment` (varchar 50), `repetition_skip`, `weekend` | One or more schedules per recurrence. |
| `recurrences_transactions` / `RecurrenceTransaction.php` | `transaction_currency_id`, `foreign_currency_id`, `source_id`, `destination_id`, `amount`, `foreign_amount`, `description` (+ a per-line `transaction_type`) | The template. Several rows make a split transaction. |
| `rt_meta` / `RecurrenceTransactionMeta.php` | `rt_id`, `name`, `value` | Per-line metadata: `budget_id`, `category_id`/`category_name`, `tags` (JSON), `piggy_bank_id`, `bill_id` (`app/Services/Internal/Support/RecurringTransactionTrait.php`). |
| `recurrences_meta` / `RecurrenceMeta.php` | `recurrence_id`, `name`, `value` | Legacy header meta. `app/Console/Commands/Upgrade/UpgradesRecurrenceMetaData.php` moves its rows to `rt_meta` on the first transaction. |

### 3.2 Repetition types (validated in `app/Validation/RecurrenceValidation.php`, API `StoreRequest`: `type in:daily,weekly,ndom,monthly,yearly`, `skip 0–31`, `weekend 1–4`)

| `repetition_type` | `repetition_moment` | Calculation (`app/Support/Repositories/Recurring/CalculateRangeOccurrences.php`) |
|---|---|---|
| `daily` | (unused) | Every day. Emit when `attempt % (skip+1) == 0`. |
| `weekly` | ISO weekday `1`–`7` | Align to the next given weekday, then step one week at a time. |
| `monthly` | Day of month `1`–`31` | Clamped with `min(day, daysInMonth)`, so "31" becomes Feb 28/29. |
| `ndom` | `"n,weekday"`, e.g. `2,4` = 2nd Thursday | Built via Carbon's `"second Thursday of <Month> <Year>"`. `n` ranges over 1–5. |
| `yearly` | `Y-m-d` date | Same month and day each year. **Observation:** the loop is capped at 10 iterations (`$count < 10`). |

**Skip** means "every (skip+1)th" occurrence: `skip=1` on monthly is every two months. **Weekend handling** (`app/Enums/RecurrenceRepetitionWeekend.php`, `FiltersWeekends.php`): `1` do nothing, `2` drop weekend occurrences, `3` move to the preceding Friday, `4` move to the following Monday. Results are de-duplicated afterwards. A recurrence fires when *any* of its repetitions hits. The repository also provides `getXOccurrences` and `getXOccurrencesSince` for "next N dates" previews in the UI and API.

Validation (`validateRecurringConfig`) requires either `nr_of_repetitions` or `repeat_until`, and rejects having both.

### 3.3 The job: `app/Jobs/CreateRecurringTransactions.php`

1. Load all recurrences of the user (`RecurringRepository::get()`), unless a set was injected with `setRecurrences()`, as in a manual trigger.
2. **Filter** (`validRecurrence`): it must be active; total created journals must be under `repetitions` (if non-zero); `repeat_until` must not have passed; `first_date` or `latest_date` must not be in the future; and it must not have fired today (`latest_date == date`). `force=true` bypasses the count and fired-today checks.
3. For each repetition: compute occurrences from `first_date` to **run date + 2 days**. The extra two days let a Saturday/Sunday occurrence moved back to Friday be seen on Friday.
4. For each occurrence: **process it only if `occurrence == run date`**. Then the duplicate guards run (§4.4), and the job builds a transaction-group array from the templates. That array includes `recurrence_id`, `recurrence_total`, `recurrence_count`, `recurrence_date`, auto-notes ("created from recurrence …"), tags, budget, category, piggy bank and bill. It is stored through `TransactionGroupRepository::store()`. The group title is the recurrence title only for split (multi-line) recurrences.
5. `setLatestDate($recurrence, $date)`.
6. Fire `TransactionGroupsRequestedReporting`. `MailsNewTransactionsReport` emails a summary if the preference `notification_transaction_creation` is on.

Because creation goes through the normal store path, `CreatedSingleTransactionGroup` fires and **`store-journal` rules run** on generated transactions. **Observation:** the job never passes the recurrence's `apply_rules` flag into the store array. `TransactionGroupRepository::store()` then defaults `applyRules` to `true`, so this snapshot appears to apply rules even when `apply_rules=false`.

**Manual trigger:** `POST /api/v1/recurrences/{id}/trigger?date=…` (`app/Api/V1/Controllers/Models/Recurrence/TriggerController.php`, plus a web equivalent) runs the job for that one recurrence on the given date. It then calls `markGroupsAsNow()`, which re-dates the created journals to *now*, and restores the previous `latest_date`.

### 3.4 How duplicates are avoided

| Guard | Where | Mechanism |
|---|---|---|
| Cron throttle | `RecurringCronjob` | `configuration.last_rt_job_{userId}`. The job is skipped if it last ran ≤ 43,200 s ago, unless forced *and* the user is an `owner`. |
| Fired-today | `CreateRecurringTransactions::hasFiredToday` | `recurrences.latest_date == run date` |
| Same-day count | `RecurringRepository::getJournalCount($rec, $date, $date)` | Counts non-deleted journals with `journal_meta.recurrence_id = id` on that date |
| Occurrence key | `RecurringRepository::createdPreviously` | Searches `journal_meta` for `recurrence_date == occurrence date` among the recurrence's journals. This is a soft idempotency key; it survives date edits of the journal. |
| Cap | `validRecurrence` | `getJournalCount(all) >= repetitions` |

These guards stop double creation, but **nothing back-fills a missed day**. If cron does not run on the 1st, the monthly occurrence for the 1st is never created; the only remedies are a manual trigger or `firefly-iii:cron --date=YYYY-MM-DD`. There is also no unique DB constraint. All guards are application-level reads followed by a write, so two concurrent runs could race.

### 3.5 Recurring-transaction generation flow

```mermaid
flowchart TD
    A["Trigger: firefly-iii:cron / GET /api/v1/cron/{token} / manual trigger"] --> B[RecurringCronjob::fire per user]
    B --> C{"now - last_rt_job_{user} ≤ 12h?"}
    C -- yes, not forced --> X[skip user]
    C -- no / forced owner --> D["new CreateRecurringTransactions(date)->handle()"]
    D --> E[load user's recurrences]
    E --> F{"validRecurrence?<br/>active, under repetitions cap,<br/>repeat_until not passed, started,<br/>latest_date ≠ today"}
    F -- no --> E
    F -- yes --> G[for each RecurrenceRepetition]
    G --> H["getOccurrencesInRange(first_date → date+2d)<br/>daily/weekly/monthly/ndom/yearly, skip, weekend policy"]
    H --> I{occurrence == run date?}
    I -- no --> G
    I -- yes --> J{"journal already exists today<br/>OR journal_meta.recurrence_date == date?"}
    J -- yes, not forced --> G
    J -- no --> K["Build group from recurrences_transactions + rt_meta<br/>(+ recurrence_id/total/count/date meta)"]
    K --> L["TransactionGroupRepository::store → CreatedSingleTransactionGroup<br/>→ store-journal rules, webhooks, balances"]
    L --> M[setLatestDate(recurrence, date)]
    M --> G
    G --> N["TransactionGroupsRequestedReporting → optional email"]
    N --> O["AppConfiguration last_rt_job_{user} = date (U)"]
```

---

## 4. Bills / subscriptions

### 4.1 Model (`app/Models/Bill.php`; columns from main tables, `v473`, `v530a`, `v540`, tz and native-amount migrations)

| Column | Meaning |
|---|---|
| `name`, `amount_min`, `amount_max`, `transaction_currency_id`, `native_amount_min/max` | Expected amount range and currency (plus a primary-currency copy) |
| `date` (+`_tz`) | Anchor date of the first expected payment |
| `repeat_freq` | `config('firefly.bill_periods')` lists `daily, weekly, monthly, quarterly, half-year, yearly`. The API `StoreRequest` accepts `weekly, monthly, quarterly, half-year, yearly`. |
| `skip` | Skip N periods (0–31): "every (skip+1) periods" |
| `end_date`, `extension_date` (+`_tz`) | Contract end / renewal-notice dates, used for warnings |
| `active`, `order`, object groups (morph) | Housekeeping |
| `match`, `automatch` | **Legacy.** `BillFactory` writes `match='MIGRATED_TO_RULES'`, `automatch=true` |

`transaction_journals.bill_id` (FK `set null`) is the link. `BillRepository::correctTransfers()` clears `bill_id` on any non-withdrawal.

### 4.2 Matching transactions to bills = rules

- The upgrade `app/Console/Commands/Upgrade/UpgradesBillsToRules.php` converted each old bill into a `store-journal` rule: `description_contains:<match words>` plus either `amount_exactly` or the pair `amount_less`/`amount_more`, with a `link_to_bill` action.
- In the UI, "create rule from bill" (`app/Http/Controllers/Rule/CreateController.php::createFromBill`) pre-fills a **strict** rule with triggers and actions derived from the bill.
- `LinkToBill::actOnArray()` only links **withdrawals**. If the journal is already linked to that bill, it fails and fires `RuleActionFailedOnArray`. Otherwise it writes `bill_id` directly through the query builder and logs an audit entry (`TransactionGroupRequestsAuditLogEntry`).
- `BillRepository::getRulesForBill()` finds rules by `rule_actions.action_type='link_to_bill' AND action_value = bill.name`. Bills and rules are coupled **by name**, which is why the rename listener exists (§2.5).

### 4.3 Expected dates & paid status

- `app/Support/Models/BillDateCalculator.php::getPayDates($start, $end, $billStart, $period, $skip, $lastPaid)` walks forward with `Navigation::diffInPeriods` and `Navigation::addPeriod(period, skip)`. It returns dates inside `[start, end]` and after `lastPaid`. If no date falls in the window, it returns the next one after it. It corrects month-end anchors (bill on the 30th/31st in February, issue #8401) and caps the loop at 31 iterations.
- `app/Support/JsonApi/Enrichments/SubscriptionEnrichment.php` combines:
  - **paid_dates**: journals with `bill_id` in the window (positive leg), with currency conversion.
  - **pay_dates**: the result of `getPayDates`, using the last paid date.
  - It also derives next expected match and its difference.
- `BillRepository::nextExpectedMatch()` and `sumUnpaidInRange()` compute the expected-but-unpaid amount as `(#pay dates − #paid journals) × avg(amount_min, amount_max)`.

### 4.4 Warnings & notifications (`app/Jobs/WarnAboutBills.php`, run by `BillWarningCronjob`)

| Warning | Condition | Event → Listener | Preference / dedupe |
|---|---|---|---|
| **Overdue** | In the current `repeat_freq` period, `count(pay_dates) − count(paid_dates) > 0` and the earliest pay date is **≥ 6 days** before the run date. **Observation:** the code comment says "48hrs", the code uses 6 and is marked `FIXME hard coded`. | `SubscriptionsAreOverdueForPayment` → `app/Listeners/Model/Subscription/NotifiesAboutOverdueSubscriptions.php` → `SubscriptionsOverdueReminder` | `notification_bill_reminder`. Deduplicated with a per-user preference key `bill_overdue_{billId}_{sha256(pay_dates)[0..10]}`, so each set of overdue dates alerts only once. |
| **End / extension** | `end_date` or `extension_date` is exactly **90, 30, 14, 7 or 0** days away (`config('firefly.bill_reminder_periods')`) | `SubscriptionNeedsExtensionOrRenewal` → `NotifiesAboutExtensionOrRenewal.php` → `BillReminder` | `notification_bill_reminder`. Deduplication relies on the exact-day match plus the 12 h cron throttle. |

---

## 5. Auto-budgets & piggy-bank automation (brief)

**AutoBudget** (`auto_budgets`: `budget_id`, `transaction_currency_id`, `auto_budget_type`, `amount`, `native_amount`, `period`). Types are in `app/Enums/AutoBudgetType.php`: `1 RESET`, `2 ROLLOVER`, `3 ADJUSTED`. The job `app/Jobs/CreateAutoBudgetLimits.php` runs per user:

- It acts only on a **"magic day"** (`isMagicDay`): every day for `daily`, Monday for `weekly`, the 1st for `monthly`, `01-01/04-01/07-01/10-01` for `quarterly`, `01-01/07-01` for `half_year`, and `01-01` for `yearly`. It does nothing if a budget limit already exists for the period, if the budget is inactive, or if the budget was deleted (in which case it deletes the auto-budget).
- RESET creates a limit equal to `amount`. ROLLOVER adds the previous period's leftover when positive. ADJUSTED adds `amount` plus the previous limit plus the previous period's spending (a negative number), with a floor of `1` if overspending exceeds even that.
- As with recurring transactions, a missed magic day means no limit for that period.

**Piggy banks** have no scheduler. Automation happens through the `update_piggy` rule action (`app/TransactionRules/Actions/UpdatePiggyBank.php`). It adds or removes money depending on whether the piggy bank's linked accounts are the source or destination, and refuses if a piggy event already exists for the journal. A recurrence template line can also carry `piggy_bank_id` in `rt_meta`. `CreatesPiggyBankEventForChangedAmount` records events when amounts change.

---

## 6. Cron architecture

### 6.1 Triggers

| Trigger | File | Notes |
|---|---|---|
| CLI `php artisan firefly-iii:cron [--force] [--date=YYYY-MM-DD] [--check-version] [--download-cer] [--create-recurring] [--create-auto-budgets] [--send-subscription-warnings] [--send-webhook-messages]` | `app/Console/Commands/Tools/Cron.php` | Runs all tasks for **all users** unless specific flags are given. Requires an `owner`-role user to exist. Exchange rates run only if `enable_external_rates` is on. |
| HTTP `GET /api/v1/cron/{cliToken}?force=&date=` | `routes/api.php`, `app/Api/V1/Controllers/System/CronController.php`, `app/Support/Http/Controllers/CronRunner.php` | Runs outside the `api` middleware. `cliToken` is checked by `app/Support/Binder/CLIToken.php` against each user's `access_token` preference (runs for that user) or against `STATIC_CRON_TOKEN`, which must be 32 characters (runs for all available users). Returns a JSON status per job. |
| Web route `/cron/run/{cliToken}` | `routes/web.php` | **Commented out.** |
| Laravel scheduler | — | Not used. No `Schedule::` definitions were found; an external OS cron or container must call one of the triggers above. |

### 6.2 Jobs and last-run tracking

All cronjobs extend `app/Support/Cronjobs/AbstractCronjob.php` (`date`, `force`, `users`, and the result flags `jobFired/jobSucceeded/jobErrored/message`). Each job calls its worker's `handle()` **inline**. The `ShouldQueue` jobs are used synchronously here.

| Cronjob | Worker | Last-run key (`configuration` table) | Throttle |
|---|---|---|---|
| `RecurringCronjob` | `Jobs/CreateRecurringTransactions` | `last_rt_job_{userId}` | 43,200 s (12 h) |
| `AutoBudgetCronjob` | `Jobs/CreateAutoBudgetLimits` | `last_ab_job_{userId}` | 12 h |
| `BillWarningCronjob` | `Jobs/WarnAboutBills` | `last_bw_job_{userId}` | 12 h |
| `ExchangeRatesCronjob` | `Jobs/DownloadExchangeRates` | `last_cer_job_{userId}` | 12 h |
| `WebhookCronjob` | fires `WebhookMessagesRequestSending` (`Jobs/SendWebhookMessage`) | `last_webhook_job_{userId}` | 600 s |
| `UpdateCheckCronjob` | GitHub release check | `last_update_check`, `permission_update_check` | 604,800 s (1 week) |

In every cronjob, `--force` bypasses the throttle only for users with the `owner` role. The stored value is `$this->date->format('U')`, i.e. the effective run date passed in. **Observation:** when `--date` is used for back-filling, the stored "last run" timestamp is that past date. A later normal run therefore sees a large difference and fires again.

```mermaid
flowchart LR
    OS[OS cron / container scheduler] -->|php artisan firefly-iii:cron| CLI[Cron command]
    EXT[External HTTP pinger] -->|GET /api/v1/cron/token| API[CronController + CronRunner]
    CLI --> J1[RecurringCronjob]
    CLI --> J2[AutoBudgetCronjob]
    CLI --> J3[BillWarningCronjob]
    CLI --> J4[ExchangeRatesCronjob]
    CLI --> J5[WebhookCronjob]
    CLI --> J6[UpdateCheckCronjob]
    API --> J1 & J2 & J3 & J4 & J5
    J1 & J2 & J3 & J4 & J5 --> CFG[(configuration: last_*_job_userId)]
```

---

## 7. Lessons for our Finance Module

### 7.1 What to adopt

1. **One predicate language for search, rules, matching and reports.** Firefly's best idea is that a rule trigger *is* a saved search. Users test rules by searching ("test triggers" previews up to 20 matches), bill matching is just a rule, and retroactive application is "search over a date range + actions". We should define a typed predicate DSL (field, operator, value, negate) that compiles to both SQL and an in-memory evaluator.
2. **Explicit execution moments.** `store`, `update` and `manual` map naturally to business events: *on invoice created*, *on bank line imported*, *on approval requested*, *manual run*. We should model the moment as a first-class column, not as a pseudo-trigger row.
3. **Ordered groups, ordered rules, `stop_processing`, and strict/any semantics.** These are enough for auto-categorisation, coding expense lines to GL accounts and cost centres, and tagging VAT treatment.
4. **Loop prevention.** Rule-made changes emit update events with `applyRules=false`. We should keep this, and additionally record *which rule* made each change in the audit log; Firefly does this only for some actions, such as `LinkToBill`.
5. **Batch mode with deferred post-processing.** The `completed=false` + `batch/finish` pattern fits bank-statement and CSV imports: insert thousands of lines, then run rules once.
6. **Expressions for computed values,** with a whitelisted variable set and function list, lint at save time and a literal-escape convention. This replaced eight narrow actions in Firefly. For us: `=vendor.name ~ " – " ~ invoice.number`.
7. **Per-user cron throttling and an HTTP cron endpoint** are pragmatic for self-hosted and SaaS deployments without a resident scheduler.

### 7.2 What to do differently

| Firefly behaviour | Risk for a business module | Recommendation |
|---|---|---|
| Recurring job only creates occurrences **equal to today**; missed days are lost (same for auto-budget "magic days") | A recurring invoice or accrual silently not issued | Keep an **occurrence ledger** (`schedule_id, occurrence_date, status, created_document_id`) with a **unique index**. Each run materialises every due occurrence since the last successful one (catch-up), idempotently. |
| Duplicate protection = app-level reads of `journal_meta` | Races between concurrent workers; slow JSON-string matching | DB unique constraint on `(schedule_id, occurrence_date)` plus a transactional outbox. |
| Rules link to bills, piggy banks, budgets and categories **by name** (and need rename listeners) | Broken automation after renames; ambiguous names | Reference by ID; display by name. |
| Rule `stop_processing` counts "matched" even if no action changed anything; group `stop_processing` column unused; action stop requires a change | Confusing semantics | Define and document one clear semantic per level; expose an evaluation trace ("matched trigger X, action Y changed field Z"). |
| `recurrence.apply_rules` not forwarded by the job (observed) | Settings that silently do nothing | Contract tests per automation flag. |
| N searches per journal per rule (non-strict) and post-filters for some operators | Slow on bulk imports | Compile rules to an in-memory evaluator for the single-record path; use SQL only for retroactive bulk runs. |
| Retroactive application runs synchronously in a web request | Timeouts on large ledgers | Queue it as a job with progress, a dry-run diff and undo (a change set). |
| Overdue threshold hard-coded (6 days); reminder offsets in config (`90/30/14/7/0`) | Not tenant-configurable | Per-tenant policies: grace days, reminder schedule, escalation chain. |
| No approval concept; actions apply immediately | Unacceptable for payables | Add a "require approval" action type that creates an approval task and holds posting. Route approvers by amount, vendor, cost centre or a predicate. |

### 7.3 Mapping to business automation

| Business need | Firefly analogue | Suggested design |
|---|---|---|
| **Recurring invoices / bills / journals** (rent, retainers, depreciation, accruals) | `Recurrence` + `RecurrenceRepetition` + templates | Schedule header + RRULE-like repetition (keep daily/weekly/monthly/nth-weekday/yearly, skip, weekend/holiday shift, ideally with a business calendar) + document template + occurrence ledger + "generate as draft vs auto-post" flag + preview of the next N occurrences (`getXOccurrences`). |
| **Auto-categorisation of bank lines / expenses** | `store-journal` rules with `set_category`, `set_budget`, `add_tag` | Rule groups per bank account or entity; actions set GL account, cost centre, tax code and counterparty. A "learn from manual edits" suggestion is a natural extension. |
| **Subscription / contract tracking** | `Bill` + `link_to_bill` rule + overdue and renewal warnings | Contract entity with expected amount range, cadence, renewal and notice dates. Matching rule auto-generated from the contract. Overdue → task or notification. Notice-period reminders. |
| **Approval rules** | none | Predicate DSL plus an "approval route" action. Evaluate on `submitted` events; block posting until approved. |
| **Budget roll-forward** | `AutoBudget` (reset / rollover / adjusted) | Period-open job that creates next-period budgets with a rollover policy. Make it catch-up safe. |
| **Scheduler** | `firefly-iii:cron` + `/api/v1/cron/{token}` + `configuration` timestamps | A queue-backed scheduler with a job-run table (start, end, status, counts, error) per tenant and job type; an idempotent "run since last success" design; and an HTTP trigger with a scoped token for hosted environments. |
