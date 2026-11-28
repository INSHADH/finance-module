# Firefly III — Research Index

**Source studied:** https://github.com/firefly-iii/firefly-iii, commit `e1a90bf` (v6.7.9, 14 Nov 2026)
**Purpose:** Learn how a mature open-source finance app is built, so our Finance Module can copy what works and avoid what doesn't.
**Method:** Every report was written from reading the actual source code. File paths are cited relative to the repo root, and inferences are marked as such.

---

## Reports

| # | Report | What it answers |
|---|---|---|
| 01 | [Application architecture](01-application-architecture.md) | Stack, layers, events, jobs, caching, and a full request trace |
| 02 | [Accounts & account types](02-accounts-and-account-types.md) | The 14 account types, roles, meta fields, opening balances, liabilities and reconciliation |
| 03 | [Bookkeeping — double-entry](03-bookkeeping-double-entry.md) | Group → Journal → Transaction, type matrix, splits, invariants, worked rows |
| 04 | [Ledger & balances](04-ledger-and-balances.md) | How balances are computed, running balances, recalculation, period close (none) |
| 05 | [REST API](05-rest-api.md) | Endpoints, JSON:API format, OAuth/Passport, duplicate protection, batch mode |
| 06 | [Webhooks](06-webhooks.md) | Triggers, payloads, HMAC signing, delivery and retry, SSRF, defects |
| 07 | [Rules, recurring & automation](07-rules-recurring-and-automation.md) | Rule engine, recurring transactions, bills, auto-budgets, cron |
| 08 | [Currencies & exchange rates](08-currencies-and-exchange-rates.md) | Multi-currency, foreign amounts, primary-currency conversion, bcmath |
| 09 | [Budgets, categories, tags, piggy banks](09-budgets-categories-tags-piggybanks.md) | Classification dimensions, budget limits, savings goals |
| 10 | [Reporting & insights](10-reporting-and-insights.md) | Report types, charts, insight API, net worth, export, gap analysis |
| 11 | [Users, multi-tenancy & security](11-users-multitenancy-security.md) | Users and roles, "financial administrations", MFA, SSO, notifications |
| 12 | [Audit, integrity & operations](12-audit-integrity-and-operations.md) | Audit log, about 75 maintenance commands, deletion and purge, ops |

**Suggested reading order:** 03 → 04 → 02 → 08 (the accounting core), then 01, 05/06, 07, 09/10, 11/12.

---

## The big picture in one diagram

```mermaid
flowchart LR
  subgraph Clients
    UI[Web UI<br/>Blade + Alpine]
    EXT[External tools<br/>Data Importer, scripts]
  end
  UI --> API
  EXT --> API[REST API /api/v1<br/>Passport OAuth2]
  API --> REQ[FormRequest<br/>validation]
  REQ --> REPO[Repositories]
  REPO --> FAC[Factories /<br/>Update & Destroy services]
  FAC --> DB[(MySQL / Postgres / SQLite<br/>Group → Journal → 2 legs)]
  FAC --> EVT[Domain events]
  EVT --> RULES[Rule engine]
  EVT --> BAL[Running-balance<br/>recalculation]
  EVT --> WH[Webhook messages]
  EVT --> STAT[Period-statistics<br/>cache invalidation]
  CRON[Cron: CLI or /api/v1/cron/token] --> REC[Recurring txns]
  CRON --> AB[Auto-budgets]
  CRON --> BW[Bill warnings]
  CRON --> FX[Exchange rates]
  CRON --> WH
  DB --> COLL[GroupCollector] --> REP[Reports, charts,<br/>insights, export]
```

---

## Key findings across all reports

### What Firefly III gets right (worth copying)
1. **Real double-entry underneath.** Every journal has exactly two legs: source negative, destination positive. Expenses and income are accounts too, so balances always come from postings, never from a stored "balance" number (03, 04).
2. **Money handling.** Amounts are stored as `decimal(32,12)`, passed around as strings, and calculated with bcmath at 12 decimal places. Rounding happens only at conversion and display (08).
3. **Accounting rules live in config.** The allowed source→destination account-type matrix and the type-inference grid are declarative tables in `config/firefly.php` (03).
4. **Domain events with explicit flags.** Each event carries flags such as `applyRules`, `fireWebhooks` and batch mode, so side effects are controllable and rules can't loop (01, 07).
5. **One query language for search, rules and bill matching.** About 145 operators compile to SQL, and rule triggers are simply search queries (07, 10).
6. **Batch import mode.** Rules and webhooks are deferred until `POST /batch/finish` (05, 07).
7. **Per-currency totals first.** Converted totals are an optional extra layer, never a replacement (08).
8. **Versioned data-upgrade commands** plus an integrity/correction suite that runs on every update (12).
9. **Signed webhooks** (HMAC-SHA3-256 with timestamp) and an attempt history (06).

