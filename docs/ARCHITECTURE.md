# Architecture — Aristo: Billing & GST (Web + API)

> Status: **Proposed (docs only)**. Nothing here is built yet. Decisions confirmed by Akash on 15 Dec 2026 are recorded in `TASKS.md` → Decisions.

## 1. What this repository is

One Laravel application that serves three things:

| Surface | URL (proposed) | Users | Built with |
|---|---|---|---|
| SaaS Admin Panel | `https://aristo.org.in/billing/admin` | Platform owner (Akash / staff) | Filament 5 panel `admin` |
| Subscriber Web Panel ("customer panel") | `https://aristo.org.in/billing/app` | Subscribers (businesses) | Filament 5 panel `app` + custom Livewire pages |
| REST API | `https://aristo.org.in/billing/api/v1` | Flutter app (`billing_gst_app` repo) | Laravel API routes + Sanctum |
| Public landing / signup | `https://aristo.org.in/billing` | Visitors | Blade |

The Flutter mobile app lives in a separate repo (`akashramolia/billing_gst_app`) and talks **only** to the REST API. v1 of the app is **online-only** (no SQLite sync); the client spec's offline/SQLite requirement is deferred.

End clients of a subscriber (their customers/suppliers) **never log in**. They only receive PDFs / share links.

## 2. Tech stack

| Concern | Choice | Why |
|---|---|---|
| Language / framework | PHP 8.3+ / Laravel 13.x (latest stable at install time) | Runs on Hostinger shared hosting (no Node runtime needed) |
| Database | MySQL 8 / MariaDB 10.6+ (Hostinger), InnoDB, `utf8mb4` | Transactions + row locks needed for voucher numbering |
| Admin + subscriber UI | Filament 5 (Livewire 4, Alpine, Tailwind) | Fastest way to ship CRUD-heavy panels by 22 Dec; built-in multi-tenancy maps to "Company" |
| Complex screens (invoice entry, reports) | Custom Livewire components inside Filament pages | Keyboard-friendly line-item grids, live GST totals |
| API auth | Laravel Sanctum personal access tokens | Simple, mobile friendly |
| Money math | `brick/math` (BigDecimal) — **never PHP float** | Accuracy rule |
| PDF | `barryvdh/laravel-dompdf` | Pure PHP, works on shared hosting |
| Reading PDFs | `prinsfrank/pdfparser` (MIT) | Bank statements (module 25), supplier bills (module 29). Pure PHP, opens password-protected files (RC4, AES) and gives the place of each word |
| Excel export / import | `maatwebsite/excel` (PhpSpreadsheet) | XLSX in/out |
| Audit trail | `owen-it/laravel-auditing` or `spatie/laravel-activitylog` | Voucher create/edit/cancel history |
| Backups | `spatie/laravel-backup` + Hostinger daily backup | Daily DB + storage backup |
| Queue | `database` driver, worker run by cron | No Redis/supervisor on shared hosting |
| Cache / session | `database` (or `file`) | Shared hosting |
| Frontend asset build | Vite, built in GitHub Actions (or locally) and deployed as static files | Hostinger shared has no build step |

**DECIDED (D1, 15 Dec):** Filament 5 for both the admin panel and the subscriber panel.

## 3. Hosting layout (Hostinger shared, account u628978116)

No new website slot is available, so the app is deployed as a **module inside `aristo.org.in`**.

```
/home/u628978116/
├── billing_app/                 # Laravel project root (NOT web-accessible)
│   ├── app/ bootstrap/ config/ database/ routes/ storage/ vendor/ ...
│   ├── public/                  # real public dir (kept in repo)
│   └── .env                     # server-only, never committed
└── domains/aristo.org.in/public_html/
    ├── (existing aristo.org.in site files — do not touch)
    └── billing/                 # copy/symlink of billing_app/public
        ├── index.php            # paths patched to ../../../../billing_app
        ├── .htaccess
        └── build/               # Vite assets
```

