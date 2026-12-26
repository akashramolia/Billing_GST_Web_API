# Tasks — Aristo: Billing & GST (Web + API)

> **Nothing here is started.** Development begins only when Akash releases tasks.
> Launch target: **22 Dec 2026** (7 days from 15 Dec).

## How to use this file

- **Priority:** `P0` = must ship for 22 Dec launch · `P1` = ship at launch if time allows, else first week after · `P2` = post-launch.
- **Status:** `Todo` · `In progress` · `Blocked` · `Review` (PR open) · `Done` (merged + tests green).
- **Progress:** 0–100 %. Update in the same PR as the work.
- **Notes:** decisions, blockers, PR links, questions for Akash.
- Task ids are stable; never renumber. Add new tasks at the end of their section with the next free id.
- A task is `Done` only when acceptance criteria in its module doc pass (see RULES G3).

## Launch risk (read first)

The full client spec (7 voucher types, 35+ reports, accounting engine, SaaS panels, API, mobile app) is roughly 6–10 weeks of work for one developer. For 22 Dec, the P0 list below is the **minimum credible launch**: sign-up → company → masters → sales/purchase/receipt/payment/journal/CN/DN with correct GST and double-entry → invoice PDF + WhatsApp → core reports → API for the app. Everything else is P1/P2.
Mobile store review (Play: hours–days; Apple: 1–3 days, can reject) is outside our control; the app submission should happen by ~19–20 Dec to have a chance.

## Decisions

| # | Question | Decision (Akash, 15 Dec 2026) | Status |
|---|---|---|---|
| D1 | Use Filament 5 for both admin and subscriber panels? | Yes | Decided |
| D2 | Voucher edit: Tally-style replace + audit log, or reversal entries? | Tally way (replace + full audit snapshot) | Decided |
| D3 | Allow negative stock? | Company setting, **default No** (blocked) | Decided |
| D4 | Free plan limits? | None for now | Decided |
| D5 | Deploy method | GitHub Actions (SSH to Hostinger) | Decided |
| D6 | Invoice formats at launch: Classic only, or all 3 (Classic, Modern, Compact)? | **All 3 at launch** | Decided |
| D7 | Excel import timing | **Before launch** (needed for verifying data) → P0 | Decided |
| D8 | URL paths `/billing`, `/billing/app`, `/billing/admin`, `/billing/api/v1` | Yes | Decided |
| D9 | Sender email for verification/reset mails | `info.aristo.org@gmail.com` (SMTP configuration pending) | Decided |

---|---|---|---|
| D1 | Use Filament 5 for both admin and subscriber panels? | Yes (fastest path to launch) | Open |
| D2 | Voucher edit: Tally-style replace + audit log, or explicit reversal entries? | Replace + full audit snapshot | Open |
| D3 | Allow negative stock? | Yes with warning (company setting) | Open |
| D4 | Free plan limits (companies, vouchers/month)? | No limits at launch | Open |
| D5 | Deploy method: GitHub Actions → SSH/rsync to Hostinger, or Hostinger Git deploy? | GitHub Actions + SSH | Open |
| D6 | Invoice formats at launch: 3 (Classic, Modern, Compact)? | Classic only P0, other two P1 | Open |
| D7 | Excel import at launch or first week after? | P1 | Open |
| D8 | URL paths `/billing`, `/billing/app`, `/billing/admin`, `/billing/api/v1` OK? | Yes | Open |
| D9 | Support email / sender address for verification & reset mails (Hostinger mailbox)? | e.g. `billing@aristo.org.in` | Open |

---

## 0. Setup & infrastructure

| ID | Task | Module | Pri | Status | Progress | Notes |
|---|---|---|---|---|---|---|
| T-001 | Create Laravel 13 project, strict types, Pint, Larastan, Pest, CI workflow (MySQL service) | STANDARDS | P0 | Review | 90% | CI green on B1; Larastan non-blocking until baseline |
| T-002 | Install Filament 5, create `admin` and `app` panels with paths `/admin`, `/app` | ARCH §2 | P0 | Review | 100% | Admin /billing/admin and subscriber /billing/app panels live |
| T-003 | Config `APP_URL=/billing` subfolder, cookie name/path, timezone Asia/Kolkata, `config/billing.php` | ARCH §3 | P0 | Review | 100% |  |
| T-004 | Hostinger: create MySQL DB/user, set PHP 8.3+, create `billing_app` dir, `public_html/billing` entry, `.htaccess` | ARCH §3 | P0 | Done | 100% | DB u628978116_billing, PHP 8.3, ~/billing_app, public_html/billing symlink to ~/billing_app/public |
| T-005 | Deployment pipeline (build assets, composer --no-dev, rsync, migrate, optimize) | ARCH §3 | P0 | Done | 100% | Pull-based: cron runs deploy/hostinger-deploy.sh every 2 min (GitHub Actions secrets/deploy keys not usable from our tooling). Branch in ~/billing_shared/branch |
| T-006 | Cron: `schedule:run` every minute; queue worker via scheduler | ARCH §3 | P0 | Done | 100% | schedule:run every minute; queue:work --stop-when-empty from scheduler |
| T-007 | Mail via Gmail SMTP from `info.aristo.org@gmail.com` (app password in server .env) for verification/reset | 01 | P0 | Blocked | 80% | Code ready; Akash to put Gmail app password in ~/billing_shared/.env (MAIL_PASSWORD, MAIL_MAILER=smtp). Until then mail is only logged |
| T-008 | Daily backup (spatie/laravel-backup), encrypted, retention 7d+4w | SECURITY §8 | P0 | Review | 90% | spatie backup daily DB 01:30, weekly files, encrypted zip, keep 7d/4w/3m; verify first run |
| T-009 | Security headers, HTTPS redirect, deny dotfiles/vendor | SECURITY §5–6 | P0 | Review | 90% | SecurityHeaders middleware; HTTPS via Hostinger; .htaccess from public/ |
| T-010 | Error tracking/log rotation (daily, 14 days) | STANDARDS §8 | P1 | Todo | 0% | |
| T-011 | Protect `public_html/billing` from the main site's deploy: check how the Aristo-Business repo deploys aristo.org.in and exclude the `billing/` folder (no wipe on Git deploy or rsync `--delete`); add a "Billing" link on the main site | ARCH §3 | P0 | In progress | 60% | Deploy script re-creates the /billing symlink within 2 min if removed. Main-site deploy method (manual uploads, no git) must not delete public_html/billing |

## 1. Foundation (domain core)

| ID | Task | Module | Pri | Status | Progress | Notes |
|---|---|---|---|---|---|---|
| T-020 | Migrations: SaaS tables (accounts, users, plans, subscriptions) + seed Free plan | ARCH §8.1 | P0 | Review | 100% | Verified on local MySQL; tests in CI |
| T-021 | Migrations: states, companies, financial_years, voucher_series, invoice_templates + seeders (states with GST codes, units) | ARCH §8.2 | P0 | Review | 100% | Verified on local MySQL; tests in CI |
| T-022 | Migrations: account_groups, ledgers, units, product_categories, products | ARCH §8.3–8.4 | P0 | Review | 100% | Verified on local MySQL; tests in CI |
| T-023 | Migrations: vouchers, voucher_items, ledger_entries, bill_references, stock_movements, stock_fifo_layers, shared_links, imports, exports, audits | ARCH §8.5–8.6 | P0 | Review | 100% | Verified on local MySQL; tests in CI |
| T-024 | `BelongsToCompany` trait + global scope + `EnsureCompanyAccess` middleware + scoped bindings | SECURITY §1 | P0 | Review | 100% | Verified on local MySQL; tests in CI |
| T-025 | Enums (VoucherType, GroupNature, DrCr, PaymentMode, PartyType, VoucherStatus) + `MoneyCast` + `Money` helper (Indian format, in words) | STANDARDS §4 | P0 | Review | 100% | Verified on local MySQL; tests in CI |
| T-026 | `PlanGate` service (always-allow for Free) | ARCH §5 | P0 | Review | 100% | Verified on local MySQL; tests in CI |
| T-027 | `CompanyProvisioner` (groups, system ledgers, FY, series, settings) + tests | 03, ARCH §8.7 | P0 | Review | 100% | Verified on local MySQL; tests in CI |
| T-028 | `GstinValidator` (format, checksum, state, PAN) + tests | 09 | P0 | Review | 100% | Verified on local MySQL; tests in CI |
| T-029 | `GstCalculator` (line + totals + round off) + known-answer tests | 09, TESTING §3 | P0 | Review | 100% | Verified on local MySQL; tests in CI |
| T-030 | `VoucherNumberService` with row lock + concurrency test | 10 | P0 | Review | 100% | Verified on local MySQL; tests in CI |
| T-031 | `PostingEngine` post/unpost for all 7 types + balance validation + property test | 10 | P0 | Review | 100% | Verified on local MySQL; tests in CI |
| T-032 | `FifoStockService` (in/out/rebuild/valuation) + tests | 08 | P0 | Review | 100% | Verified on local MySQL; tests in CI |
| T-033 | Bill references (new/against/advance/on_account) + outstanding calc | 10, 13 | P0 | Review | 100% | Verified on local MySQL; tests in CI |
| T-034 | Audit logging for vouchers and masters | 10, SECURITY §8 | P0 | Review | 100% | Verified on local MySQL; tests in CI |
| T-035 | Generic Actions: CreateVoucher, UpdateVoucher, CancelVoucher, DuplicateVoucher (+ idempotency `client_uuid`) | 10 | P0 | Review | 100% | Verified on local MySQL; tests in CI |

