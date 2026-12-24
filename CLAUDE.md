# CLAUDE.md — Aristo: Billing & GST (Web + API)

Laravel backend for a SaaS GST billing + Tally-style double-entry accounting product. Serves the SaaS admin panel, the subscriber web panel and the REST API used by the Flutter app (`akashramolia/billing_gst_app`).

## Before doing anything

1. Read `docs/AI_KNOWLEDGE.md` (index + key facts) and `docs/RULES.md`.
2. Check `docs/TASKS.md`: only work on tasks Akash has released. **Do not start development or write a plan unless Akash explicitly asks.**
3. Read the module doc(s) in `docs/modules/` for the task.

## Hard rules (summary — full list in docs/RULES.md)

- Double entry: Σ Dr = Σ Cr for every voucher. Only `PostingEngine` writes `ledger_entries` and `stock_movements`, inside the voucher's DB transaction.
- A sales invoice is the sales voucher. Never create separate billing tables that sync to accounting.
- No `float` for money, quantity or rates. Use `brick/math` and `DECIMAL` columns. API sends money as strings.
- GST: intra-state → CGST + SGST, inter-state → IGST, per-line rounding exactly as `docs/modules/09-gst-engine.md`.
- Voucher numbers unique per company + FY + type (+ series), allocated under a row lock, never reused.
- Voucher delete is Tally-style (Akash 17 Dec, T-069): only `VoucherService::delete` may delete; it removes postings/stock/bills, keeps an audit snapshot, and numbers are never reused. Cancel still exists. No delete of masters used in transactions.
- Every grid and list shows a totals row; list APIs return `meta.totals` (docs/STANDARDS.md).
- No raw text keys (`filament-forms::…`) or cut-off text on any screen. Never build form fields in code that runs at boot (panel providers, menu items): use closures (docs/RULES.md F6). `WebTextScanTest` must stay green.
- Every tenant query is scoped by `company_id`; cross-tenant access returns 404; never trust `company_id` from the request body.
- Business logic in `app/Domain` and `app/Actions` only. Web (Filament/Livewire) and API call the same Actions.
- Must run on Hostinger shared hosting: pure PHP packages, database queue + cron, no Node/Redis/supervisor at runtime.
- Never commit `.env` or secrets. Never touch the existing `aristo.org.in` site files.

## Commands (once the app exists)

```bash
composer install
php artisan migrate --seed
./vendor/bin/pint            # format
./vendor/bin/phpstan analyse # static analysis
./vendor/bin/pest            # tests (MySQL required)
```

## Definition of done for a task

- Acceptance criteria in the module doc pass; tests added (GST/posting logic needs known-answer tests; every endpoint needs a tenant-isolation test).
- Pint, Larastan and Pest green.
- `docs/TASKS.md` updated (status, progress, notes) and module doc updated if behaviour changed.
- If the API changed: `docs/modules/22-rest-api.md` updated and the app repo's `docs/API_CONTRACT.md` owner told.

## When unsure

Don't guess requirements. Add the question to the task's Notes in `docs/TASKS.md` (or the "Open decisions" table) and ask Akash.