### Where it falls short for a business finance module
| Area | Firefly III behaviour | Risk for us | Report |
|---|---|---|---|
| Transactions | **No DB transactions** anywhere in `app/`; failures are undone by hand-written cleanup | Partial writes, broken invariants | 01, 03 |
| Balance invariant | Enforced only in PHP and repaired afterwards by commands | Silent corruption | 03 |
| Chart of accounts | No codes, hierarchy, equity class or normal balance; one expense/revenue account per payee | No proper P&L or balance sheet | 02, 10 |
| Multi-currency | Cross-currency journals don't balance in one currency; no FX gain/loss; **missing rate → 1:1** | Wrong figures without any error | 08 |
| Immutability | Posted entries are editable and deletable; no period close or lock date; "reconciled" lock is weak | Fails audit | 03, 04 |
| Audit trail | Partial: deletes aren't logged, audit rows are removed with the journal, edits are attributed to the record's owner | Not compliance-grade | 12 |
| Tenancy | `user_group_id` is nullable; most queries still filter by `user_id`; role checks are inconsistent | Data-leak risk | 11 |
| Recurring and scheduled work | Exact-day only, so missed cron days are lost; no unique keys | Missed or duplicate postings | 07 |
| Webhooks | Retries only happen when another event fires; timeouts never apply (bug); private IPs allowed | Unreliable delivery, SSRF | 06 |
| API | No rate limiting, CORS `*`, no idempotency key (only an opt-in hash) | Abuse, duplicate postings | 05 |
| Reports | Cash-flow views (transfers count as expenses); no trial balance or balance sheet | Not usable as statutory reports | 10 |
| Testing | 46 test files; none cover saving transactions or balances; PHPUnit not in CI | Regressions on the money path | 01 |

---

## Recommended blueprint for our Finance Module

The lessons sections of all 12 reports point to the same design:

1. **Ledger core**
   - `journal_entry` (header) and `journal_line` (account, debit/credit or a signed amount, currency, amount, base_amount, fx_rate).
   - Enforce **Σ base_amount = 0** in one DB transaction, plus a DB-level check (a deferred constraint or trigger).
2. **Chart of accounts**
   - Hierarchical, with codes, an account class (Asset / Liability / Equity / Income / Expense) and a normal balance.
   - Keep vendors and customers (sub-ledgers) separate from GL accounts; don't auto-create a GL account per payee.
3. **Immutability**
   - Posted entries are never edited. Corrections are made by reversal.
   - Fiscal periods have open, soft-close and closed states, plus a lock date.
4. **Multi-currency**
   - Each entity has a base currency, and every line stores the rate used.
   - Post FX gain/loss, both realised and unrealised revaluation.
   - **Fail when a rate is missing.**
5. **Balances**
   - Treat the sum of postings as truth.
   - Add materialised per-period balances updated in the same transaction, and a nightly reconciliation job that alerts rather than auto-fixes.
6. **Tenancy and RBAC**
   - `company_id` NOT NULL on every table, enforced centrally (global scope or row-level security).
   - Permissions stored as data and denied by default.
   - Maker/checker approval for segregation of duties.
7. **Audit**
   - An append-only, tamper-evident audit table written in the same DB transaction, recording the real actor.
8. **Integrations**
   - Idempotency keys on every POST, rate limits and a CORS allow-list.
   - Webhooks through an outbox table, a queue worker with exponential backoff, strict timeouts, SSRF blocking and secret rotation.
9. **Automation**
   - Copy Firefly's rule-engine idea: a shared predicate language with ordered, strict or any rules.
   - Add an occurrence ledger with unique keys and catch-up for recurring postings, plus dry-run and undo for bulk rule runs.
10. **Reporting**
    - Build trial balance, P&L, balance sheet and cash flow directly from the GL.
    - Use dimensions (cost centre, department, project) as tagged line attributes, in the way Firefly uses budgets, categories and tags.
11. **Quality**
    - Test the money path (posting, balances, FX, period close) and make those tests a release gate.

---

## Notable defects found in Firefly III (FYI)
These came out of code reading and were not tested at runtime:
- `PurgeController` purges soft-deleted **Notes for all users** (`Note::query()->onlyTrashed()->forceDelete()`, no user filter). Confirmed in `app/Api/V1/Controllers/Data/PurgeController.php:95`.
- `ExchangeRateConverter` returns rate `'1'` when no rate is found. Confirmed in `app/Support/Http/Api/ExchangeRateConverter.php`.
- Webhook Guzzle timeouts are set inside `headers`, so no timeout ever applies (06).
- `PUT /v1/user-groups/{id}` has no role check (11).
- Running balances go stale on reconciliation creation and on single-split deletion through the API (04).
- The recurring-transaction job ignores the recurrence's `apply_rules` flag (07).