## 2. Auth & SaaS

| ID | Task | Module | Pri | Status | Progress | Notes |
|---|---|---|---|---|---|---|
| T-040 | Web sign-up, email verify, login, logout, forgot/reset, throttling | 01 | P0 | Review | 100% | Web sign-up, verify, login, reset in Filament app panel |
| T-041 | Profile, change password, devices list/revoke | 01 | P0 | Review | 90% | Web profile + password in Filament profile; devices list in API only |
| T-042 | Account deletion request (in-app + public web page) + purge job | 01 | P0 | Review | 100% | In-app (API) + public page /billing/delete-account + purge job (30 days) |
| T-043 | Admin panel: dashboard stats, subscribers list/detail, suspend/reactivate | 02 | P0 | Review | 100% | Web panel done, browser-tested locally; live on aristo.org.in/billing |
| T-044 | Admin panel: plans CRUD, audit log viewer, system health (backup, failed jobs) | 02 | P1 | In progress | 60% | Plans CRUD + platform stats (failed jobs, last backup) done; audit log viewer next |
| T-045 | Public landing page `/billing` + privacy policy + terms pages | 01 | P0 | Review | 100% | /billing (landing), /billing/privacy, /billing/terms |
| T-046 | Admin web: add subscriber (business, owner name, email, mobile, plan; account + user created; owner gets a set-password email) | 02 | P0 | Review | 100% | Akash 16 Dec. Subscribers → Add subscriber; browser-tested locally |
| T-047 | Admin web: impersonate a subscriber (log in as its owner from the subscriber page; banner with Stop; audit logged; admin session restored on stop) | 02, SECURITY | P0 | Review | 100% | Akash 16 Dec. Orange bar with Stop; audit logged; browser-tested locally |
| T-048 | While impersonating: switch to another subscriber from the header (searchable list) | 02 | P0 | Review | 100% | Akash 16 Dec. Switcher in the orange top bar; browser-tested locally |
| T-049 | Admin API for the app: admin login flag, stats, subscribers list/detail/create, suspend/reactivate, plans, impersonate (short-lived subscriber token) + stop | 02, 22 | P0 | Review | 100% | Akash 16 Dec. Endpoints in 22-rest-api.md § Admin; agreed with app thread; app screens in app repo |
| T-04A | Group admin role: logs in to admin panel/app admin; creates and manages only their own subscribers; impersonates only those; only platform admin creates group admins (web + API) | 02, SECURITY | P0 | Review | 100% | Akash 17 Dec. Group admins page (super), scoped subscribers/stats/impersonation, web + API; browser-tested |

## 3. Masters (web)

| ID | Task | Module | Pri | Status | Progress | Notes |
|---|---|---|---|---|---|---|
| T-050 | Company CRUD + logo + switcher + first-company onboarding | 03 | P0 | Review | 100% | Web panel done, browser-tested locally; live on aristo.org.in/billing |
| T-051 | Financial years (create next, select, lock/unlock) | 03 | P0 | Review | 100% | Tools > Financial years: create next, lock/unlock; API too |
| T-052 | Voucher series management | 03 | P1 | Todo | 0% | Defaults auto-created in P0 |
| T-053 | Accounting groups tree CRUD | 04 | P0 | Review | 100% | Web panel done, browser-tested locally; live on aristo.org.in/billing |
| T-054 | Ledger master CRUD + opening balances + delete protection | 05 | P0 | Review | 100% | Web panel done, browser-tested locally; live on aristo.org.in/billing |
| T-055 | Client master + supplier master (views over ledgers) + search | 06 | P0 | Review | 100% | Web panel done, browser-tested locally; live on aristo.org.in/billing |
| T-056 | Client/supplier detail tabs (history, outstanding) | 06 | P1 | Todo | 0% | |
| T-057 | Categories + units CRUD | 07 | P0 | Review | 100% | Categories in web; units are seeded lookups (API CRUD) |
| T-058 | Product master CRUD + opening stock + low-stock flag | 07 | P0 | Review | 100% | Web panel done, browser-tested locally; live on aristo.org.in/billing |
| T-059 | Show current ledger balance (Dr/Cr) when a ledger or party is picked in any voucher, web and app | 05, 10 | P0 | Review | 100% | Akash 17 Dec. Web: balance shown next to party/ledger pickers in all vouchers; API balance_type + list balances |

## 4. Vouchers (web)

| ID | Task | Module | Pri | Status | Progress | Notes |
|---|---|---|---|---|---|---|
| T-060 | Sales invoice entry screen (live GST, keyboard grid), list, view, edit, cancel, duplicate | 11 | P0 | Review | 100% | Web panel done, browser-tested locally; live on aristo.org.in/billing |
| T-061 | Purchase entry, list, edit, cancel, duplicate-bill check | 12 | P0 | Review | 100% | Web panel done, browser-tested locally; live on aristo.org.in/billing |
| T-062 | Receipt voucher with bill-wise allocation | 13 | P0 | Review | 100% | Web panel done, browser-tested locally; live on aristo.org.in/billing |
| T-063 | Payment voucher with bill-wise allocation | 13 | P0 | Review | 100% | Web panel done, browser-tested locally; live on aristo.org.in/billing |
| T-064 | Journal voucher (multi-line, balanced) | 14 | P0 | Review | 100% | Web panel done, browser-tested locally; live on aristo.org.in/billing; presets P1 |
| T-065 | Credit note (item + financial, link to invoice, stock in) | 15 | P0 | Review | 100% | Web panel done, browser-tested locally; live on aristo.org.in/billing |
| T-066 | Debit note (item + financial, link to bill, stock out) | 15 | P0 | Review | 100% | Web panel done, browser-tested locally; live on aristo.org.in/billing |
| T-067 | Voucher history (audit) tab | 10 | P1 | Todo | 0% | |
| T-068 | Journal presets (depreciation, outstanding/prepaid expenses, provisions) | 14 | P1 | Todo | 0% | |
| T-069 | Delete option for all voucher types (web + API); postings removed, number not reused, audit copy kept | 10 | P0 | Review | 100% | Akash 17 Dec. Akash chose Tally-style delete; web Delete voucher action + API DELETE; browser-tested |

## 5. PDF, print, share