- The main `aristo.org.in` website comes from a separate repo (Aristo-Business). Its deploy must never delete or overwrite `public_html/billing/` (see TASKS T-011).
- `APP_URL=https://aristo.org.in/billing`; all routes are generated relative to this.
- `storage/app/private` holds logos, generated PDFs, imports. Public logos served via `storage:link` equivalent inside `public_html/billing/storage` or via a signed route.
- **Cron (Hostinger hPanel → Cron Jobs), every minute:**
  `php /home/u628978116/billing_app/artisan schedule:run`
  The scheduler runs `queue:work --stop-when-empty --max-time=50`, daily backup, cleanup of temp PDFs/exports.
- Deploy: GitHub Actions → build assets → `composer install --no-dev` → rsync/SSH to Hostinger → `php artisan migrate --force && php artisan optimize`. **DECIDED (D5):** GitHub Actions over SSH. See TASKS T-005.
- PHP version for the site set to 8.3+ in hPanel. Extensions needed: `pdo_mysql, mbstring, bcmath, intl, gd, zip, xml, fileinfo`.

## 4. Multi-tenancy model

```
Account (subscriber / tenant)  1 ── n  User          (v1: 1 owner user per account; table allows more later)
Account                        1 ── n  Company       (multi-company per subscriber)
Account                        1 ── 1  Subscription ── n:1 Plan   (v1: everyone on "Free")
Company                        1 ── n  FinancialYear (Apr–Mar)
Company                        1 ── n  everything else (groups, ledgers, products, vouchers ...)
```

