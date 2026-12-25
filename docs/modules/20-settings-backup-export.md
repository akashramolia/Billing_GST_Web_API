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
| **Export XML** (T-272) | Web: Tools & utilities → Data import & export → Export XML; API below | Masters and entries of any kind as one file in Tally's import layout, see below |
| **Data Export Excel** (T-280) | Web: Tools & Utilities → Data Import Export; API below | One Excel file with a sheet for each kind: clients, suppliers, ledgers, accounting groups, products, product categories, entries, entry items. The first three and products have the headings of the Excel import. Entries take From and To, at most 400 days, and include cancelled ones with their status. `ExcelExportActions` |
| **Company / yearly backup and restore** | Web: Tools & utilities → Data backup & restore (T-244) | See below |

## Export XML: masters and every kind of entry (T-272)
- `BooksXmlExportActions` (checks, file name, log) → `Domain\Export\BooksXml` → `TallySync\VoucherXml` and `TallyMasters`, the code the Tally
  sync writes with. File: masters first, then entries by date; UTF-16 LE with BOM and CRLF. Cancelled entries are left out.
- Choices: kinds of entries, From and To (at most 400 days), all masters or only those the entries use, opening balances and opening stock
  (off by default, only with all masters), and own voucher types ("Aristo Sales" …, numbered by hand, for programs that renumber bills).
- Voucher types in the file: delivery challan = Delivery Note, purchase challan = Receipt Note, stock voucher = Stock Journal, proforma =
  optional Sales entry, GST expense and fixed asset = Purchase, contra stays a journal, payment or receipt as it was entered.

## Backup and restore by the user (T-244)
- **Company backup** = everything. **Yearly backup** = one financial year: all masters, that year's entries, and the balances, profit and
  stock of earlier years as opening balances (`BackupData`), so the restored year shows the same reports.
- The ZIP has Excel files to read and a `data` folder for the restore: one JSON line per record, images, and a manifest signed with the
  app key. A changed file is refused; so are backups made before 25 Dec 2026.
- **Restore always makes a new company** in the same account; nothing existing is changed. Upload shows what is in the file, the user
  confirms the name, the `RestoreCompany` job does the work in one database transaction, then checks row counts and that every voucher
  balances.
- `CompanyRestore` copies ledger, stock and bill rows with new ids instead of posting again. This is the only exception to RULES B2 and
  is allowed because the signature proves PostingEngine wrote them.
- In a year alone: money received against a bill of another year becomes "on account", and a challan billed in another year is open again.
- Not in the backup: history, bank statement imports, GSTR-2A / 2B files, Tally sync links, share links.
- API: `POST /backup-export {financial_year_id?}`; `POST /restores` (multipart `file`), `POST /restores/{id}/start {name}`,
  `GET /restores/{id}` → `status: checked|queued|running|done|failed`, `company_id` when done.

## Rules
1. Settings stored in `companies.settings` JSON with typed accessor + defaults in `config/billing.php`.
2. Changing GST registration type is blocked if vouchers exist in the current FY (warning + confirm in later version).
3. Large exports (> 5,000 rows) are queued; user gets a download link (stored in `exports`, expires 24 h).
4. Tally sales XML: only posted sales invoices (cancelled ones are left out); each voucher is built from its posted ledger entries so it balances exactly; product lines become inventory entries allocated to the invoice's sales ledger, lines without a product stay as a ledger entry; debit is negative and credit positive (Tally's sign); stock items are named by product name; state names follow Tally's spelling; no company name in the file, so Tally imports into the company that is open. File is UTF-16 LE with BOM and CRLF, like Tally's export. In Tally: Gateway of Tally → Import → Transactions, and pick how to treat masters that already exist.

## API
`GET/PUT /companies/{c}/settings`, `POST /companies/{c}/backup-export` → 202 `{export_id, status, url: null}` (a second request within 10 minutes returns the export already being built), `GET /exports/{id}` → `{export_id, status: pending|processing|done|failed|expired, url, expires_at}`; `url` is a signed web link (`/exports/{id}/download`) that needs no sign-in and works until `expires_at`. `GET /companies/{c}/exports/tally-sales?from=&to=&voucher_type=` → the Tally sales XML file (422 when no posted sales invoices in the range). `GET /companies/{c}/exports/books-xml?from=&to=&types[]=&masters=&openings=&own_types=` → masters and entries of any kind. `GET /companies/{c}/exports/excel?sheets[]=clients&sheets[]=entries&from=&to=` → the Excel file; no `sheets[]` = all, dates needed for `entries` and `entry_items`.

## Acceptance criteria
- Turning round-off off → new invoices have round_off 0 and grand total with paise.
- Company ZIP export opens in Excel with correct data.
- Tally sales XML imports into Tally with each invoice balancing: party debit equals stock lines plus GST plus round off; intra-state invoices use CGST/SGST, inter-state IGST.
