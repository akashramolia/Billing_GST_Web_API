# 20 — Application Settings, Export, Backup & Restore

## Purpose
Client spec §9: FY selection, numbering, GST config, invoice customisation, backup/restore, exports, login & security.

## Scope (v1)
| Setting | Where | Notes |
|---|---|---|
| Financial year selection | Top bar FY switcher | module 03 |
| Invoice/voucher number series | Settings → Numbering (web: Tools → Invoice & voucher numbering) | module 03; rules in `VoucherSeriesActions` |
| GST configuration | Settings → GST | registration type, GSTIN, round-off on/off, allow negative stock (default No), default sales/purchase ledgers, rates-include-tax default |
| Invoice customisation | Settings → Invoice | default format, copies, terms, bank details, UPI ID, signature, logo, WhatsApp message template, show/hide columns (discount, HSN) |
| Excel export | Every list & report | module 16/17 |
| PDF export | Every report & voucher | module 19 |
| Login & password | Profile | module 01 |
| Data security | Devices list, logout all, password change | SECURITY.md |
| **Backup (server)** | Automatic daily | spatie/laravel-backup + Hostinger backup; admin sees status |
| **Backup (subscriber download)** | Settings → Backup (web: Tools → Backup & export) | Download company data as ZIP (XLSX per master + vouchers + lines + entries, plus company.json and a README). Built in the background (`BuildCompanyBackup` job, queue drained by the scheduler), link signed and valid 24 hours, file removed by the daily `model:prune`. Rules in `BackupExportActions`, ZIP in `Domain\Backup\CompanyBackup`. |
| **Export sales (XML)** (Tally-compatible import format) | Web: Sales invoices list → Export sales (XML), with From, To and Voucher type (T-213 dropped the Tally name from labels); API below | Posted sales invoices in a date range (at most about a year) as a Tally import file, laid out like Tally's own sales export (Item Invoice vouchers with stock items, GST ledgers, round off, bill-wise reference). The file also carries the masters those invoices use (units, custom groups, ledgers, stock items) without opening balances. The Tally voucher type name is a choice (default `Sales`). Rules in `TallySalesExportActions`, XML in `Domain\Export\TallySalesXml` and `TallyMasters`. Sample: `docs/samples/tally-sales-sample.xml`. |
| **Restore** | — | **Later.** v1: restore is done by support from server backup on request (self-service restore of a multi-tenant DB is risky) |

## Rules
1. Settings stored in `companies.settings` JSON with typed accessor + defaults in `config/billing.php`.
2. Changing GST registration type is blocked if vouchers exist in the current FY (warning + confirm in later version).
3. Large exports (> 5,000 rows) are queued; user gets a download link (stored in `exports`, expires 24 h).
4. Tally sales XML: only posted sales invoices (cancelled ones are left out); each voucher is built from its posted ledger entries so it balances exactly; product lines become inventory entries allocated to the invoice's sales ledger, lines without a product stay as a ledger entry; debit is negative and credit positive (Tally's sign); stock items are named by product name; state names follow Tally's spelling; no company name in the file, so Tally imports into the company that is open. File is UTF-16 LE with BOM and CRLF, like Tally's export. In Tally: Gateway of Tally → Import → Transactions, and pick how to treat masters that already exist.

## API
`GET/PUT /companies/{c}/settings`, `POST /companies/{c}/backup-export` → 202 `{export_id, status, url: null}` (a second request within 10 minutes returns the export already being built), `GET /exports/{id}` → `{export_id, status: pending|processing|done|failed|expired, url, expires_at}`; `url` is a signed web link (`/exports/{id}/download`) that needs no sign-in and works until `expires_at`. `GET /companies/{c}/exports/tally-sales?from=&to=&voucher_type=` → the Tally sales XML file (422 when no posted sales invoices in the range).

## Acceptance criteria
- Turning round-off off → new invoices have round_off 0 and grand total with paise.
- Company ZIP export opens in Excel with correct data.
- Tally sales XML imports into Tally with each invoice balancing: party debit equals stock lines plus GST plus round off; intra-state invoices use CGST/SGST, inter-state IGST.
