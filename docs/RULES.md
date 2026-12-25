# Rules — Aristo: Billing & GST

These rules are **non-negotiable**. Every human and AI contributor must follow them. If a task seems to need breaking a rule, stop and ask Akash.

## A. Process rules

1. **No development or planning without Akash's go-ahead.** Docs can be updated; code is written only for tasks Akash has released in `TASKS.md`.
2. Work on a feature branch, open a PR, never push straight to `main`.
3. Every PR updates `docs/TASKS.md` (status, progress %, notes) and any module doc whose behaviour changed.
4. One task (or a tightly related group) per PR. PR title starts with the task id, e.g. `T-041 Sales invoice create`.
5. No new Composer/npm package without noting it in `ARCHITECTURE.md` §2 and the PR description (why, licence, maintained?). Must run on Hostinger shared hosting (pure PHP, no daemons).
6. Never commit secrets: `.env`, DB passwords, API keys, SMTP passwords, keystores. `.env.example` only.
7. Never touch the existing `aristo.org.in` site files or the `akshay.aristo.org.in` WordPress site when deploying.
8. Launch date is **22 Dec 2026**. Anything not marked `P0` in TASKS waits until after launch.

## B. Accounting rules (from client spec §17, plus ours)

1. **Double entry always.** Every posted voucher creates ledger entries where **Σ Debit = Σ Credit** to the paisa. Save fails otherwise.
2. **Only `PostingEngine` writes `ledger_entries` and `stock_movements`.** No other class, seeder, controller, or Livewire component inserts/updates them directly.
3. All posting happens inside **one DB transaction** with the voucher save. Partial postings must be impossible.
4. **Billing and accounting are one system.** A sales invoice *is* a sales voucher. Never build a separate invoice table that "syncs" to accounts.
5. **Unique numbering** per company + financial year + voucher type (+ series). Numbers are allocated with a row lock (`SELECT ... FOR UPDATE` on `voucher_series`). Numbers are never reused, including after cancellation or deletion. A user may type or change a number (T-226), only through `VoucherNumberService::typed`.
6. Voucher date must be inside an **open (not locked) financial year** and an **open month** (T-227) of the company.
7. **Voucher delete only through `VoucherService::delete` (Akash 17 Dec, T-069).** It removes ledger entries, stock and bill references in one transaction, writes a full audit snapshot, and the number is never reused. Refused for a locked FY, or when notes or receipts are adjusted against it. Cancel (status `cancelled`) is still available.
8. Editing a voucher replaces its postings atomically; the old version is kept in the audit log. Editing a cancelled voucher is not allowed.
9. **Ledgers/products/groups used in transactions cannot be deleted** (can be deactivated). System groups and system ledgers cannot be deleted or renamed in a way that breaks `system_key`.
10. Balances (ledger, TB, P&L, BS, stock) are **computed from entries**, not stored as editable totals.
11. Every create/edit/cancel of a voucher and every master change is **audited** (who, when, before, after, IP).
12. Saving the same voucher twice (double click / retried API call) must not create duplicates — use an idempotency key (`client_uuid`) on create.

## C. GST rules

1. Intra-state (company state = place of supply state) → **CGST + SGST**, each = half the rate. Inter-state → **IGST** at full rate.
2. Place of supply defaults to the party's state; if the party has no state, to the company state. User may override.
3. GST rates: each company has its own list, **GST tax masters** (`gst_rates`, T-246). A new company starts with 0, 5, 12, 18, 28 and 40 (%) from `config/billing.php`. A rate outside the list is refused; an inactive one is not offered but still works where it is already used.
4. Tax is calculated **per line** on taxable value after discount, rounded to 2 decimals (half-up). For intra-state lines: CGST = round(taxable × rate/2 %), SGST = round(taxable × rate/2 %), each rounded independently (so CGST always equals SGST). Voucher totals are the sum of line values. Same method on web, API, PDF and reports.
5. Grand total rounding to the nearest rupee is optional per company (default ON) and posted to the `Round Off` ledger.
6. GSTIN must pass format + checksum validation, and its first 2 digits must match the selected state code. PAN must match GSTIN chars 3–12 when both are given.
7. HSN/SAC is required on products when company is GST registered (warning only in v1 for unregistered).
8. Reverse charge flag is stored and printed; RCM tax posting rules are a post-launch task.

## D. Money and number rules

1. **Never use PHP `float`/`double` for money, quantity, or rates.** Use `brick/math` `BigDecimal` in PHP and `DECIMAL` columns in MySQL.
2. Money 2 dp, quantity 3 dp, rate 4 dp (stored), displayed per unit decimals.
3. Rounding mode: `HALF_UP` everywhere unless a rule here says otherwise.
4. API sends/receives money and quantities as **strings**, never JSON numbers.

## E. Multi-tenant / security rules

1. Every query on tenant data is scoped by `company_id` (global scope) and the company must belong to the user's account. Never trust a `company_id` from request body.
2. A user must never see, by id guessing or otherwise, another account's data. Cross-tenant access returns **404**, not 403.
3. Admin panel routes require `is_platform_admin = true`.
4. See `SECURITY.md` for the full list.

## F. Code rules

1. Business logic lives in `app/Domain` and `app/Actions`. Controllers, Filament resources and Livewire components only validate, call an Action, and render.
2. Web and API use the **same Actions and FormRequests**. A feature is not "done" until it works on both (or the API part is listed as a separate task).
3. Every Action that changes accounting data has feature tests (see `TESTING.md`). GST and posting logic need unit tests with known-answer cases.
4. Migrations are forward-only once deployed. Never edit a migration that has run in production; add a new one.
5. Follow `STANDARDS.md`.
6. **No raw text keys and no cut-off text on any screen (Akash 24 Dec, T-218, T-228).** Nothing that runs while the app boots (panel providers, `userMenuItems`, `configureUsing`, service providers) may build form fields, call `__()` or read a label; pass a closure, e.g. `->schema(fn (): array => [...])`. Boxes must fit their longest option. `WebTextScanTest` opens every page and must stay green; never weaken it.

## G. AI-specific rules

1. Read `CLAUDE.md` and `docs/AI_KNOWLEDGE.md` first in every session.
2. Do not invent requirements. If the spec is silent or ambiguous, write the question in `TASKS.md` notes and ask.
3. Do not mark a task `Done` unless its tests pass and its acceptance criteria in the module doc are met.
4. Do not change accounting/GST rules in this file without Akash's explicit approval in the PR.