- **Single database, shared tables.** Every business table has `company_id` (and `account_id` where useful for admin queries).
- A global Eloquent scope `BelongsToCompany` filters by the *current company* and blocks writes to another company. The current company comes from:
  - Web: Filament tenant (URL segment `/billing/app/{company}/...`), validated against the logged-in user's account.
  - API: path segment `/companies/{company}/...`, validated by middleware `EnsureCompanyAccess` (company must belong to the token's account, else 404).
- The current **financial year** is selected per session (web) / sent as query `?fy=2026-27` or `financial_year_id` on reads, and derived from the voucher date on writes (API). Voucher date must fall inside an open FY of that company.
- Admin panel bypasses tenant scopes explicitly (`withoutGlobalScopes`) and is read-mostly for subscriber data.

## 5. Plans / limits (future-proof, free only now)

- Tables `plans` and `subscriptions` exist from day one. Seed one plan: `free` (no price, no expiry).
- Limits are stored as JSON on the plan (`max_companies`, `max_vouchers_per_month`, `features: [...]`) and checked through one service `PlanGate::allows($account, 'feature')`. In v1 every check returns true for Free, but code must call the gate so paid plans can be added later without refactoring.
- No payment gateway, no trial in v1.

## 6. Application layers

```
app/
├── Domain/                       # business logic, framework-light
│   ├── Accounting/               # PostingEngine, VoucherNumberService, TrialBalance, etc.
│   ├── Gst/                      # GstCalculator, GstinValidator, StateCodes
│   ├── Inventory/                # FifoStockService, StockValuation
│   ├── Reports/                  # one class per report, returns DTO rows
│   └── Saas/                     # PlanGate, AccountProvisioner
├── Models/                       # Eloquent models (thin)
├── Actions/                      # single-purpose use cases: CreateSalesInvoice, CancelVoucher...
├── Http/
│   ├── Controllers/Api/V1/       # thin, call Actions
│   ├── Requests/                 # FormRequest validation (shared by API + web)
│   ├── Resources/                # API JSON resources
│   └── Middleware/
├── Filament/
│   ├── Admin/                    # SaaS admin panel resources
│   └── App/                      # subscriber panel resources, pages, widgets
├── Exports/  Imports/            # Excel
└── Pdf/                          # invoice/voucher/report PDF builders + Blade templates
```

**Rule:** Web (Filament/Livewire) and API call the *same* `Actions` and `Domain` services. No business logic in controllers, Filament resources, or Livewire components. This is how "app has the same features as web" stays true.

## 7. Core accounting design (Tally-style, unified)

- **There is one voucher table.** A Sales Invoice *is* a Sales voucher (not a separate invoice that later copies into a voucher). Same for purchase, credit note, debit note. This satisfies "do not create disconnected accounting and billing modules".
- Every voucher save goes through `PostingEngine::post(Voucher)` inside a DB transaction which:
  1. Validates (dates in FY, ledgers belong to company, Σ Dr = Σ Cr).
  2. Deletes the voucher's previous `ledger_entries` and `stock_movements` (if editing) and writes fresh ones.
  3. Writes `bill_allocations` (bill-wise references).
  4. Writes an audit record (before/after snapshot).
- Balances are **never stored** as running totals that can drift. Trial Balance, P&L, Balance Sheet, ledger balances are computed from `ledger_entries` + opening balances (with indexed queries; add cached summary tables only if performance requires).
- **Cancel** = voucher `status = cancelled`; its ledger entries and stock movements are removed/flagged so they no longer affect reports; the voucher number stays used (no reuse); audit record written.
- **Edit** of a posted voucher = replace postings atomically + audit snapshot (Tally behaviour). **DECIDED (D2, 15 Dec):** Tally way — replace postings + full audit snapshot; no reversal vouchers.
- Deletion of posted vouchers is not allowed in v1 (cancel instead).
- Ledgers used in any entry cannot be deleted.

### Default posting rules (summary — full detail in `docs/modules/10-voucher-engine.md`)

| Voucher | Debit | Credit |
|---|---|---|
| Sales | Customer (or Cash) — grand total | Sales ledger (taxable), Output CGST/SGST or IGST, Round Off (±) |
| Purchase | Purchase ledger (taxable), Input CGST/SGST or IGST, Round Off (±) | Supplier (or Cash) |
| Receipt | Cash/Bank | Customer/other ledger(s) |
| Payment | Supplier/expense/other ledger(s) | Cash/Bank |
| Journal | any (multi-line) | any (multi-line), Σ Dr = Σ Cr |
| Credit Note (sales return) | Sales Return, Output CGST/SGST or IGST | Customer |
| Debit Note (purchase return) | Supplier | Purchase Return, Input CGST/SGST or IGST |

## 8. Database structure (v1)

Conventions: `id` BIGINT unsigned PK; `created_at/updated_at`; `deleted_at` only on masters (soft delete). Money `DECIMAL(15,2)`, quantity `DECIMAL(15,3)`, rate `DECIMAL(15,4)`, GST % `DECIMAL(5,2)`. All FKs indexed. `company_id` on every tenant table.

### 8.1 SaaS / identity

| Table | Key columns |
|---|---|
| `accounts` | id, name, email, phone, status (`active`,`suspended`), plan_id (denormalised), created_at |
| `users` | id, account_id, name, email (unique), password, is_platform_admin (bool), email_verified_at, last_login_at, remember_token |
| `plans` | id, code (`free`), name, price (nullable), interval, limits JSON, is_active, sort |
| `subscriptions` | id, account_id, plan_id, status, starts_at, ends_at (null = no expiry) |
| `personal_access_tokens` | Sanctum (device name per token) |
| `audits` / `activity_log` | auditable_type/id, event, old_values, new_values, user_id, company_id, ip, user_agent, created_at |
| `login_attempts` (optional) | throttling / security log |

### 8.2 Company and settings

| Table | Key columns |
|---|---|
| `states` | id, name, gst_state_code (2-digit, e.g. `24` Gujarat), is_ut — seeded, global |
| `companies` | id, account_id, name, address, city, state_id, pincode, gstin, pan, mobile, email, logo_path, gst_registration_type (`regular`,`unregistered`; composition later), books_begin_date, base_currency `INR`, settings JSON |
| `financial_years` | id, company_id, start_date (1 Apr), end_date (31 Mar), label `2026-27`, is_locked |
| `voucher_series` | id, company_id, financial_year_id, voucher_type, prefix, suffix, next_number, padding, is_default — unique (company, fy, type, prefix) |
| `invoice_templates` | id, code, name, view (Blade), is_active — global list of formats |
| `company_settings` (or `companies.settings` JSON) | default template, terms, bank details, signature, round-off on/off, default ledgers ids |

### 8.3 Accounting masters

| Table | Key columns |
|---|---|
| `account_groups` | id, company_id, name, parent_id (nullable), nature (`asset`,`liability`,`income`,`expense`), is_primary, is_system, affects_gross_profit (bool), sort, notes. Seeded with the 19 default groups + nature |
| `ledgers` | id, company_id, group_id, name, code, opening_balance, opening_type (`dr`,`cr`), is_system, system_key (e.g. `cash`,`sales`,`output_cgst`...), **party fields:** party_type (`customer`,`supplier`,null), gst_applicable, gstin, pan, address, city, state_id, pincode, mobile, email, credit_limit, credit_days, bank_name, bank_account_no, ifsc, maintain_bill_by_bill, is_active, deleted_at. Unique (company_id, name) |

**Client Master and Supplier Master are views over `ledgers`** (`party_type = customer` under Sundry Debtors, `supplier` under Sundry Creditors). Creating a client creates its ledger in one step; there is no separate `clients` table to keep in sync.

### 8.4 Inventory masters

| Table | Key columns |
|---|---|
| `units` | id, company_id (null = global), code (`PCS`,`KG`...), name, uqc (GST UQC code), decimals |
| `product_categories` | id, company_id, name, parent_id |
| `products` | id, company_id, category_id, name, sku/code, barcode (later), unit_id, type (`goods`,`service`), hsn_sac, gst_rate, purchase_rate, sales_rate, rate_includes_tax (bool), opening_qty, opening_rate, opening_value, min_stock_alert, is_active, deleted_at |

### 8.5 Transactions

| Table | Key columns |
|---|---|
| `vouchers` | id, company_id, financial_year_id, voucher_type (`sales`,`purchase`,`receipt`,`payment`,`journal`,`credit_note`,`debit_note`), series_id, voucher_number (string, display), number_seq (int), date, party_ledger_id (nullable), reference_no (supplier bill no / UTR / cheque), reference_date, place_of_supply_state_id, is_interstate, reverse_charge (bool), payment_terms, due_date, original_voucher_id (for CN/DN), reason, payment_mode (`cash`,`bank`,`upi`,`cheque`), narration, taxable_total, cgst_total, sgst_total, igst_total, round_off, grand_total, status (`posted`,`cancelled`), cancelled_at, cancel_reason, template_id, created_by, updated_by. **Unique (company_id, financial_year_id, voucher_type, series_id, number_seq)**, index (company_id, date), (party_ledger_id) |
| `voucher_items` | id, voucher_id, line_no, product_id, description, hsn_sac, qty, unit_id, rate, discount_pct, discount_amount, taxable_amount, gst_rate, cgst_amount, sgst_amount, igst_amount, line_total, ledger_id (sales/purchase ledger override) |
| `ledger_entries` | id, company_id, financial_year_id, voucher_id, date, ledger_id, debit, credit, line_no, narration. Index (company_id, ledger_id, date), (voucher_id). **Only the PostingEngine writes here** |
| `bill_references` | id, company_id, ledger_id, voucher_id, ref_type (`new`,`against`,`advance`,`on_account`), bill_no, bill_date, due_date, amount, dr_cr — for bill-wise outstanding |
| `stock_movements` | id, company_id, product_id, voucher_id, voucher_item_id, date, direction (`in`,`out`), qty, rate, value, source (`opening`,`purchase`,`sale`,`credit_note`,`debit_note`,`adjustment`) |
| `stock_fifo_layers` | id, company_id, product_id, in_movement_id, date, qty_in, qty_remaining, rate — consumed oldest-first by outward movements. Rebuilt per product when a back-dated voucher is saved (see Inventory module) |

### 8.6 Utility

| Table | Purpose |
|---|---|
| `imports` | id, company_id, type (`excel_ledgers`,`excel_products`,`tally_xml`), file_path, status, summary JSON, errors JSON |
| `exports` | queued large exports with file path + expiry |
| `shared_links` | id, voucher_id, token (random 40+), expires_at — public PDF link for WhatsApp share |
| `tally_connections`, `tally_links`, `tally_tasks` | Two-way Tally sync (module 24): the connection, what belongs to what on both sides, work for the Windows connector |
| `bank_password_patterns`, `bank_account_secrets`, `bank_statements`, `bank_statement_lines` | Bank statement import (module 25): password patterns per bank, encrypted password facts per account, statements read and their entries |
| `salesmen`; `vouchers.salesman_id`, `billed_in_id`, `itc_eligible` | Salesman of a sale, the bill made from a challan, whether the GST of an expense is claimed (module 26) |
| `vouchers.sales_channel`, `moves_stock` | Monthly state-wise bill of a marketplace such as Meesho, and whether its goods move stock (module 31) |
| `jobs`, `failed_jobs`, `cache`, `sessions` | Laravel defaults (database driver) |

### 8.7 Seeded data per new company (`CompanyProvisioner`)

- 19 primary groups (+ nature, + `affects_gross_profit` for Sales/Purchase/Direct Income/Direct Expenses).
- System ledgers: `Cash`, `Profit & Loss A/c`, `Sales`, `Purchase`, `Sales Return`, `Purchase Return`, `Output CGST`, `Output SGST`, `Output IGST`, `Input CGST`, `Input SGST`, `Input IGST`, `Round Off`, `Discount Allowed`, `Discount Received` (optional).
- Current financial year + default voucher series for all 7 voucher types (`INV/26-27/0001` style, editable).
- Default units list.

## 9. API overview

Versioned under `/billing/api/v1`. JSON only. Auth via `Authorization: Bearer <sanctum token>`. Company-scoped resources are nested: `/companies/{company}/...`. Money is sent as decimal **strings** (2 dp), quantity as strings (3 dp), dates `YYYY-MM-DD`, timestamps ISO 8601 UTC. The server is authoritative for GST math, numbering and postings. Full endpoint list: `docs/modules/22-rest-api.md` (the Flutter repo's `docs/API_CONTRACT.md` mirrors it).

Response envelope:
```json
{ "data": {...} | [...], "meta": { "current_page": 1, "per_page": 25, "total": 120, "last_page": 5 }, "message": "optional" }
```
Errors: standard Laravel 422 `{ "message": "...", "errors": { "field": ["..."] } }`; 401/403/404/409/429/500 with `message` + `code`.

## 10. Cross-cutting

- **Time zone:** `Asia/Kolkata` app-wide; dates stored as `DATE`, timestamps UTC in DB, displayed IST.
- **Number formatting:** Indian grouping (`12,34,567.89`), amount in words (Rupees … Paise …) on invoices.
- **Localization:** English only in v1; strings via `__()` so Hindi/Gujarati can be added.
- **Files:** logos ≤ 1 MB (png/jpg/webp), stored private, served through controller or public disk under `billing/storage`.
- **Performance targets:** list pages < 1 s for 10k vouchers per company; reports for one FY < 3 s. Indexes listed above are mandatory.

## 11. Known deviations from the client spec (agreed)

| Client spec | v1 decision |
|---|---|
| Firebase or REST | Laravel REST API + MySQL |
| SQLite offline + sync | App online-only in v1 |
| User login + per-user roles / multi-user | Owner login plus users with one role each; `account_roles.permissions`, enforced by `App\Domain\Access` (module 30) |
| e-Invoice, e-Way Bill, GSTR-1 JSON | Later |
| Composition, TCS/TDS, cess, batch/expiry | Not now |
| Thermal/Bluetooth printing | Later |
| Payments / trial / paid plans | Not now; schema ready |
