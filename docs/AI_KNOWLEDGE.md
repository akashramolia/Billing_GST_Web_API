# AI Knowledge Base — Aristo: Billing & GST (Web + API)

**Start here.** This is the index of every document and the condensed facts an AI assistant (or new developer) needs before touching this repo. If something here conflicts with a detailed doc, the detailed doc wins; fix this index in the same PR.

## 1. Document index

| File | Read when | What it holds |
|---|---|---|
| [`/CLAUDE.md`](../CLAUDE.md) | Every session | Short operating instructions for Claude / AI tools |
| [`RULES.md`](RULES.md) | Every session | Non-negotiable process, accounting, GST, money, tenancy, AI rules |
| [`ARCHITECTURE.md`](ARCHITECTURE.md) | Before any code | Stack, hosting layout, tenancy, layers, posting rules, **full database structure** |
| [`STANDARDS.md`](STANDARDS.md) | Before writing code | Naming, structure, money math, DB, API, UI, Git conventions |
| [`SECURITY.md`](SECURITY.md) | Before any PR | Tenant isolation checklist, auth, uploads, secrets, backups |
| [`TESTING.md`](TESTING.md) | Before any PR | Test layers, known-answer GST/posting cases, isolation suite, CI |
| [`TASKS.md`](TASKS.md) | Every session | All tasks with priority (P0 = launch), status, progress, notes, open decisions |
| [`modules/README.md`](modules/README.md) | Picking up a task | Index of module docs |
| [`modules/01-auth-and-accounts.md`](modules/01-auth-and-accounts.md) | Auth work | Sign-up, login, reset, devices, account deletion |
| [`modules/02-saas-admin-panel.md`](modules/02-saas-admin-panel.md) | Admin panel | Subscribers, plans (future), suspend, health |
| [`modules/03-company-master.md`](modules/03-company-master.md) | Company/FY/series | Company fields, provisioning, FY lock, numbering series |
| [`modules/04-account-groups.md`](modules/04-account-groups.md) | Groups | 19 default groups with nature/parent |
| [`modules/05-ledger-master.md`](modules/05-ledger-master.md) | Ledgers | Fields, opening balances, delete protection |
| [`modules/06-client-supplier-masters.md`](modules/06-client-supplier-masters.md) | Parties | Clients/suppliers = ledgers with party_type; GSTIN rules |
| [`modules/07-product-master.md`](modules/07-product-master.md) | Products | Fields, units, HSN, opening stock |
| [`modules/08-inventory-fifo.md`](modules/08-inventory-fifo.md) | Stock | Movements, FIFO layers, rebuild, valuation |
| [`modules/09-gst-engine.md`](modules/09-gst-engine.md) | Any tax math | Exact calculation order and rounding |
| [`modules/10-voucher-engine.md`](modules/10-voucher-engine.md) | Any voucher work | Posting rules, lifecycle (create/edit/cancel), numbering, bill-wise |
| [`modules/11-sales-invoice.md`](modules/11-sales-invoice.md) | Sales | Fields, rules, Rule-46 invoice particulars |
| [`modules/12-purchase.md`](modules/12-purchase.md) | Purchase | Fields, duplicate bill check |
| [`modules/13-receipt-payment.md`](modules/13-receipt-payment.md) | Receipts/payments | Modes, allocations |
| [`modules/14-journal.md`](modules/14-journal.md) | Journal | Balanced multi-line, presets |
| [`modules/15-credit-debit-notes.md`](modules/15-credit-debit-notes.md) | CN/DN | Item vs financial notes, return limits |
| [`modules/16-billing-reports.md`](modules/16-billing-reports.md) | Billing/GST reports | Report keys, columns |
| [`modules/17-accounting-reports.md`](modules/17-accounting-reports.md) | Accounting reports | Day book → balance sheet, carry-forward |
| [`modules/18-dashboard.md`](modules/18-dashboard.md) | Dashboard | Tiles, charts |
| [`modules/19-invoice-pdf-share.md`](modules/19-invoice-pdf-share.md) | PDF/print/share | Templates, WhatsApp share links |
| [`modules/20-settings-backup-export.md`](modules/20-settings-backup-export.md) | Settings | Settings list, backup, exports |
| [`modules/21-import-excel-tally.md`](modules/21-import-excel-tally.md) | Imports | Excel templates, Tally XML |
| [`modules/22-rest-api.md`](modules/22-rest-api.md) | API work | **API contract** for the Flutter app |
| [`modules/23-future-features.md`](modules/23-future-features.md) | Scope questions | What is deliberately NOT in v1 |
| [`modules/24-tally-sync.md`](modules/24-tally-sync.md) | Tally sync, connector | Two-way sync rules, connector API, what is still to be checked on a real Tally |
| [`modules/25-bank-book-statement-import.md`](modules/25-bank-book-statement-import.md) | Bank Book, statement PDFs, password patterns | Who may import, how PDFs are opened and read, rules for saving entries |
| [`modules/26-challans-stock-expense-vouchers.md`](modules/26-challans-stock-expense-vouchers.md) | Challans, proforma, stock voucher, GST expense, fixed asset, salesmen | How a challan becomes a bill, who moves the stock, what posts to the accounts |
| [`modules/27-gst-returns.md`](modules/27-gst-returns.md) | GSTR-1, IFF, GSTR-3B, GSTR-2A / 2B | Which bill goes in which table, how portal files are read and matched |
| [`modules/28-eway-bill-einvoice.md`](modules/28-eway-bill-einvoice.md) | E-way bill, e-invoice (IRN) | Files for the portals, what is checked, cancel rules, why a bill can't be changed |
| [`modules/29-purchase-bill-from-pdf.md`](modules/29-purchase-bill-from-pdf.md) | Purchase from a PDF | Reading supplier bills, matching, API |
| [`modules/31-online-sales-import.md`](modules/31-online-sales-import.md) | Meesho and Flipkart sales and returns, `sales_channel` bills | Files, state-wise merge, credit notes, GSTR-1 treatment, what is not confirmed |
| [`modules/33-whatsapp.md`](modules/33-whatsapp.md) | WhatsApp reminders, chat replies, webhook, pay page | Meta setup, template text, safety while testing, what is sent and when |
| [`modules/32-plans.md`](modules/32-plans.md) | Plans, paid features, limits | What each plan has, where it is enforced, what the app may never show |