| ID | Task | Module | Pri | Status | Progress | Notes |
|---|---|---|---|---|---|---|
| T-070 | Invoice PDF — Classic format (Rule 46 complete, multi-page, ₹ font, amount in words) | 19 | P0 | Review | 100% | All 3 formats; open/print from web list |
| T-071 | Invoice formats Modern + Compact, format selector per invoice + default | 19 | P0 | Review | 100% | All 3 formats; "PDF in another design" action |
| T-072 | PDFs for receipt, payment, CN, DN, journal | 19 | P0 | Review | 100% | Voucher PDFs from web and API |
| T-073 | Share links + WhatsApp share (wa.me) + public PDF route | 19 | P0 | Review | 100% | Public /billing/s/{token}, expiry 7 days, revocable, noindex, WhatsApp text |
| T-074 | Print from web (open PDF + print dialog), copy labels | 19 | P0 | Review | 100% | PDF opens in a new tab for printing |
| T-075 | Payment QR code image upload in company invoice settings, printed on all invoice designs (web + API) | 19 | P0 | Review | 100% | Akash 17 Dec. Settings → Invoice: QR upload/remove; printed on all 5 designs; API invoice-qr |
| T-076 | Bug: company default invoice design not used for PDF preview / share link (voucher stored the design at creation) | 19 | P0 | Review | 100% | Akash 17 Dec. Root cause: Tally/Miracle missing from invoice_templates table so PDFs fell back to Classic; designs now from code list; vouchers store no design unless picked |
| T-213 | Rename format labels that used other software brand names (Akash 21 Dec): invoice designs "Tally format (A4)" → "Traditional (boxed, A4)", "Miracle format (A4)" → "Memo style (A4)"; P&L / Balance Sheet "Tally format" / "Miracle format" → "Standard T-format" / "Amount-first T-format"; public home headline ("GST billing and double-entry accounting") and meta description no longer name Tally. Codes `tally` / `miracle` unchanged. Akash 21 Dec ("Rename tally word"): the XML export is now "Export sales (XML)" with "Voucher type", help text says "your accounting software", download name `Sales-XML-…`; route `exports/tally-sales` unchanged. | 19 | P0 | Review | 100% | Labels only; template names update on deploy via `InvoiceTemplatesSeeder`. App repo renames its report chips to match. |
| T-214 | Editable line amount (Akash 22 Dec, "On bill amount should be editable and rate should be adjust base on change amount", for rounding): on every item voucher (sales, purchase, credit/debit notes) the line **Amount** (after discount, before GST) can be typed; the rate is worked back from it (qty, discount and, for rate-includes-GST products on the sales side, GST taken into account) at 4 dp, and the amount shows what the server will save. Typing qty, rate, discount or GST still updates the amount. The grand total was already rounded to the rupee (company round-off). | 09, 11 | P1 | Review | 100% | `GstCalculator::rateForTaxable`, `VoucherForm` `line_amount`; tests `RateFromAmountTest`, `EditableLineAmountTest`. App repo: line editor Amount field, rate sent at 4 dp. |
| T-215 | Customer required on every sales bill (Akash 22 Dec): web **New/Edit sales invoice** marks Customer required and no longer has the "Leave empty for a cash sale" hint or the Cash customer name / Mobile fields; the API refuses a sales create or edit without `party_ledger_id` (422, "Choose a customer for this sales bill."). `calculate` still works without one. Old bills saved without a customer still open, print and appear in reports; editing one asks for a customer before it saves | 11, 22 | P0 | Review | 100% | `VoucherForm` (party `required`), `VoucherController::requireCustomer`, `VoucherInput::CUSTOMER_REQUIRED`; test `SalesCustomerRequiredTest`. Purchase already required a supplier on web (API still allows none, unchanged) |
| T-216 | Header and footer fixed on every printed page (Akash 23 Dec, "in our reports, on every page header and footer should be fixed"; samples approved 24 Dec): every invoice design repeats the company, title, party/invoice-number block and column titles on each page; the footer (GSTIN/PAN or bank details, terms, signatory) sits at the bottom of every page with "Page X of Y" and "Continued on next page" on all but the last; totals print once, on the last page, right above the footer, with empty item rows so the box reaches them. Reports, P&L/Balance Sheet and receipt/payment/journal PDFs repeat their header too. Replaces Akash's 16 Dec choice of no header on page 2 for Traditional/Memo style. | 19 | P0 | Review | 100% | `App\Pdf\FixedPagePdf` (measures the footer, then fills the last page); empty `<tbody>` after each repeated `<thead>` works around a dompdf page-1 overflow. App needs no change (prints server PDFs). |
| T-217 | Import sales bills from XML (Akash 24 Dec, "Add import functionality for sales invoice from tally XML"): web **Tools → Import sales (XML)** + button on Sales invoices, API `imports` with `type=sales_xml`. Preview of every bill (new/existing client, new products, total in file vs here, notes) before saving; bills keep their own numbers (default series slot when the number fits, else an "Imported bills" series); numbers already in the books are skipped; file round-off kept; stock checked when negative stock is off. | 21, 22 | P1 | Review | 100% | `TallyXmlReader`, `SalesXmlImporter`, `VoucherNumberService::keep`, `VoucherInput::$voucherNumber/$roundOff` (import only); tests `SalesXmlImportTest` (made-up fixture in Tally's encoding + round trip with our export). Akash's 13-bill sample checked on a local test copy only. App repo: Import sales (XML) screen. |
| T-230 | Two-way Tally sync like Livekeeping (Akash 24 Dec, "Sync data with tally like livekeeping dies"; chose "Both ways"): Tools → Tally sync, a Windows connector that runs next to Tally, entries from Tally read-only here, bills from here sent to Tally, Needs attention list, per-subscriber switch for the super admin (off by default) | 24, 02, 10, 19, 22 | P1 | Review | 85% | Tested with a simulated Tally only. Open: try on a real TallyPrime with a copy of a company; code-sign the connector (SmartScreen warning until then). Tests `TallySyncTest`, `connector/connector_test.go` |
| T-231 | Bank Book menu with bank statement import (Akash 25 Dec, "Add menu bank book … import of bank statement pdf, it can be any bank pdf can be password protected"): Accounting → Bank Book shows all bank transactions; Import bank statement reads a PDF of any bank, opens protected ones with bank-wise patterns kept in one table no screen shows, asks the password when they fail and learns the pattern; entries are checked in a list and saved as receipts and payments. Import is for the main admin and group admins only (web + API) | 25, 13, 17, 22 | P1 | Review | 90% | Tested with invented sample PDFs. Open: try one real PDF of each bank. New package `prinsfrank/pdfparser`. Test `BankStatementTest` |
| T-235 | Remove the Excel library with a known security problem (Akash 25 Dec, "Don't remove alert, Fix the issue"): `openspout` came with Filament, was not used by us, and is no longer installed | 21 | P0 | Done | 100% | Audit check stays on and now passes with nothing ignored. Test `NoFilamentExcelExportTest` |
| T-226 | Change bill number (Akash 24 Dec, "Option for change Bill no"): every voucher form (web, app, API `voucher_number`) shows the number; it can be typed on a new voucher (empty = automatic) and changed on an edit. Unique per type + year (cancelled count); the number of a deleted voucher is refused; sales bills and credit notes: max 16 letters, digits, / and - (Rule 46). A typed number that fits a series moves that series past it; automatic numbers skip typed ones. Bill references, receipts and History follow the new number | 10, 22 | P0 | Review | 100% | `VoucherNumberService::typed`; test `BillNumberAndMonthLockTest` |
| T-227 | Month-wise bill locking (Akash 24 Dec, "after locking bill can't be change until admin unlock month"): Tools → Month lock. In a locked month no voucher of any type can be added, edited, cancelled, deleted or moved in/out (`MONTH_LOCKED`). The business locks and unlocks its own months; an Aristo admin can unlock too (subscriber page, admin API, or while impersonating). Lock/unlock is in the company History | 10, 02, 22 | P0 | Review | 100% | Akash 25 Dec: "Business owner also can unlock". One setting: `billing.month_unlock_by` = `owner` (now) / `admin` |
| T-223 | Bill total filled in when the payment QR is scanned (Akash 24 Dec, "On bill qr code, want by default total bill amount selected in payment app"): every sales bill prints its own UPI QR (`App\Pdf\UpiQr`) with payee, bill total and bill number. Payee = the UPI ID read from the uploaded QR image (UPI link or Bharat QR), else the company's UPI ID; an image that is not a UPI QR prints as uploaded; cancelled bills print none; footer box grows so no border line crosses the QR | 19 | P0 | Review | 100% | Covers web, app and shared-link PDFs (all rendered on the server); no app change |
| T-265 | Bill QR from the UPI ID only (Akash 25 Dec, "Remove qr code upload, we can create generate qr from upi id"): QR image upload removed from web, API and app; every sales bill prints a QR made from the company's UPI ID; the UPI ID format is checked on save. Replaces the upload of T-075 | 19 | P0 | Review | 100% | The old `invoice_qr_path` column and files stay on the server, unused |
| T-222 | Fetch business details from a GST number (Akash 24 Dec, "Fetch details from Gst no online"): a **Fetch details** link on every GSTIN field (company, clients, suppliers, ledgers, quick add party) fills firm name (only when empty), address, city, PIN code, state and PAN; a cancelled or suspended GSTIN shows a warning. Service and API key are set in **admin → GST lookup** (super admin only, key stored encrypted in `platform_settings`, never in `.env`); the button is hidden until a key is saved. | 03, 05, 06, 22 | P1 | Review | 90% | `GstinLookup`, `GstinProvider` ("GST Return Status" by Jamku on RapidAPI: free, 100 a day for the whole platform, the default; "GST Verification API" on RapidAPI: free, 100 a month; gstinapi.in: 75 free then paid), `GstinFetchAction`; 30 lookups a day and 10 a minute per subscriber, answers kept 7 days; tests `GstinLookupTest` with made-up answers. Both RapidAPI services checked live with a real GSTIN on 24 Dec; gstinapi.in follows its docs, not tried live. |
| T-218 | Raw text keys on web forms (Akash 24 Dec, "in web so many place dropdown or text not showing correctly"): dropdowns, Add buttons and other form texts showed `filament-forms::components…`. Cause: `ChangePasswordAction` built its fields while the panels were booting, before Filament's form texts were registered. Its fields are now built when the window opens. The narrow GST % box on bill lines shows "–" when empty instead of a cut-off text. | module 01 | P0 | Done | 100% | `FilamentTextsTest` checks every Filament text file loads. |
| T-228 | Full web text scan (Akash 24 Dec, "do full scan find all place where this issue arise, fix it and do something like rule"): every page, popup, menu, filter and edit screen checked in a browser. No raw text left; fixed cut-off text: GST % and Amount on bill lines, note type, invoice design, import and report filters, GST registration; dates and bill numbers stay on one line in reports. Clearer texts: Add item / Add line, All parties / products / categories. | module 02 | P0 | Done | 100% | `WebTextScanTest` opens every panel page and fails on a raw key; rule in RULES F6, STANDARDS §7, CLAUDE.md |

## 6. Reports

| ID | Task | Module | Pri | Status | Progress | Notes |
|---|---|---|---|---|---|---|
| T-080 | Report framework: filters (date, FY, month), totals, PDF + XLSX export, drill-down | 16, 17 | P0 | Review | 100% | Reports page in web with PDF/XLSX export |
| T-081 | Sales register (daily/monthly/yearly/date-wise) + customer-wise + product-wise | 16 | P0 | Review | 100% | Reports page in web with PDF/XLSX export |
| T-082 | Monthly sales summary | 16 | P0 | Review | 100% | Reports page in web with PDF/XLSX export |
| T-083 | GST rate-wise report (output + input) | 16 | P0 | Review | 100% | Reports page in web with PDF/XLSX export |
| T-084 | Purchase register (+ supplier-wise) | 16 | P0 | Review | 100% | Reports page in web with PDF/XLSX export |
| T-085 | Current stock + stock register | 16, 08 | P0 | Review | 100% | Reports page in web with PDF/XLSX export |
| T-086 | Customer & supplier outstanding (with ageing) | 16 | P0 | Review | 100% | Reports page in web with PDF/XLSX export |
| T-087 | Quantity reports (product, monthly, category, total) | 16 | P1 | Review | 100% | Reports page in web with PDF/XLSX export |
| T-088 | HSN summary | 16 | P1 | Review | 100% | Reports page in web with PDF/XLSX export |
| T-089 | Day book, ledger book, cash book, bank book | 17 | P0 | Review | 100% | Reports page in web with PDF/XLSX export |
| T-090 | Trial balance, group summary | 17 | P0 | Review | 100% | Reports page in web with PDF/XLSX export |
| T-091 | Profit & loss (with FIFO closing stock), balance sheet | 17 | P0 | Review | 100% | Reports page in web with PDF/XLSX export |
| T-092 | Bill-wise outstanding, receivables, payables | 17 | P1 | Review | 100% | Reports page in web with PDF/XLSX export |
| T-093 | Registers: voucher, journal, payment, receipt, CN, DN | 17 | P1 | Review | 100% | Reports page in web with PDF/XLSX export |
| T-094 | GST input / output tax reports | 17 | P1 | Review | 100% | Reports page in web with PDF/XLSX export |
| T-095 | Cash flow statement (direct method) | 17 | P2 | Todo | 0% | |
| T-096 | P&L summary report (billing menu shortcut) | 16 | P1 | Review | 100% | Reports page in web with PDF/XLSX export |
| T-097 | Reports page redesign (Akash 17 Dec, sample approved): summary tiles, period chips, search, sort, sticky header, totals row, click a row to open its voucher or ledger | 16, 17 | P0 | Review | 100% | `ReportSummary` builds `meta.summary` from totals; same tiles in web, app and PDF |
| T-098 | Branded report PDF: company header with logo/address/GSTIN, summary boxes, repeating navy header, totals row, signatory, "Page x of y"; Print opens it in the browser | 16, 17 | P0 | Review | 100% | `pdf/reports/generic.blade.php`, `ReportExporter::pdf` |
| T-099 | Formatted report Excel: title block, summary line, navy header, frozen panes, filter, Indian number format, SUBTOTAL totals row, A4 print setup | 16, 17 | P0 | Review | 100% | `ReportSpreadsheet` (PhpSpreadsheet); columns with negatives use a plain signed format |
| T-135 | Report fixes (Akash 18 Dec): app Sales Register "Date-wise" (`group_by=date`) failed with "The selected group by is invalid", now accepted as voucher-wise; summary boxes removed from the web report page, PDF/print and Excel | 16, 17 | P0 | Review | 100% | `Report::normalize` maps `date` → `none`; `meta.summary` stays in the API for the app's summary card |
| T-136 | Report header names the filter: when a report is filtered by party, ledger, product, category or group, the web page, PDF/print and Excel show it ("Party: Abc Ltd") | 16, 17 | P0 | Review | 100% | `meta.filter_labels` from `Report::filterLabels` (company-scoped lookups) |
| T-137 | Voucher view data: `GET /{type}/{id}` returns ledger/product names on lines, bill numbers on allocations, party / cash-bank / main ledger objects and the posted Dr/Cr `entries`, so the app's receipt view no longer shows "-" for the ledger | 22 | P0 | Review | 100% | Receipt and theme redesign wait for Akash's OK on samples |
| T-138 | Receipt / payment / journal PDF redesign (Akash 18 Dec, sample approved): report-style header with logo, "Received from / Paid to", outlined amount box, bill-wise settlement ("Against INV/…"), mode/ref, amount in words, signatory | 19 | P0 | Review | 100% | `pdf/vouchers/ledger_voucher.blade.php`, `VoucherPdf::billNos` |
| T-139 | Web panel theme like the report page (sample approved): soft table headers, striped rows, light totals row, dot section headings, thin accent on dashboard stats; never a box filled with colour | 02 | P0 | Review | 100% | CSS in `filament/theme-head.blade.php`. 22 Dec (Akash: "dark theme means black, not blue"): Dark theme background `#0A0A0A`, top bar and sidebar `#141414`, neutral greys (`ApplyUserTheme`), report totals rows dark grey; blue stays on buttons and links only. Test `DarkThemeTest` |
| T-140 | History (Akash 18 Dec): no History tabs; a **History** item in the ⋮ / More menu of vouchers, clients, suppliers, ledgers, products and groups shows who created, edited, cancelled or deleted it and, for edits, each field's old → new value (voucher lines too). Masters and company settings are now audited (before: vouchers only). Client/supplier History tab replaced by "Sales invoices" / "Purchases" in the menu (sales/purchase register filtered to the party) | 10, 22 | P0 | Review | 100% | `AuditTrail` (presenter), `Audit::saved/deleted`, `HistoryAction`, `GET …/audit`; view `filament/app/audit-history` |
| T-141 | Web Reports menu: four sub-menus (Sales & purchase, Stock, Books & registers, Final accounts); each page shows its reports as chips in small groups instead of one long dropdown | 16, 17 | P0 | Review | 100% | `Reports::SECTIONS`, pages `SalesPurchaseReports`, `StockReports`, `BooksReports`, `FinalAccountsReports`; `Reports::link()` picks the right page |
| T-142 | Fix (Akash 18 Dec): editing a sales/purchase voucher from the web cleared its Sales/Purchase ledger (History showed "Ledger: Sales → —"); an edit that doesn't send it now keeps the existing one. Postings were not affected (empty falls back to the system Sales/Purchase ledger) | 10 | P0 | Review | 100% | `VoucherService::fill`; test in `AuditHistoryTest` |
| T-142 | P&L and Balance Sheet in Tally format and Miracle format (Akash 18 Dec, sample PDFs): two-sided T statement with all options: Detailed/Condensed, Horizontal/Vertical, expand all levels (Tally), percentages, show zero balances, amounts in rupees/thousands/lakhs/crores, gross profit (trading) part, transfer profit to capital (Miracle). Web page, API, PDF/print and Excel | 17 | P0 | Review | 100% | `FinalStatement` (engine), `StatementLayout` (lines), `reports/statement.blade.php`, `pdf/reports/statement.blade.php`, `StatementSpreadsheet`; API `meta.statement`. Groups go to the side of their balance (as in Tally/Miracle). Miracle capital share: equal split between capital ledgers until a share % field exists |
| T-143 | Password self-service (Akash 18 Dec): "Change password" in the user menu of both panels and on the profile page (current / new / confirm, new must differ); "Forgot password?" on the admin login too; every change or reset signs out the app on all devices, is audit-logged and emails the owner "Your Aristo password was changed" | 01 | P0 | Review | 100% | `PasswordActions` (shared by API + web), `ChangePasswordAction`, `PasswordChangedNotification` (queued) |
| T-144 | Sign-up email to the platform admin (Akash 18 Dec): every self sign-up (web or app) emails all super admins the name, business, email, mobile, source (Web / Mobile app + platform/version), plan, time (IST), subscriber ID, total subscribers and a link to the subscriber in the admin panel | 02 | P0 | Review | 100% | `SignupAlert` listens to Laravel's and Filament's `Registered` events; `NewSignupNotification` (queued). Subscribers added by an admin don't send it |
| T-145 | Mobile number required at sign-up and unique across users (Akash 18 Dec): API register, web sign-up, profile (web + `PUT /auth/me`), admin "add subscriber" and group admins | 01 | P0 | Review | 100% | Validation only (no DB unique index, so existing duplicate numbers on live don't block deploy). Message: "This mobile number is already registered." |
| T-146 | Fixes from Akash's 21 Dec list (web + API): (1) web Import from Excel used the "If name already exists" / mode chosen *before* Check file, so switching to "Update it" and pressing Import now still skipped every existing name; it now uses the choice on screen, says how many names exist and what will happen, and shows the result on the page (with a hint when nothing was imported). (2) Import: GSTINs copied with spaces, non-breaking or zero-width characters are cleaned instead of rejected; when State is blank it comes from the GSTIN; State also accepts "24-Gujarat" / "Gujarat (24)"; a deleted product/client with the same name is brought back instead of failing "already exists". (3) Themes: only Light (`aristo`) and Dark (`aristo_dark`); old keys fall back to Light. (4) Dashboard Total Purchase (FY) = the Purchase Register total (it used to subtract debit notes, so 1,57,500 showed against a register of 1,68,000); debit notes and the net figure are in the tile's `sub` | 21, 02 | P0 | Review | 100% | `ImportData::commit`, `MasterImporter`, `GstinValidator::normalize`, `config/billing.php` themes; tests `MasterImportFixesTest` |
| T-147 | Import follow-up (Akash 22 Dec, "Import now not working" with a client file, "check every import"): **root cause: the page's method was named `commit`, and Livewire 4 maps `$wire.commit` to its own `$commit` (a bare refresh), so pressing Import now sent an empty request (200, nothing imported, no message); renamed to `importNow`, plus a test that fails if any view calls a name Livewire reserves.** Also: when some names already exist, the web page and the app now ask right next to the preview: **Import and update N existing** or **Import N new only**, instead of relying on the "If name already exists" dropdown (a skip-only run looked like the button did nothing). API commit accepts `mode` / `on_existing`; a skip-only commit stays `validated`. New end-to-end tests for all four types (clients, suppliers, products, ledgers), both modes and skip → update | 21, 22 | P0 | Review | 100% | `MasterImporter::applyChoices`, `import-data.blade.php`; tests `ImportAllTypesTest`, `MasterImportFixesTest` |

## 7. Dashboard & settings

| ID | Task | Module | Pri | Status | Progress | Notes |
|---|---|---|---|---|---|---|
| T-100 | Dashboard tiles + low stock list + quick actions | 18 | P0 | Review | 100% | Dashboard widgets in web |
| T-101 | Dashboard charts (monthly sales, monthly GST) | 18 | P1 | Review | 100% | Monthly sales + GST charts |
| T-102 | Company settings: GST config, invoice customisation, round-off, negative stock (default No), WhatsApp template | 20 | P0 | Review | 100% | Company profile page: Company / Invoice & GST settings / Logo |
| T-103 | Subscriber data export (ZIP of XLSX + JSON) | 20 | P1 | Done | 100% | App Backup & export button and web Tools → Backup & export |
| T-104 | Queued large exports with download link | 20 | P2 | Todo | 0% | |
| T-105 | Export sales invoices to Tally (XML) | 20 | P1 | Review | 100% | Web Sales invoices → Export to Tally (XML) and `GET /companies/{c}/exports/tally-sales` |
| T-106 | Totals row in every grid and list (web tables, API list `meta.totals`); rule added to docs/STANDARDS.md | 18, 22 | P0 | Review | 100% | Akash 17 Dec. Totals rows on all web tables; meta.totals on list APIs; rule in STANDARDS.md |

## 8. REST API (for Flutter app)

| ID | Task | Module | Pri | Status | Progress | Notes |
|---|---|---|---|---|---|---|
| T-110 | API skeleton: v1 routes, Sanctum, envelopes, error codes, rate limits | 22 | P0 | Review | 100% | Coordinate with app thread; Smoke-tested end-to-end on local MySQL; feature tests in CI |
| T-111 | Auth endpoints (register, login, logout, forgot/reset, me, password, devices, delete-account) | 22 | P0 | Review | 100% | Smoke-tested end-to-end on local MySQL; feature tests in CI |
| T-112 | Lookup endpoints (states, units, gst-rates, templates) | 22 | P0 | Review | 100% | Smoke-tested end-to-end on local MySQL; feature tests in CI |
| T-113 | Companies, FYs, settings, dashboard endpoints | 22 | P0 | Review | 100% | Smoke-tested end-to-end on local MySQL; feature tests in CI |
| T-114 | Masters endpoints (groups, ledgers, clients, suppliers, categories, units, products, stock) | 22 | P0 | Review | 100% | Smoke-tested end-to-end on local MySQL; feature tests in CI |
| T-115 | Voucher endpoints for all 7 types (+ calculate, cancel, duplicate, pdf, share-link) | 22 | P0 | Review | 100% | Smoke-tested end-to-end on local MySQL; feature tests in CI |
| T-116 | Report endpoints (JSON + export) | 22 | P0 | Review | 100% | Same report classes as web; Smoke-tested end-to-end on local MySQL; feature tests in CI |
| T-117 | Tenant-isolation test suite across all endpoints | TESTING §4 | P0 | Review | 100% | tests/Feature/Api/TenantIsolationTest.php |
| T-118 | API docs kept in sync with app repo `docs/API_CONTRACT.md` | 22 | P0 | In progress | 80% | 22-rest-api.md updated; app thread told |
| T-123 | Force app update: admin "App versions" page (mark a version update required), public `GET /app/version-check`, 426 UPDATE_REQUIRED for blocked versions via X-App-Platform/X-App-Version headers, admin API CRUD | 02, 22 | P0 | Review | 100% | Akash 16 Dec; agreed with app thread; app shows the Update page |

## 9. Import

| ID | Task | Module | Pri | Status | Progress | Notes |
|---|---|---|---|---|---|---|
| T-120 | Excel import: clients, suppliers, products, ledgers (templates, preview, errors, commit) | 21 | P0 | Review | 100% | D7: needed before launch; Templates, preview with row errors, valid-only / all-or-nothing, skip/update existing |
| T-121 | Tally XML import (masters) | 21 | P2 | Todo | 0% | |
| T-122 | Tally XML import (vouchers), Excel voucher import | 21 | P2 | Todo | 0% | |

## 10. Launch QA & release

| ID | Task | Module | Pri | Status | Progress | Notes |
|---|---|---|---|---|---|---|
| T-130 | End-to-end manual QA script (TESTING §8) on staging subfolder | TESTING | P0 | Todo | 0% | |
| T-131 | Cross-tenant manual test with two accounts | SECURITY §11 | P0 | Todo | 0% | |
| T-132 | Accounting tie-out: TB balances, P&L = BS difference, GST report = tax ledgers | TESTING §3 | P0 | Todo | 0% | |
| T-133 | Production deploy, smoke test, backup verified | ARCH §3 | P0 | In progress | 70% | Deployed and smoke-tested from server; backup run to verify |
| T-134 | Store listing support URLs (privacy, delete account, support email) live | 01 | P0 | Review | 100% | Privacy /billing/privacy, delete account /billing/delete-account, support email |

## 11. Post-launch backlog (P2)

| ID | Task | Module | Pri | Status | Progress | Notes |
|---|---|---|---|---|---|---|
| T-236 | Nine-heading menu as Akash's list of 24 Dec (web) | 16 | P1 | Review | 100% | `PanelMenu`; items he did not list kept under the closest heading |
| T-237 | Fix: credit / debit note without stock could not be saved on the web; own menu items under Journals | 15 | P0 | Review | 100% | Ledger lines instead of products; re-saving no longer adds GST twice; API `duplicate` fixed the same way |
| T-238 | Purchase reports (supplier, product, month), GST ITC / output registers, stock category register | 16 | P1 | Review | 100% | Web + API; app catalogue in the app repo |
| T-239 | Salesman master, salesman on sales bills, salesman-wise sales report | 16 | P1 | Review | 100% | `salesmen`, `sales-register-salesman`; module 26 |
| T-240 | Delivery challan, proforma invoice, purchase challan | 10 | P1 | Review | 100% | Module 26: a challan moves stock until billed, the bill keeps the challan dates |
| T-271 | Menu headings and sub-headings open and close; Cash book and Bank book under Accounting voucher too (Akash 25 Dec: "Menu should be collapsible, and I can't find bank book menu, and add cashbook menu") | 16 | P1 | Review | 100% | `PanelMenu`; sub-headings start closed, the browser remembers what was opened |
| T-280 | Web menu exactly as Akash's list, new look, one menu open at a time (Akash 25 Dec: "all menus are not as per given by me … look like old theme … only menu item collase at a time"); Data Export Excel; items not in the list under Other; white top bar | 16, 20 | P1 | Review | 100% | `PanelMenu::tree()`, `filament/app/menu`, `ExcelExportActions`. Approved by Akash 25 Dec from pictures, with the report buttons block removed from the report pages |
| T-281 | Ledger report PDF in Traditional and Memo style layouts (Akash 25 Dec, "in ladger report pdf want same two type of traditional(tally) … and memo(miracle)", two sample PDFs): Ledger Book PDF of one ledger prints Standard (as before), Traditional (Date, To/By Particulars, Narration, Vch Type, Vch No., Debit, Credit; Carried Over / Brought Forward page totals; closing balance on the smaller side) or Memo style (Credit Particulars | Debit Particulars, amount-date-type lines with Bill No under bills, opening and closing balances, double-ruled totals). Picked per print (web Reports "PDF layout", API `style`) or company default `ledger_print_style` (web Company settings, API `PUT /settings`). | 17, 19 | P1 | Review | 100% | `App\Pdf\LedgerPdf`, views `pdf/reports/ledger-traditional`, `ledger-memo`; test `LedgerPrintStylesTest`. App repo: APP-RPT-12 (export sheet chips, Invoice design setting). |
| T-282 | WhatsApp bill reminders and chat replies (Akash 26 Dec, "Start building it" for the WhatsApp Cloud API plan): settings per company (Aristo's shared number from `.env` or the business's own number, encrypted), client consent `whatsapp_opt_in`, "Send WhatsApp reminder" on sales bills + daily automatic reminders before / on / after the due date (template with bill PDF and Pay now button), pay page `/pay/{token}` with UPI for the amount due, chat replies BILL / BALANCE / LEDGER / STOP / START, webhook with signature check, message log with delivery status; API reminder endpoint, log, `whatsapp_opt_in` | 33 | P1 | Review | 90% | `app/Domain/WhatsApp`, page Other → WhatsApp, test `WhatsAppTest`. Needs Akash's Meta app, `.env` keys and the approved template (module 33). Not in v1: sales bill by chat, app screens (app repo task), QR "chat with us" on bills |
| T-272 | Export and import every kind of XML (Akash 25 Dec: "Import and export all type of XML"): masters and all 13 kinds of entries, not only sales bills | 20, 21 | P1 | Review | 100% | Web Tools → **Export XML** and **Import XML**; API `exports/books-xml`, `imports` with `type=books_xml`. `BooksXml`, `BooksXmlImporter`, on the Tally sync's own reader, writer and rules. Tested by a round trip into another company (same balances, stock and numbers). Not tried on a real Tally yet |
| T-241 | Stock voucher | 08 | P1 | Review | 100% | Module 26 |
| T-242 | GST expenses voucher, fixed asset GST voucher | 10 | P1 | Review | 100% | Module 26; ITC on / off per voucher; reverse charge not included |
| T-243 | GSTR-1 monthly and IFF, GSTR-3B, GSTR-2A / 2B matching | 27 | P1 | Review | 100% | Replaces T-202. JSON files not yet tried on the GST portal |
| T-244 | Yearly backup, company restore, yearly restore | 20 | P1 | Review | 100% | Replaces T-210. Restore makes a new company, never overwrites |
| T-245 | E-way bill and e-invoice: generate, cancel, register, print, login details | 28 | P1 | Review | 90% | Works with the portals' upload files; not yet tried on the real portals. Direct connection waits for Akash's choice of provider. Replaces T-203, T-204 |
| T-246 | GST tax masters: company can choose its GST rates, including 40% | 09 | P1 | Review | 100% | Rates used in old data are added per company by the migration |
| T-247 | Purchase bill from the supplier's PDF: read, check, save (web + API) | 29 | P1 | Review | 100% | Akash 25 Dec. Any layout with text; scans are refused |
| T-248 | Purchase bill from PDF in the app | 29 | P1 | Review | 100% | App PR 39 (APP-PUR-07) |
| T-266 | Purchase bill from PDF: read bills drawn in pieces (Crystal Reports) and charges below the table | 29 | P1 | Review | 100% | Akash 25 Dec, "Not working for this bill" |
| T-273 | Charges on a purchase bill (loading, forwarding, freight, packing) go to an expense ledger, not to a product: PDF import, purchase form, API | 12, 29 | P1 | Review | 100% | Akash 25 Dec: "charges consider as product, it should goest to charges ladger". `ChargeLedgers`; ledger names are our choice. Bills imported before stay as they are until edited |
| T-274 | Tally sync: a machine (fixed asset ledger) bought together with an expense on one purchase entry came in as a charge, not as an item with GST | 24 | P1 | Review | 100% | Akash 25 Dec: "not showing as item". Bills brought in before are read again when the company is connected to Tally again |
| T-275 | Tally sync: check every bill from Tally and show the ones whose items do not explain the GST | 24 | P1 | Review | 100% | Akash 25 Dec: "make sure this will not happen again" |
| T-278 | Tally sync: entries deleted here but still in Tally were retried forever after connecting again, so nothing went to Tally | 24 | P0 | Review | 100% | Akash 25 Dec: "26 records not sync". Receipts, payments, purchases and journals that Tally numbers itself no longer need attention |
| T-261 | Work with private GitHub repositories: server deploy key, connector download from our own site, fewer CI minutes | 24 | P1 | Review | 90% | Akash 25 Dec. Akash adds the deploy key and switches the repositories |
| T-260 | Import Meesho sales and sales returns (Akash 25 Dec): state-wise merge, returns taken off, B2C small, party "Online Selling Through Meesho", products "Product HSN 6109@5%" | 31 | P1 | Review | 90% | Web + API. Headings are from published guides: check with a real Meesho file. GST 3% (jewellery) must first be added in GST tax masters. App screen not built |
| T-267 | Import the Flipkart sales report (Akash 25 Dec): state-wise, returns taken off by Event Type, party "Online Selling Through Flipkart" | 31 | P1 | Review | 90% | Web + API, checked with a real report. Cash Back Report left out (Akash 25 Dec). App screen not built |
| T-277 | Paid plans with their features (Akash 25 Dec): Basic, Premium, Elite, Ultimate, and Partner for group admins; web, API and app follow the plan; the app never mentions plans; admin edits plans and gives a subscriber a plan | 32 | P0 | Review | 100% | Current subscribers are on Basic until the admin gives them a plan; the admin can give any plan. App: APP-PLN-01 |
| T-200 | Online payment for plans (Razorpay), trials, end dates | 32, 23 | P2 | Todo | 0% | Settle Apple's rule first (module 32) |
| T-201 | Multi-user with roles and permissions (Akash 25 Dec, "Add functionality of Multi users with roles and permission"): the owner adds users, each with a role; web, API and app enforce it | 30 | P0 | Review | 100% | Our choices, not confirmed by Akash: the four starter roles, what stays with the owner, one role for all companies |
| T-276 | Assign companies to users: a user opens only the companies the owner ticks, one or more (Akash 25 Dec) | 30 | P0 | Review | 100% | `company_user`, `User::accessibleCompanies()`. Our choices: a new company is assigned to nobody until ticked; existing users kept all companies. |
| T-279 | One login for companies of several subscribers: add by email (login details mailed, or "you were added"), no password field, mobile required, list of companies after login (Akash 25 Dec) | 30 | P0 | Review | 100% | `account_members`, `User::contextAccount()`, `OpenCompanyController`. Our choices: name and mobile typed by an owner stay in their own list; admins can't be added. |
| T-202 | GSTR-1 report + JSON export, GSTR-3B summary | 16, 23 | P2 | Done | 100% | Done in T-243 |
| T-203 | e-Invoice (IRN/QR) | 23 | P2 | Todo | 0% | |
| T-204 | e-Way Bill | 23 | P2 | Todo | 0% | |
| T-205 | Reverse-charge (RCM) tax posting | 09 | P2 | Todo | 0% | |
| T-206 | Barcode field + scan entry | 07, 23 | P2 | Todo | 0% | |
| T-207 | Thermal printer formats (58/80 mm) | 19, 23 | P2 | Todo | 0% | |
| T-208 | Offline sync API support for app | 23 | P2 | Todo | 0% | |
| T-209 | Contra voucher, stock journal, bank reconciliation | 23 | P2 | Todo | 0% | |
| T-210 | Subscriber self-restore | 20 | P2 | Done | 100% | Done in T-244 |
| T-211 | 2FA for admins | SECURITY | P2 | Todo | 0% | |
| T-212 | Monthly backup restore drill | SECURITY §8 | P2 | Todo | 0% | |

## Progress summary

| Area | P0 tasks | Done | Progress |
|---|---|---|---|
| Setup | 10 | 0 | 0% |
| Foundation | 16 | 0 | 0% |
| Auth & SaaS | 5 | 0 | 0% |
| Masters | 7 | 0 | 0% |
| Vouchers | 7 | 0 | 0% |
| PDF & share | 5 | 0 | 0% |
| Reports | 10 | 0 | 0% |
| Dashboard & settings | 2 | 0 | 0% |
| API | 9 | 0 | 0% |
| Import | 1 | 0 | 0% |
| Launch | 5 | 0 | 0% |
| **Total P0** | **77** | **0** | **0%** |

## Change log

| Date | Change |
|---|---|
| 2026-12-26 | T-282: WhatsApp payment reminders, pay page and chat replies (module 33), off until a company sets them up. |
| 2026-12-25 | T-279: one login works for several subscribers; list of companies after login. |
| 2026-12-25 | T-277: plans Basic, Premium, Elite, Ultimate and Partner (group admins) with their features and limits. |
| 2026-12-25 | T-281: ledger report PDF in Traditional and Memo style layouts, per print or company default. |
| 2026-12-25 | T-280: menu exactly as Akash's list, one open at a time, new look; Data Export Excel. |
| 2026-12-25 | T-276: companies are assigned to users, on web and API. |
| 2026-12-25 | T-278: the Tally sync no longer stops at entries deleted in Aristo. |
| 2026-12-25 | T-275: bills from Tally whose items do not explain their GST are listed under Needs attention. |
| 2026-12-25 | T-274: Tally purchase entries with a fixed asset and an expense show both as items with the right GST rate. |
| 2026-12-25 | T-201: users with roles and permissions on web and API. |
| 2026-12-25 | T-266: supplier bills made with Crystal Reports are read, with loading and forwarding charges. |
| 2026-12-25 | T-273: charges on a purchase bill are booked to an expense ledger, from the PDF and by hand. |
| 2026-12-25 | T-265: QR image upload removed; the payment QR on bills is made from the UPI ID, whose format is now checked. |
| 2026-12-25 | T-222: on / off switch for the GST lookup, for everyone (admin → GST lookup) and per subscriber (admin → Subscribers). |
| 2026-12-25 | T-245: e-way bill and e-invoice (new module 28). |
| 2026-12-25 | T-246: GST tax masters, 40% included (RULES C3, module 09). |
| 2026-12-25 | T-271: collapsible menu, Cash book and Bank book under Accounting voucher. |
| 2026-12-25 | T-272: Export XML and Import XML for masters and every kind of entry; an asset bought with GST on a purchase entry now also comes in through the Tally sync. |
| 2026-12-25 | T-247: purchase bill from the supplier's PDF (module 29), web + API. |
| 2026-12-25 | T-267: import of a month of Flipkart sales less returns (module 31). |
| 2026-12-25 | T-260: import of a month of Meesho sales less returns, one B2C small bill per state (module 31). |
| 2026-12-25 | T-244: yearly backup, company restore and yearly restore (module 20). |
| 2026-12-25 | T-243: GSTR-1 (monthly, IFF, quarterly), GSTR-3B, GSTR-2A / 2B matching, files for the GST portal (module 27). |
| 2026-12-25 | T-239..T-242: salesmen and salesman-wise report, delivery / purchase challan, proforma, stock voucher, GST expense and fixed asset vouchers (module 26). |
| 2026-12-25 | T-236..T-238: new nine-heading web menu, notes without stock work on the web, six new reports. |
| 2026-12-25 | T-231: search in a bank statement, select all shown entries and give them one ledger, before or after saving (web + API). |
| 2026-12-25 | T-231 fix: a statement PDF also opens with its owner password; "Show password" on the password box. |
| 2026-12-25 | T-231: Bank Book menu and bank statement import from PDF (admins only), web + API. |
| 2026-12-25 | T-235: removed the unused `openspout` Excel library (security advisory GHSA-84qc-g7hh-cwgg); Excel import and export use PhpSpreadsheet as before. |
| 2026-12-25 | T-261: ready for private GitHub repositories (deploy key, connector download from our site). |
| 2026-12-25 | T-227: the business owner can unlock a month too (was Aristo admin only). |
| 2026-12-24 | T-230: two-way Tally sync (page, connector API, Windows connector), off until the admin turns it on for a subscriber. |
| 2026-12-24 | T-228: full web text scan; cut-off boxes widened, clearer texts, automatic page scan test and a written rule. |
| 2026-12-24 | T-222: when GST Return Status has no details yet (or is down), the lookup asks GST Verification API with the same RapidAPI key. |
| 2026-12-24 | T-222 fix: the GST lookup called a wrong address on the GST Return Status service; corrected and checked with a real GSTIN. "GST Verification API" added as a third service; answers kept 7 days; a clear message while the service is still collecting a business. |
| 2026-12-24 | T-226: bill/voucher number can be typed or changed. T-227: month-wise locking, unlocked by an admin. |
| 2026-12-24 | T-223: the payment QR on sales bills carries the bill total, so the payment app opens with the amount filled in; also printed when only a UPI ID is saved; not printed on cancelled bills. |
| 2026-12-24 | T-222: Fetch details button on GSTIN fields (web + API `tools/fetch-gstin`), admin page GST lookup for the service and its key. |
| 2026-12-24 | T-218 fix: dropdowns and buttons on web forms show their proper text again instead of `filament-forms::…` keys. |
| 2026-12-24 | T-217 fix 2 (Akash's October file): cash bills import as cash sales with the buyer's name; GST type follows the file (CGST/SGST vs IGST); client and product names match ignoring extra spaces; note when a client's state here differs from the file. |
| 2026-12-24 | T-217 fix: web upload refused real UTF-16 exports ("Choose an .xml file.") because the stored copy is named from the sniffed type (.txt); the page now checks the original file name. |
| 2026-12-24 | T-217: import sales bills from an XML export (Tally layout) with a preview; bills keep their numbers, existing numbers skipped. |
| 2026-12-24 | T-216: header and footer fixed on every page of invoice, report and voucher PDFs; totals on the last page sit on the footer; "Page X of Y" and "Continued on next page". |
| 2026-12-22 | T-214: line Amount (before GST) is editable on web bills and the rate is worked back from it (4 dp), so a line can be rounded; `GstCalculator::rateForTaxable`. |
| 2026-12-22 | T-148: every date field on the web (bill and voucher dates, reference/bill/cheque date, list filters, report From/To, export dialog, Books begin from) can be typed as DD-MM-YYYY as well as picked from the calendar button. Short forms work (`5/1/26`, `05012026`, `5-1` = this year); a date that does not exist (31-02) shows a message and is refused on save. New field `DateInput`. |
| 2026-12-22 | T-215: every sales bill needs a customer (web form + API create/edit, clear message); cash customer name/mobile fields removed from the web form; old bills without a customer still open. |
| 2026-12-22 | T-147: web Import now did nothing because the method was named `commit` (Livewire 4 reserves it); renamed `importNow`. Import asks "update existing" or "new only" beside the preview (web + app); API commit takes `mode`/`on_existing`; tests for every import type. |
| 2026-12-21 | T-213 format labels renamed so no picker or marketing text uses another software's brand: invoice designs "Traditional (boxed, A4)" and "Memo style (A4)", P&L / Balance Sheet "Standard T-format" and "Amount-first T-format", home headline "GST billing and double-entry accounting". Codes unchanged. XML export renamed "Export sales (XML)", file `Sales-XML-…`; API route unchanged. |
| 2026-12-21 | T-146: web import uses the on-screen skip/update choice and explains the result; import cleans copied GSTINs, takes State from the GSTIN, accepts "24-Gujarat", restores deleted names; only Light and Dark themes; dashboard Total Purchase matches the Purchase Register (debit notes in `sub`). |
| 2026-12-18 | T-140 history in a menu with who/what/old → new for vouchers and masters (masters now audited); T-141 Reports menu split into four sub-menus with report chips. |
| 2026-12-18 | T-142 Tally and Miracle formats (with options) for Profit & Loss and Balance Sheet on web, API, PDF and Excel; API returns `meta.statement` (two-sided layout) and accepts `style, detail, layout, expand, percent, show_zero, scale, gross_profit, profit_to_capital`. |
| 2026-12-18 | T-143..T-145: change password in the web user menu + profile, forgot password on the admin login, "password changed" email, sign-up email to super admins, mobile required + unique. |
| 2026-12-18 | T-138 receipt/payment/journal PDF redesign and T-139 web theme (report-page look on every screen; colour only on accents, never a filled box). Akash approved both samples. |
| 2026-12-18 | T-135..T-137: app Sales Register "Date-wise" error fixed (`group_by=date` accepted); summary boxes removed from the web report page, PDF/print and Excel; reports filtered by party/ledger/product/category/group name it in the header (`meta.filter_labels`); voucher detail API returns names (lines, allocations' bill numbers, party, cash/bank, entries). |
| 2026-12-17 | T-097..T-099 reports redesign (Akash approved the sample): new web report page, branded PDF and formatted Excel for all reports. API adds `meta.summary` (headline tiles) and `meta.row_count`; customer-wise sales rows carry `ledger_id` for drill-down. |
| 2026-12-16 | Two more sales invoice designs: **Tally format** and **Miracle format** (A4), matching sample prints Akash sent. Pick them as the company default, per invoice, or under "PDF in another design"; the app lists them from `GET /invoice-templates`. Design list now lives in `App\Pdf\InvoiceDesigns`. The samples' Buyer's Order No., Other References and Terms of Delivery boxes print empty (no such invoice fields yet). |
| 2026-12-16 | T-105 Export sales invoices to Tally (XML): web Sales invoices → Export to Tally (XML) (From, To, Tally voucher type) and `GET /companies/{c}/exports/tally-sales`. Posted sales invoices in the range become Tally Item Invoice vouchers built from their ledger entries, with the units, groups, ledgers and stock items they use; UTF-16 file like Tally's own export. Sample in `docs/samples/tally-sales-sample.xml`. |
| 2026-12-16 | Web forms fill PAN from the GSTIN as it is typed or pasted (company create/edit, ledgers, clients, suppliers, quick add party in vouchers). Only a new valid GSTIN fills it; a hand typed PAN stays until the GSTIN changes (`GstinPan`). |
| 2026-12-16 | Deploy fix: the cron deploy could not find composer (cron PATH has no `/usr/local/bin`), so every deploy since 2026-12-15 skipped `composer install` and live packages stayed old. `deploy/hostinger-deploy.sh` now adds the usual composer folders to PATH, tries `composer`, `composer2` and `composer.phar`, and stops before touching the code (logged once per commit) if none is found. |
| 2026-12-16 | Web/app parity 4: company data ZIP (module 20) built on the server for the app's Backup & export button, which called an endpoint that did not exist: `POST /companies/{c}/backup-export`, `GET /exports/{id}`, signed 24 hour download link. Web: Tools → Backup & export. |
| 2026-12-16 | Web/app parity 3: financial year picker on the web (profile menu → Financial year, shown under the company name). The dashboard, voucher lists (Financial year filter), reports with no dates picked and the numbering page open in that year (`WorkingYear`, kept per company in the session). Report exports now keep the group and year filters. |
| 2026-12-16 | Web/app parity 2: web profile gets business name, mobile, plan and Delete account; client/supplier pages get History and Outstanding tabs and a New invoice/purchase button (opens with the party filled in); groups link to their ledgers, the group summary report and Add sub-group; Ledgers list filters by group; Products filter Low stock only and a Low stock widget on the dashboard; voucher History on every voucher; Delete company (only while it has no vouchers). Fixed: deleting a company (app or API) failed with a server error on MySQL because its default groups, ledgers and opening stock blocked it; `CompanyActions::delete` now removes them in order. Rules in `ProfileActions` (API and panel). API: `PUT /auth/me` now saves `business_name`; the user object adds `business_name` and `plan {code, name, limits}`, which the app already reads. |
| 2026-12-16 | Web/app parity: web panel gets Tools → Invoice & voucher numbering (voucher series list, create, edit, default, next number). Series rules moved to `VoucherSeriesActions`, used by the API and the panel; a duplicate series name is now a 422, not a server error. |
| 2026-12-16 | Smoke-test fixes: product edit now shows the saved GST % (T-058); a Regular (GST registered) company now needs a GSTIN on the web form and in `CompanyActions` (T-050). |
| 2026-12-15 | B3: REST API (all endpoints), 35 reports with PDF/XLSX export, dashboard, 3 invoice formats + voucher PDFs, share links, Excel master import, email verify/reset pages, API + tenant-isolation tests. |
| 2026-12-15 | B1–B2: Laravel skeleton, schema, domain core (GST, posting, FIFO, numbering, bill-wise, audit). |
| 2026-12-15 | Recorded Akash's decisions D1–D9 (D6: all 3 invoice formats at launch, T-071 → P0); Excel import (T-120) moved to P0. |
| 2026-12-15 | Added T-011 (protect /billing from main-site deploy). |
| 2026-12-15 | Initial task list created from client spec + Akash's answers (docs only, no development). |
