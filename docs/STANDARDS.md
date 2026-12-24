# Coding Standards — Aristo: Billing & GST (Web + API)

## 1. Versions and tooling

| Tool | Standard |
|---|---|
| PHP | 8.3+ with `declare(strict_types=1);` in every PHP file |
| Laravel | 13.x (latest stable at install) |
| Style | PSR-12 via **Laravel Pint** (`./vendor/bin/pint`) — CI fails on diff |
| Static analysis | **Larastan** (PHPStan) level 6 minimum, raise to 8 later |
| Tests | **Pest** (on PHPUnit) — see `TESTING.md` |
| Frontend | Tailwind (via Filament theme), Alpine; Vite build |
| Commits | Conventional-ish: `T-041: add sales invoice create action` |

## 2. Naming

| Thing | Convention | Example |
|---|---|---|
| Tables | snake_case plural | `ledger_entries` |
| Columns | snake_case; booleans start with `is_`/`has_`; FKs `<model>_id` | `is_system`, `party_ledger_id` |
| Models | Singular StudlyCase | `LedgerEntry` |
| Actions | Verb + noun, `handle()` method | `CreateSalesInvoice`, `CancelVoucher` |
| Domain services | Noun + role | `GstCalculator`, `PostingEngine`, `FifoStockService` |
| Enums | PHP backed enums in `app/Enums` | `VoucherType::Sales` |
| API routes | kebab-case plural | `/sales-invoices`, `/credit-notes` |
| Route names | dot notation | `api.v1.sales-invoices.store` |
| Config keys | snake_case in `config/billing.php` | `billing.gst_rates` |

## 3. Structure rules

- **Thin controllers / resources / Livewire components.** Pattern: `FormRequest` validates → `Action::handle(DTO)` → return `JsonResource` or redirect.
- **DTOs** (readonly classes) carry validated input into Actions, so web and API call identically.
- **Enums** for every fixed list: `VoucherType`, `VoucherStatus`, `GroupNature`, `PartyType`, `PaymentMode`, `DrCr`, `GstRate` (values from config).
- **No magic strings** for system ledgers; use `SystemLedger::OutputCgst` → resolves via `ledgers.system_key`.
- One report = one class in `app/Domain/Reports` returning a typed collection of row DTOs + totals. The same class feeds web table, API JSON, PDF and Excel.
- Queries for reports use the query builder with explicit selects and indexes; no N+1 (use `with()`; enable `Model::preventLazyLoading()` outside production).
- Wrap every multi-table write in `DB::transaction()`.

## 4. Money and math

```php
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

$taxable = BigDecimal::of($qty)->multipliedBy($rate)->toScale(2, RoundingMode::HALF_UP);
```

- Eloquent casts: a custom `MoneyCast` returning `BigDecimal` (or string) — never `float`.
- Comparisons with `->isEqualTo()`, never `==` on strings/floats.
- Helper `Money::format($amount)` → Indian grouping `₹ 12,34,567.89`; `Money::inWords()` for invoices.

## 5. Database

- Every migration has a working `down()` until it reaches production.
- Add indexes for every FK and for `(company_id, date)` on transactional tables.
- Use `foreignId()->constrained()->restrictOnDelete()` for accounting references (never cascade-delete ledgers/vouchers).
- Soft deletes only on masters; never on `vouchers`, `ledger_entries`, `stock_movements`.
- Seeders: `StatesSeeder`, `UnitsSeeder`, `PlansSeeder`, `InvoiceTemplatesSeeder` are global; company defaults come from `CompanyProvisioner` (not seeders), so every new company gets them.

## 6. API

- Versioned `routes/api_v1.php`, prefix `/api/v1`.
- Always return `JsonResource`/`ResourceCollection`; never return Eloquent models directly.
- Money/qty as strings; dates `Y-m-d`; timestamps ISO 8601 UTC; ids as integers.
- Pagination: `?page`, `?per_page` (max 100), `?search`, `?sort=-date`.
- Writes that create vouchers accept `client_uuid` for idempotency.
- Document every endpoint in `docs/modules/22-rest-api.md` in the same PR.
- **Totals rule (Akash 17 Dec, T-106):** every list endpoint returns `meta.totals` computed over the whole filtered result (not only the page): money/qty sums as strings plus `count`.
- **Text rule (Akash 24 Dec, T-228): every label, dropdown and button shows real, complete text.** Form fields are never built while the panels boot (RULES F6). Check a new form at 1366 px wide: the longest dropdown option and a lakh amount must fit, so give the field more columns rather than let it cut. Give optional filters a clear empty text ("All parties") and repeaters an `addActionLabel` ("Add item").

## 7. UI (Filament panels)

- Keyboard-first entry on voucher screens (Tab/Enter to next field, `Ctrl+S` save, `Alt+N` new line).
- Show live totals (taxable, CGST/SGST/IGST, round off, grand total) while typing; the server recalculates on save and is authoritative.
- Dates shown `DD-MM-YYYY`; amounts right-aligned with Indian grouping.
- Date fields in the web panel use `App\Filament\App\Support\DateInput`, not Filament's `DatePicker`: the user types `DD-MM-YYYY` (also `5/1/26`, `05012026`, `5-1` for this year) or clicks the calendar button. State is `Y-m-d`; a date that does not exist is refused with "Enter a real date as DD-MM-YYYY" (T-148).
- Every list: search, filters (date range, FY), export PDF/XLSX where the module doc requires.
- **Totals rule (Akash 17 Dec, T-106): every grid and list shows a totals row.** Money/qty columns are summed over the whole filtered result (vouchers: posted only), and every table shows a record count. Use `App\Filament\Support\Totals` (`money`, `moneyOf`, `count`, `ledgerBalances`, `stockValue`). Don't put a summarizer on the first column (Filament uses that cell for the "Summary" label). The app follows the same rule using `meta.totals`.
- Destructive actions (cancel voucher, delete master) require a confirm modal with the reason.
- Mobile-responsive (subscribers may use the web panel on phones).

## 8. Errors, logging

- User-facing errors are plain-language ("Debit and credit totals do not match: Dr 1,000.00 / Cr 990.00").
- Domain errors throw specific exceptions (`UnbalancedVoucherException`, `FinancialYearLockedException`) mapped to 422 in API.
- Log channel `daily`, 14 days retention. Never log passwords, tokens, or full request bodies of auth routes.

## 9. Git / PR

- Branch: `feature/T-041-sales-invoice`, `fix/...`, `docs/...`.
- PR description: task id(s), what changed, screenshots for UI, test evidence, TASKS.md updated (yes/no).
- CI must be green: Pint, Larastan, Pest.

## 10. Documentation

- Module behaviour lives in `docs/modules/NN-*.md`. Change the doc in the same PR as the code.
- Keep `docs/AI_KNOWLEDGE.md` index current when adding a doc.


## UI look (Akash 18 Dec)
Every web and app screen follows the report page: white cards with thin borders, soft header rows, striped rows, dot section headings. Colour goes on icons, dots, thin borders, pills and text only. **Never fill a whole box or tile with colour.**