## 2. Product facts

- **Product:** "Aristo: Billing & GST" — SaaS for Indian businesses: GST billing + Tally-style double-entry accounting.
- **Owner:** Akash (GitHub `akashramolia`). Built for a client spec; Akash answered scope questions on 15 Dec 2026.
- **Launch:** 22 Dec 2026 (P0 tasks only).
- **Repos:** this one (`billing_gst_web_api`: Laravel web + admin + API) and `billing_gst_app` (Flutter Android/iOS, uses this API, published under Akash's own store accounts).
- **Who uses what:** Platform owner → Admin panel (`/billing/admin`). Subscriber businesses → web panel (`/billing/app`) and mobile app. Subscribers' own customers/suppliers **never log in**.
- **Plans:** Basic, Premium, Elite, Ultimate, and Partner for group admins, since 25 Dec 2026 (module 32); no trial, no online payment yet. The mobile app never mentions plans.
- **Multi-company per subscriber:** yes. The owner can add users, each with an email login and a role (module 30, 25 Dec 2026).
- **App v1:** online-only (no SQLite/offline sync), same features as web.
- **Not now:** e-Invoice, e-Way bill, composition, TCS/TDS, cess, batch/expiry, thermal printer, payments.
- **Stock valuation:** FIFO.
- **Invoice formats:** selectable by the subscriber.
- **Import:** Excel masters import is P0 (needed before launch); Tally import later.
- **Negative stock:** company setting, default **No** (blocked).
- **Email sender:** `info.aristo.org@gmail.com` (SMTP setup pending).
- **Backup:** daily server backup is enough.

## 3. Technical facts

- PHP 8.3+, Laravel 13, MySQL/MariaDB, Filament 5 (Livewire 4) for both panels (decided), Sanctum for API, brick/math for money, dompdf for PDF, maatwebsite/excel for XLSX.
- **Hosting:** Hostinger shared hosting, account u628978116, no free website slot → app deployed as a sub-folder module of `aristo.org.in`: project root outside `public_html`, public entry at `public_html/billing`. No Node.js at runtime, no Redis, no supervisor → database queue + cron. Don't touch the existing `aristo.org.in` or `akshay.aristo.org.in` (WordPress) sites.
- **Tenancy:** single DB; every business table has `company_id`; global scope + middleware; cross-tenant → 404.
- **API:** `/billing/api/v1`, Bearer token, `/companies/{company}/...` nesting, money as strings, `{data, meta}` envelope, `client_uuid` idempotency.

## 4. The ten rules an AI must never break

1. Don't start development or planning that Akash hasn't released in `TASKS.md`.
2. Σ Debit = Σ Credit for every voucher; only `PostingEngine` writes `ledger_entries` / `stock_movements`.
3. A sales invoice **is** the sales voucher — no separate, synced billing tables.
4. Never use float for money/qty/rates; BigDecimal + DECIMAL columns; money as strings in JSON.
5. Intra-state → CGST+SGST (half each, rounded per line); inter-state → IGST. Follow `09-gst-engine.md` exactly.
6. Voucher numbers unique per company + FY + type (+ series), allocated under row lock, never reused.
7. Vouchers can be cancelled or deleted Tally-style (T-069: postings removed, audit snapshot kept, number never reused). No delete of used masters.
8. Every tenant query scoped by company; never accept `company_id` from the request body.
9. Web and API share the same Actions/FormRequests — no business logic in controllers/Filament/Livewire.
10. Update `TASKS.md` and the relevant module doc in the same PR; never mark Done without passing tests.

## 5. Glossary

| Term | Meaning |
|---|---|
| Account | A subscriber (tenant) of the SaaS |
| Company | A business inside an account; owns all accounting data |
| FY | Financial year, 1 April – 31 March, label `2026-27` |
| Group | Accounting group (chart of accounts node) |
| Ledger | Account head under a group (party, bank, cash, sales, tax, expense…) |
| Party | Ledger with `party_type` customer (Sundry Debtors) or supplier (Sundry Creditors) |
| Voucher | Any transaction: Sales, Purchase, Receipt, Payment, Journal, Credit Note, Debit Note |
| Posting | Writing Dr/Cr `ledger_entries` for a voucher |
| Place of supply | State where supply is deemed made; decides IGST vs CGST+SGST |
| GSTIN | 15-char GST id: 2-digit state code + PAN + entity no + `Z` + checksum |
| HSN / SAC | Goods / services classification codes |
| UQC | GST unit quantity code (e.g. `NOS`, `KGS`) |
| RCM | Reverse charge mechanism |
| FIFO layer | Remaining quantity of an inward lot at its cost rate |
| Bill reference | Bill-wise tracking row (new / against / advance / on account) |

## 6. Related memory

Project decisions are also stored in the Claude project memory for this project. When a decision is made (see `TASKS.md` → Open decisions), record it in `TASKS.md` and the relevant doc.
