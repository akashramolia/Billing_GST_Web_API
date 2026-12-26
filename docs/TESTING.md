# Testing — Aristo: Billing & GST (Web + API)

Accuracy is the product. Accounting and GST code without tests is not done.

## 1. Tools

- **Pest** (PHPUnit underneath), `RefreshDatabase`.
- Test DB: MySQL 8 in CI (GitHub Actions, the runner's own MySQL) — not SQLite, because we depend on MySQL decimal behaviour and row locks. Locally, a MySQL/MariaDB instance or Docker.
- Factories for every model; a `CompanyFactory::provisioned()` state that runs `CompanyProvisioner` (groups, system ledgers, FY, series).
- Livewire/Filament: `Livewire::test()` for key screens.
- Static: Pint + Larastan in CI.

## 2. Test layers

| Layer | Folder | What |
|---|---|---|
| Unit | `tests/Unit/Domain` | `GstCalculator`, `GstinValidator`, `Money` formatting/in-words, `VoucherNumberService` formatting, FIFO layer consumption, report math |
| Feature (Actions) | `tests/Feature/Actions` | Each Action end-to-end against DB: voucher posts balanced entries, stock moves, numbering, edit replaces postings, cancel removes effect |
| Feature (API) | `tests/Feature/Api/V1` | Every endpoint: auth, validation (422), happy path, tenant isolation (404), response shape |
| Feature (Web) | `tests/Feature/Web` | Panel pages load, forms save through Livewire, access control |
| Reports | `tests/Feature/Reports` | Known-answer datasets → exact expected TB, P&L, BS, GST summary, outstanding |

## 3. Must-have known-answer cases (GST & posting)

1. Intra-state sale: 10 × ₹100 @18%, no discount → taxable 1000.00, CGST 90.00, SGST 90.00, total 1180.00; entries Dr Customer 1180 / Cr Sales 1000, Output CGST 90, Output SGST 90.
2. Inter-state sale same items → IGST 180.00, total 1180.00.
3. Discount 10% on line → taxable 900.00, tax on 900.
4. Odd paisa: 3 × ₹33.33 @5% intra → taxable 99.99, CGST 2.50, SGST 2.50 (each = round(99.99 × 2.5%) = round(2.49975) = 2.50), total 104.99.
5. Round off: credits total 1180.40 → Customer Dr 1180.00 + Round Off Dr 0.40. Credits total 1180.60 → Customer Dr 1181.00, Round Off Cr 0.40.
6. Mixed rates on one invoice (0%, 5%, 18%) → GST rate-wise summary matches.
7. Purchase intra-state → Input CGST/SGST debited, supplier credited.
8. Credit note against sale → Sales Return Dr, Output tax Dr, Customer Cr; stock comes back in.
9. Debit note against purchase → mirror.
10. Receipt with bill-wise allocation against 2 invoices → outstanding of each correct; advance receipt shows as on-account.
11. Payment multi-ledger → balanced.
12. Journal unbalanced → rejected with `UNBALANCED_VOUCHER`.
13. Every voucher type: Σ Dr = Σ Cr (property test: random vouchers → always balanced).
14. Trial Balance totals equal after any sequence of vouchers; P&L net profit = BS difference.

## 4. Tenant isolation suite (mandatory, runs on every PR)

For each API resource and each web resource: create data in Account A/Company A1 and Account B/Company B1, authenticate as B, attempt index/show/update/cancel/pdf/export on A's ids → expect 404 and no data in response. Also: A's user cannot use company A1 id with B's token; a user cannot pass `company_id` in body to write into another company.

## 5. Concurrency & idempotency

- Two parallel creates in the same series → distinct sequential numbers, no gaps from failures inside the transaction (test with two DB connections).
- Same `client_uuid` posted twice → one voucher.

## 6. Inventory (FIFO)

- Opening 10 @ ₹50, purchase 10 @ ₹60, sale 15 → COGS 50×10 + 60×5 = 800, closing 5 @ 60 = 300.
- Back-dated purchase inserted before an existing sale → layers rebuilt, valuation updated.
- Sale beyond stock → blocked by default (`allow_negative_stock = false`); allowed with warning when the setting is on. Test both.

## 7. PDF / Excel

- PDF renders for each invoice template with long item lists (multi-page) and Unicode (₹, Hindi names).
- XLSX export columns/headers match on-screen report; numbers exported as numbers (not text) with 2 dp.

## 8. Manual QA before launch (22 Dec)

Checklist in `TASKS.md` (T-090 series): sign-up → verify → create company → add client/supplier/product → purchase → sale → receipt → payment → credit note → reports tie out → PDF + WhatsApp share → logout/login on app → cross-tenant check with second account.

## 9. CI

GitHub Actions on every PR, and on `main` once a night when something was merged (not after each merge, to save Actions minutes): `composer install`, `pint --test`, `phpstan`, `pest --parallel` with MySQL, `composer audit`. Tests run at the same time in several databases, so a test must not depend on a fixed file name or on another test. Merge blocked if red.

## 10. Coverage goals

- `app/Domain` ≥ 90 % lines.
- Overall ≥ 70 % (not a hard gate before launch, but Domain is).
