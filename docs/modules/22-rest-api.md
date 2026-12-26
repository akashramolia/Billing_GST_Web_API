# 22 — REST API (contract for the Flutter app)

The web repo is the **source of truth** for the API. The Flutter repo (`billing_gst_app`, `docs/API_CONTRACT.md`) mirrors this file. Change both together.

## 1. Basics
- Base URL: `https://aristo.org.in/billing/api/v1`
- JSON only: `Accept: application/json`, `Content-Type: application/json` (multipart for uploads).
- Auth: `Authorization: Bearer <token>` (Sanctum personal access token, one per device).
- Company-scoped resources nested under `/companies/{company}`; another account's company → **404**.
- Financial year: `?fy=2026-27` or `?financial_year_id=` on reads; writes derive FY from the voucher date.
- Types: ids integers; money **strings** with 2 dp (`"1180.00"`); quantity strings 3 dp; rate strings up to 4 dp; dates `YYYY-MM-DD`; timestamps ISO 8601 UTC.
- Server is authoritative for GST math, numbering, postings. Use `.../calculate` for previews.
- Idempotency: voucher creates accept `client_uuid` (UUID v4). Replaying the same uuid returns the existing voucher with `200` (first create → `201`).

## 2. Envelopes
Success: `{ "data": ..., "meta": { ... } }`. Paginated `meta`: `{ "current_page", "per_page", "total", "last_page" }`. List params: `page`, `per_page` (≤100, default 25), `search`, `sort` (e.g. `-date`), plus filters.
Error: `{ "message": "...", "code": "UNBALANCED_VOUCHER", "errors": { "field": ["..."] } }` — `errors` only on 422. Codes used: `VALIDATION_FAILED, UNAUTHENTICATED, FORBIDDEN, NOT_FOUND, CONFLICT, RATE_LIMITED, UNBALANCED_VOUCHER, FY_LOCKED, FY_NOT_FOUND, LEDGER_IN_USE, PRODUCT_IN_USE, GROUP_IN_USE, DUPLICATE_BILL, RETURN_QTY_EXCEEDED, ACCOUNT_SUSPENDED, EMAIL_NOT_VERIFIED, NOT_AVAILABLE, ROLE_FORBIDDEN, COMPANY_NOT_FOUND, USER_INACTIVE, ROLE_IN_USE`.
HTTP: 200, 201, 204, 401, 403, 404, 409, 422, 429, 500.

## 3. Endpoints

### Auth & profile
| Method | Path | Notes |
|---|---|---|
| POST | `/auth/register` | name, business_name, email, mobile (required, 10 digits, unique: "This mobile number is already registered."), password, password_confirmation, device_name → `{token, user}` |
| POST | `/auth/login` | email, password, device_name → `{token, user}` |
| POST | `/auth/logout` | revokes current token |
| POST | `/auth/forgot-password` | email |
| POST | `/auth/reset-password` | token, email, password, password_confirmation |
| POST | `/auth/email/resend` | resend verification |
| GET/PUT | `/auth/me` | profile. PUT is partial: name, mobile, theme, business_name (renames the account). The user object includes `business_name` and `unavailable` (what the app leaves out for this account, module 32; the plan itself is never sent). `theme` is one of aristo (default, shown as Light) or aristo_dark (Dark); older stored keys come back as aristo; returned in the user object everywhere and shared with the web panels |
| PUT | `/auth/password` | current_password, password, password_confirmation. Other tokens revoked; owner gets a "password changed" email |
| GET | `/auth/devices` · DELETE `/auth/devices/{id}` | tokens |
| POST | `/auth/delete-account` | password → account scheduled for deletion (30 days), tokens revoked |
| POST | `/auth/impersonation/end` | only with an impersonation token: revokes it (422 `NOT_IMPERSONATING` otherwise) |

The user object (login, register, `/auth/me`) also has `is_platform_admin` (bool) and `impersonator` (`{id, name}` while the token is an admin impersonation, else null). A platform admin has `account: null`.

### App version / force update (T-123)
Every app request should send `X-App-Platform: android|ios` and `X-App-Version: 1.2.0` (version name, no +build). If the admin marked that version "update required", any API call (auth included, `/admin/*` excluded) returns **426** `{code: "UPDATE_REQUIRED", message, store_url, latest_version}`. Requests without the headers, and versions not listed, are not blocked.

| Method | Path | Notes |
|---|---|---|
| GET | `/app/version-check` | no auth; `?platform=android\|ios&version=1.2.0` → `{update_required, latest_version, store_url, message}`. Call at startup and on resume |
| GET | `/admin/app-versions` | admin → `[{id, platform, version, update_required, is_latest, store_url, message, created_at}]` |
| POST | `/admin/app-versions` · PUT/DELETE `/admin/app-versions/{id}` | platform, version, update_required?, store_url? (https), message? |

### Changes 17 Dec (T-059, T-069, T-075, T-076, T-106, T-04A)
- `GET /companies/{c}/ledgers/{id}/balance?as_of=YYYY-MM-DD` (or `date=`) → `{balance (signed, + = Dr), amount, balance_type: "Dr"|"Cr", dr_cr}`. Ledger/client/supplier list rows also have `balance` + `balance_type` (closing).
- `DELETE /companies/{c}/{type-path}/{id}` and `DELETE /companies/{c}/vouchers/{id}` → 204. 422 with `FY_LOCKED`, `VOUCHER_HAS_NOTES` or `BILL_HAS_ADJUSTMENTS` when refused.
- Payment QR (T-265): sales invoice PDFs print a "Scan to pay" QR made from the `upi_id` setting with the bill total filled in. `upi_id` must look like `name@bank` (422 otherwise). The QR image upload is gone: `POST /companies/{c}/invoice-qr` answers 422 with a message for old app versions, and `invoice_qr_url` is no longer returned.
- PDF without `format` uses the invoice's own design if one was picked, else the company `invoice_template`. New vouchers store `template: null` unless a design is sent.
- `meta.totals` on lists: vouchers `{count, amount, taxable, tax}` (posted only), ledgers/clients/suppliers `{count, debit, credit}` (closing balances), products `{count, stock_value}`, admin accounts `{count, companies, users}`, admin admins `{count, accounts}`.
- Group admins: user object `admin_role: "super"|"group"|null` (`is_platform_admin` true for both). A group admin's `/admin/accounts*` and `/admin/stats` only cover their own subscribers (others 404). Super only: `/admin/plans*`, `/admin/app-versions*`, `GET/POST /admin/admins`, `PUT /admin/admins/{id}` {name, mobile, is_active}, `PUT /admin/accounts/{id}/admin` {admin_id|null}. Subscriber rows have `admin: {id,name}|null`; super may pass `admin_id` on `POST /admin/accounts`.

### Changes 24 Dec (T-226, T-227)
- All voucher bodies accept `voucher_number` (optional; create: empty = automatic, edit: missing = unchanged). 422 `DUPLICATE_NUMBER` or `VALIDATION_FAILED` with `errors.voucher_number`.
- Voucher objects have `month_locked` (bool). Create, edit, cancel and delete in a locked month → 422 `MONTH_LOCKED`.
- `GET /companies/{c}/month-locks?financial_year_id=` (or `fy=`; default current year) → `[{month: "2026-12", label, is_locked, locked_by, locked_at, sales_count, vouchers_count}]`, `meta {fy, can_unlock, unlock_hint, totals {count, locked, sales, vouchers}}`.
- `POST /companies/{c}/month-locks` {month} locks; `DELETE /companies/{c}/month-locks/{month}` unlocks (422 `MONTH_UNLOCK_NOT_ALLOWED` unless `can_unlock`). Both return the list again.
- Admin: `GET /admin/accounts/{id}/month-locks` → `[{id, company_id, company_name, month, label, locked_by, locked_at}]`; `DELETE /admin/accounts/{id}/month-locks/{lockId}` → 204. Group admins: own subscribers only.

### Changes 24 Dec (T-230, Tally sync, module 24)
- Voucher detail: `managed_in_tally` (bool): made in Tally while the Tally sync is on. Show it without Edit, Cancel and Delete; those calls answer `422 MANAGED_IN_TALLY`.
- Voucher lines: `is_other_charge` (bool): a charge after tax on a bill from Tally (freight, TDS). No product, `taxable_amount` 0, the amount (can be negative) is in `line_total`, the name in `description` / `ledger_name`.
- `is_purchase_charge` (bool, T-273): loading, freight and the like on a purchase bill, booked to an expense ledger: no product, amount before GST in `taxable_amount`, with GST. Send it on `POST`/`PUT /purchases` as an item `{ledger_id, amount, gst_rate, description, hsn_sac}` without `product_id`; the ledger must be an expense ledger (422 otherwise). An edit must send these lines back, or they are removed.
- `/tally-connector/*` is for the Windows connector only (module 24).

### GST tax masters (T-246), under `/companies/{company}/gst-rates`
`GET ?active=1` → `[{id, rate: "18.00", name, is_active}]`; `POST` / `PUT /{id}` `{rate, name, is_active}`; `DELETE /{id}` (422 `GST_RATE_IN_USE` when used). Use this list for GST % pickers; the old `GET /gst-rates` only gives the list a new company starts with.

### E-way bills and e-invoices (T-245, module 28), under `/companies/{company}`
- `GET eway-bills?status=`, `GET eway-bills/pending?all=1` (bills with goods without a number; each has `problems` and `eway_bill`; without `all` only above `meta.above`)
- `POST eway-bills` `{voucher_id, transport_mode 1-4, distance_km, vehicle_no, vehicle_type R|O, transporter_id, transporter_name, transport_doc_no, transport_doc_date, sub_type, sub_type_text}` saves the transport details (again = change)
- `POST eway-bills/file` `{voucher_ids}` → the portal's JSON file; 422 `PORTAL_FILE_PROBLEMS` lists what to correct
- `POST eway-bills/{id}/number` `{number, generated_at?, valid_until?}`, `POST eway-bills/{id}/cancel` `{reason 1-4, note?, cancelled_at?}`, `GET eway-bills/{id}/pdf`
- `GET e-invoices?status=`, `GET e-invoices/pending`, `POST e-invoices/file` `{voucher_ids}`, `POST e-invoices/import` (multipart `file`) → `{added, skipped[]}`, `POST e-invoices` `{voucher_id, irn, ack_no?, ack_at?, signed_qr?}`, `POST e-invoices/{id}/cancel`
- `GET portal-logins`, `PUT|DELETE portal-logins/{eway|einvoice}` `{username, password}`; the password is never returned
- Registers: reports `eway-bill-register`, `e-invoice-register`. Their rows, and the rows of `gstr-1`, `gstr-2a`, `gstr-2b`, carry `voucher_type`. Vouchers carry `e_invoice` and `eway_bill`. Changing a bill with one gives 422 `HAS_EINVOICE` / `HAS_EWAY_BILL`.

### Backup and restore (T-244, module 20), under `/companies/{company}`
`POST /backup-export` takes an optional `financial_year_id` for a yearly backup. `POST /restores` multipart `file` (ZIP) → `{id, status: checked, kind: company|year, year, company, gstin, name (suggested), made_at, vouchers, ledgers, products}`. `POST /restores/{id}/start {name}` → 202. `GET /restores/{id}` until `status` is `done` (`company_id`) or `failed` (`error`).

### GSTR-2A / 2B files (T-243, module 27), under `/companies/{company}/gst-statements`
`GET` lists the uploaded months. `POST` multipart `kind=2a|2b`, `file`, optional `month=YYYY-MM` (used when the file names none) → `{id, kind, month, file_name, lines_count}`; replaces the same month. `DELETE /{id}`. The comparison is the report `gstr-2a` / `gstr-2b`.

### Purchase bill from PDF (T-247, module 29), under `/companies/{company}/purchases/from-pdf`
Nothing is stored before `save`; the app keeps the draft and sends it back.
- `POST /` multipart `file` (PDF): `data` = draft: `client_uuid`, `supplier {name, gstin, address, pincode}`, `bill_no`, `bill_date`, `date`, `items[] {name, bill_name, description, hsn_sac, unit_id, charge, ledger, qty, rate, discount_pct, gst_rate}` (`charge` true: booked to the expense ledger named in `ledger`; null = the one that fits), `printed {total, igst, cgst}`, `buyer_gstins`; `meta.check` = `lines[] {taxable, tax, total, product_id, ledger_id, ledger_name}` (the last two for a charge; `ledger_id` null = added on save), `totals {qty, taxable, cgst, sgst, igst, round_off, total}`, `matches` (true / false / null = no total printed), `supplier_id`, `problems[]` (stop the save), `warnings[]`, `voucher_id` (already in the books). `product_id` / `supplier_id` null = added on save.
- `POST /check` the changed draft: same answer.
- `POST /save` the draft: the purchase (201; 200 when that `client_uuid` is already saved). Error codes: `BILL_SCANNED`, `BILL_LOCKED`, `BILL_UNREADABLE`, `BILL_EMPTY`, `DUPLICATE_BILL`, `VALIDATION_FAILED`.

### Bank statements (T-231, module 25), under `/companies/{company}/bank-statements`
Only while an admin has the subscriber open (impersonation token); everyone else gets `403 FORBIDDEN`. Show the option when the user object has `can_import_bank_statements: true`.

| Method | Path | Notes |
|---|---|---|
| GET | `` | Earlier statements; `meta.accounts` = bank ledgers to choose from, `meta.totals` |
| POST | `` | Multipart: `ledger_id`, `file` (PDF, 10 MB), `password` (optional) → 201. `status: "locked"` = ask for the password |
| GET | `/{id}` | Statement with its lines and totals |
| POST | `/{id}/password` | `password`; wrong → `422 PDF_PASSWORD_WRONG` |
| PUT | `/{id}/lines/{line}` | `counter_ledger_id` (null = Suspense A/c), `selected` |
| PUT | `/{id}/lines` | Many at once: `line_ids[]` with `counter_ledger_id` (also moves saved entries) or `selected`; `meta.result` = `changed`, `skipped` (not going to be saved), `failed` (reason in the line's `error`) |
| POST | `/{id}/commit` | Saves the ticked lines; `meta.result` = `imported`, `failed`, `suspense` |
| DELETE | `/{id}` | Drops a statement that is not saved |

Other codes (422): `STATEMENT_UNREADABLE`, `STATEMENT_SCANNED`, `STATEMENT_EMPTY`, `STATEMENT_GONE`, `IMPORT_RUNNING`. The Bank Book itself is the `bank-book` report.

### Users and roles (T-201, module 30), owner only, no company in the path

User object of `/auth/me` and login gains `is_owner`, `role: {id, name}|null` (null for the owner) and `permissions: {area: [actions]}` (complete for the owner). Areas and actions: `App\Domain\Access\Permissions::AREAS`, also in `meta.areas` of `GET /roles`.

| Method | Path | Notes |
|---|---|---|
| GET | `/users` | `{id, name, email, mobile, is_owner, is_active, role, companies: [{id, name}]}` (`companies` is empty for the owner, who opens all); `meta.totals {count, active}` |
| POST | `/users` | `name, email, mobile, account_role_id, company_ids` (one or more). A new email gets a login and a mail with a generated password; a known one a mail that they were added |
| PUT | `/users/{id}` | any of `name, mobile, account_role_id, company_ids, is_active`; 422 for the owner |
| DELETE | `/users/{id}` | 204; ends their access to this account, their login stays |
| POST | `/users/{id}/password-link` | emails a link to set a new password |
| GET | `/roles` | `{id, name, permissions, users_count}`; `meta.areas [{key, group, label, actions: [{key, label}]}]` |
| POST, PUT | `/roles`, `/roles/{id}` | `name, permissions`; other actions of an area add `view` |
| DELETE | `/roles/{id}` | 204; 422 `ROLE_IN_USE` while a user has it |

- `GET /companies` lists the companies the user may open, of every subscriber they work for. Each has `business_name` and `access {is_owner, role, permissions, unavailable}` for that company; use it, not the same keys of `/auth/me`, which speak for the user's own account (or the first they work for). 404 `COMPANY_NOT_FOUND` on any other company: reload the list (T-279).
- `tools/fetch-gstin` and `GET /reports` take an optional `company_id`: the plan and role of that company count.
- 403 `ROLE_FORBIDDEN`: the role does not allow it (any company route, `POST /companies`, business name, delete account).
- 403 `USER_INACTIVE` on login, 401 `USER_INACTIVE` with an old token: the owner turned the login off.
- `balance`, `balance_type` and the debit/credit totals of masters are left out when the role may only pick names. `/vouchers`, bill payments and `/reports` list only what the role may view.
- `can_unlock` of month locks is false for everyone but the owner.

### Admin (platform admins only; 403 `FORBIDDEN` for anyone else and for impersonation tokens) — T-049
| Method | Path | Notes |
|---|---|---|
| GET | `/admin/stats` | `{tiles: [{key, label, value}]}`; value is a string |
| GET | `/admin/accounts` | `?search=&status=active\|suspended&deletion_requested=1&page=&per_page=` → paginated `[{id, name, email, mobile, plan:{id,name}, status, companies_count, users_count, created_at, deletion_requested_at}]` |
| GET | `/admin/accounts/{id}` | same + `users[{id,name,email,email_verified_at,last_login_at}]`, `companies[{id,name,gstin,state_name,created_at}]`, `vouchers_count` |
| POST | `/admin/accounts` | name, business_name, email, mobile?, password?, plan_id? → 201 detail. Owner email verified; no password → set-password email |
| POST | `/admin/accounts/{id}/suspend` | reason? → detail (all subscriber tokens revoked) |
| POST | `/admin/accounts/{id}/reactivate` | → detail |
| POST | `/admin/accounts/{id}/impersonate` | → `{token, expires_at, user}`; 2 h token for the owner; 422 if suspended/deletion requested |
| GET | `/admin/plans` | `[{id, code, name, price, interval, limits, is_active, is_default, sort, accounts_count}]` |
| POST | `/admin/plans` · PUT `/admin/plans/{id}` | code (create only), name, price, interval (month/year/none), audience (create only: subscriber/group_admin), limits (`{max_companies, max_users, max_subscribers, features}`), is_active, sort |

### Global lookups (no company)
`GET /states`, `GET /units`, `GET /gst-rates`, `GET /invoice-templates`, `GET /import-templates/{type}` (xlsx), `POST /tools/validate-gstin`.

### Fetch details from a GSTIN (T-222, signed in, no company)
| Method | Path | Notes |
|---|---|---|
| GET | `/tools/fetch-gstin` | `{available}`: show the Fetch button only when true (a key is saved and the lookup is on for everyone and for this subscriber) |
| POST | `/tools/fetch-gstin` | `{gstin}` → `{gstin, name, legal_name, trade_name, status, is_active, address, city, pincode, state_id, pan}`; any field except `gstin`, `is_active` and `pan` can be null. `name` = trade name, else legal name |

Errors are 422 with `code`: `VALIDATION_FAILED` (format or check digit), `GSTIN_NOT_FOUND`, `GSTIN_LOOKUP_NOT_READY` (the service is collecting the details; try again in a minute), `GSTIN_LOOKUP_OFF` (no key, or turned off), `GSTIN_LOOKUP_UNAVAILABLE` (service down, key refused or allowance used up), `GSTIN_LOOKUP_LIMIT` (over 10 a minute or 30 a day for the account). Nothing is saved: the user checks the form and saves as usual.

### Companies & setup
| Method | Path |
|---|---|
| GET, POST | `/companies` |
| GET, PUT, DELETE | `/companies/{company}` (PUT is partial: send only the fields to change) |
| POST | `/companies/{company}/logo` (multipart `logo`: png/jpg/webp ≤ 1 MB) · GET same path returns the image (auth); `logo_url` in the company resource points here |
| GET, PUT | `/companies/{company}/settings` (partial). Keys: round_off, allow_negative_stock, rates_include_tax, invoice_template, ledger_print_style (standard|tally|miracle, ledger report PDF layout, T-281), invoice_copies, invoice_terms, show_discount_column, show_hsn, default_sales_ledger_id, default_purchase_ledger_id (used when a sales/purchase voucher has no main_ledger_id), bank_details, upi_id, whatsapp_message, signatory. Also accepts and returns the company column gst_registration_type |
| GET, POST | `/companies/{company}/financial-years` · POST `.../{fy}/lock` · `.../{fy}/unlock` |
| GET, POST, PUT | `/companies/{company}/voucher-series[/{id}]` |
| GET | `/companies/{company}/dashboard?fy=` |

### Masters (all under `/companies/{company}`)
| Resource | Routes |
|---|---|
| Groups | `GET, POST /groups` · `GET, PUT, DELETE /groups/{id}` · `GET /groups/{id}/summary` (`?tree=1` on index) · `GET /groups/{id}/audit` |
| Ledgers | `GET, POST /ledgers` · `GET, PUT, DELETE /ledgers/{id}` · `GET /ledgers/{id}/statement` · `GET /ledgers/{id}/balance?date=` · `GET /ledgers/{id}/outstanding-bills` · `GET /ledgers/{id}/audit` |
| Clients | `GET, POST /clients` · `GET, PUT, DELETE /clients/{id}` · `GET /clients/{id}/history` (their vouchers) · `GET /clients/{id}/audit` (change history) · `GET /clients/{id}/outstanding` (id = ledger id) |
| Suppliers | same as clients under `/suppliers` |
| Categories | `GET, POST /categories` · `PUT, DELETE /categories/{id}` |
| Units (company) | `GET, POST /units` · `PUT, DELETE /units/{id}` |
| Products | Fields include `description` (printed under the item name on invoices; empty optional numbers = 0). `GET, POST /products` (filters: search, category_id, gst_rate, active, low_stock=1 → stock ≤ min_stock_alert, same paginated envelope) · `GET, PUT, DELETE /products/{id}` · `GET /products/{id}/stock-ledger` · `GET /products/{id}/audit` |
| Stock | `GET /stock?as_of=` |

### Vouchers (all under `/companies/{company}`)
Per-type endpoints (preferred by the app):

| Type | Base path | Extra routes |
|---|---|---|
| Sales invoice | `/sales-invoices` | `POST /calculate`, `/{id}/cancel`, `/{id}/duplicate`, `GET /{id}/pdf`, `POST /{id}/share-link`. `party_ledger_id` is required on create and edit (422 "Choose a customer for this sales bill.", T-215); `calculate` works without it. |
| Purchase | `/purchases` | calculate, cancel, duplicate, pdf |
| Receipt | `/receipts` | cancel, pdf, share-link |
| Payment | `/payments` | cancel, pdf |
| Journal | `/journals` | cancel, pdf |
| Credit note | `/credit-notes` | calculate, cancel, pdf, share-link |
| Debit note | `/debit-notes` | calculate, cancel, pdf |
| Delivery challan, proforma, purchase challan | `/delivery-challans`, `/proforma-invoices`, `/purchase-challans` | calculate, cancel, pdf, share-link; list filter `open=1` (not billed yet); `billed_in` in the answer |
| Stock voucher | `/stock-vouchers` | cancel, pdf; `reason` and items `{product_id, direction: in\|out, qty, rate?}` |
| GST expense, fixed asset | `/gst-expenses`, `/fixed-assets` | calculate, cancel, pdf; items `{ledger_id, amount (before GST), gst_rate, hsn_sac?, description?}`, `party_ledger_id` or `cash_bank_ledger_id`, `itc_eligible` |
| Bill from challans | `POST /vouchers/bill-payload` `{voucher_ids: []}` | unsaved sales or purchase bill with `source_voucher_ids`; send it to `/sales-invoices` or `/purchases` |
| Salesmen | `/salesmen` GET (`active=1`, `search`), POST, PUT, DELETE | `{name, mobile, is_active}`; `salesman_id` on sales bills, challans, proformas |

Each base path: `GET` (list; filters `from`, `to`, `fy`, `party_id`, `status`, `search`), `POST` (create), `GET /{id}`, `PUT /{id}` (edit). **No DELETE.**
Generic: `GET /vouchers?type=&from=&to=` (Day-Book style list), `GET /vouchers/{id}/history` (audit).

**History / audit (T-140).** `GET /vouchers/{id}/history` and the masters' `GET …/{id}/audit` return, newest first:
`[{id, event: created|updated|cancelled|deleted, event_label: "Created"|"Edited"|…, user, user_id, at (ISO 8601), ip, summary ("Rate, Narration changed"), changes: [{field, label, from, to}], old, new}]`.
`changes` lists only fields that really changed, with display values (names instead of ids, dates `d-m-Y`, Yes/No); voucher lines are compared by position (`label` "Line 2", "Line 3 added", "Line 1 removed"; value like `Cement: 3 × 350.00 + GST 18% = 1,239.00`; money fields use Indian grouping). `old`/`new` are the raw snapshots. Saves that change nothing are not logged. Masters (ledgers, clients, suppliers, products, groups, company and its settings) are logged from 18 Dec 2026; vouchers since launch.
`GET /{id}` (and create/edit/cancel responses) also return names for display: `party {id, name, gstin, mobile, state_code}`, `cash_bank_ledger {id, name}`, `main_ledger {id, name}`, `place_of_supply {id, name, code}`, `original_voucher {id, voucher_number, date}`; each item has `product_name`, `ledger_name`, `unit_code`, and each allocation `bill_no`; `entries: [{ledger_id, ledger_name, debit, credit}]` are the posted Dr/Cr lines (T-137).
`POST /{id}/duplicate` returns a pre-filled unsaved payload. `POST /{id}/cancel` body `{reason}`.
`GET /{id}/pdf?format=classic|modern|compact|tally|miracle&copy=original|duplicate|triplicate` → `application/pdf`.

**Sales invoice create body (example):**
```json
{
  "client_uuid": "8b0f7c1e-3a5d-4f0e-9a51-1d2b9e0c7a10",
  "series_id": 1,
  "date": "2026-12-20",
  "party_ledger_id": 45,
  "place_of_supply_state_id": 24,
  "reverse_charge": false,
  "credit_days": 30,
  "sales_ledger_id": 7,
  "template": "classic",
  "narration": "",
  "items": [
    { "product_id": 12, "description": null, "qty": "10.000", "rate": "100.00", "discount_pct": "0.00", "gst_rate": "18.00" }
  ]
}
```
Response `data` includes computed `voucher_number`, line taxes, `taxable_total`, `cgst_total`, `sgst_total`, `igst_total`, `round_off`, `grand_total`, `status`, `is_interstate`, `amount_in_words`.

**Receipt create body:** `{client_uuid, date, cash_bank_ledger_id, payment_mode, reference_no, cheque_no, cheque_date, narration, lines: [{ledger_id, amount, allocations: [{type: "against"|"advance"|"on_account", bill_reference_id?, amount}]}]}`. Payment mirrors it.

**Journal create body:** `{client_uuid, date, narration, lines: [{dr_cr: "dr"|"cr", ledger_id, amount, narration}]}`.

`items` and `lines` are the same field: the server accepts either name for every voucher type. `bill_reference_id` is the `id` returned by `GET /clients/{id}/outstanding` (or `/suppliers/{id}/outstanding`, `/ledgers/{id}/outstanding-bills`).

**Share link:** `POST /{type}/{id}/share-link` → `{id, url, expires_at, message, whatsapp_url}`. `url` is public (`/billing/s/{token}`), streams the PDF, expires after 7 days, `410` when expired, revoked or cancelled. Revoke: `DELETE /companies/{company}/share-links/{id}`.

**WhatsApp (module 33, T-282):** `POST /companies/{company}/sales-invoices/{id}/whatsapp-reminder` sends a payment reminder now (bill PDF, amount due, Pay now button) → `201 {data: message}`; `422 WHATSAPP_REMINDER_REFUSED` with the reason (not set up, no mobile, no consent, no bill-wise tracking, nothing due, cancelled), or `422` with `data.status` `failed`/`skipped` and Meta's reason in `message`. Permission: Sales → View. `GET /companies/{company}/whatsapp-messages?status=&kind=&voucher_id=&ledger_id=` → paginated `[{id, direction (out|in), kind, kind_label, phone, party {id,name}|null, voucher {id,number}|null, body, status (sent|delivered|read|failed|skipped|received), status_label, error, created_at, delivered_at, read_at}]`, `meta.totals {count}`; permission `company.use`. Clients and ledgers take and return `whatsapp_opt_in` (boolean) and return `whatsapp_opt_in_at`. Settings are on the web only for now. Public, no login: `GET/POST /api/v1/whatsapp/webhook[/{key}]` for Meta only.

**PDF:** `GET /{type}/{id}/pdf?format=classic|modern|compact|tally|miracle&copy=original|duplicate|triplicate` (format defaults to the invoice's template, then the company setting).

### Reports
`GET /companies/{company}/reports/{key}` with `from, to, fy, group_by, party_id, product_id, category_id, ledger_id, group_id, monthly, export=pdf|xlsx`. GST returns (`gstr-1`, `gstr-3b`, `gstr-2a`, `gstr-2b`, module 27) take `return_month=YYYY-MM`, `return_type=monthly|iff|quarterly|quarterly_iff`, `return_table=summary|b2b|b2cl|b2cs|cdnr|cdnur|nil|hsn_b2b|hsn_b2c|docs`, `match=matched|differs|not_in_books|not_on_portal`, and `export=json` (`gstr-1`, `gstr-3b`) for the portal file. `ledger` also takes `style=standard|tally|miracle` for its PDF layout (no style = company `ledger_print_style`; module 17 rule 6) and returns `meta.key`. GST returns return `meta.notes` (list of texts to show above the rows) and `meta.period_label`. A column with `print_only: true` may be left out on small screens. Keys: see modules 16 and 17 (e.g. `sales-register`, `gst-rate-wise`, `trial-balance`, `profit-loss`, `balance-sheet`, `day-book`, `ledger`).
JSON: `{ data: rows[], meta: { title, columns: [{key, label, type}], totals: {...}, summary: [{key, label, value, type, sub?}], row_count, filters: {...}, filter_labels: [{label, value}] } }`. `filter_labels` names the party / ledger / product / category / group the report is filtered by (empty when unfiltered); PDF and XLSX print it in the header and no longer print the summary. `group_by=date` is the same as `none` (voucher-wise). `summary` = up to 4 headline figures from the totals (first = main figure; `type` money|qty|int|text, `value` a decimal string, or display text such as `"1,400.00 Cr"` for `text`). Customer-wise sales rows carry `ledger_id` (null for cash). With `export` → binary file (branded PDF / formatted XLSX, module 16).

**P&L and Balance Sheet formats (T-142).** `profit-loss`, `pl-summary`, `balance-sheet` accept `style=tally|miracle` (default tally), `detail=detailed|condensed`, `layout=horizontal|vertical`, `expand`, `percent`, `show_zero`, `gross_profit`, `profit_to_capital` (booleans 0/1) and `scale=none|thousands|lakhs|crores`; PDF/XLSX follow them. `meta.statement` = `{kind: pl|bs, format, options, left_title, right_title, amount_label, scale_label, sections: [{title, left: block[], right: block[], left_total, right_total}]}`; `block` = `{name, kind: group|stock|carry|result|difference, amount, percent?, group_id?, total_label?, lines: [{name, amount, percent?, level, ledger_id?, group_id?, is_group?}]}`. Amounts are decimal strings (null = nil, negative = against the side, print as `(-)`). Tally prints a block's amount in the outer column and line amounts in the inner column; Miracle prints amount before the name and the block total (with `total_label`) under the lines. `data` rows = the same figures flat: `{side, section, name, amount, kind, level, ledger_id?}`.

### Import / export
`GET /import-templates/{type}` (type = `clients|suppliers|products|ledgers`, xlsx with headings + one example row, which is ignored on import).
`POST /companies/{company}/imports` (multipart: `type`, `file` xlsx ≤ 10 MB, `mode` = `valid_only` (default) | `all_or_nothing`, `on_existing` = `skip` (default) | `update`) → `201` with the validated import:
`{id, type, mode, status: "validated", summary: {total, valid, invalid, existing, on_existing, preview: [first 50 rows with row, ok, existing + columns]}, errors: [{row, column, message}]}`. Rows are matched to existing records by name.
`GET /companies/{company}/imports/{id}` · `POST /companies/{company}/imports/{id}/commit` (optional body `mode`, `on_existing`: the choices on screen when Import is pressed; they replace the upload's) → `status: "committed"`, `summary.created|updated|skipped`. When nothing was written because every valid name already exists and `on_existing` is `skip`, `status` stays `"validated"` so the same import can be committed again with `on_existing: "update"`. `all_or_nothing` with any error → `422 IMPORT_HAS_ERRORS`, nothing saved. Committing twice → `422 IMPORT_ALREADY_COMMITTED`.
**Sales bills from XML (T-217).** Same endpoints with `type=sales_xml` and an `.xml` file (UTF-16 or UTF-8). `summary` = `{total, valid, invalid, existing, new_clients: [names], new_products: [names], preview: [{row, ok, existing, number, date (d-m-Y), party, party_status: existing|gstin|new|null, items, new_products, file_total, total, status, notes}]}` (up to 500 bills); `errors` = `[{row, column (bill number), message}]`. `on_existing` is ignored: bills whose number is already used are always skipped. Commit → `summary.created|skipped|already_in_books` (`updated` always 0).
**Meesho or Flipkart month (T-260, T-267, module 31).** Same endpoints with `type=meesho` or `type=flipkart`, `month` (`YYYY-MM`, a month that is over), `file` (tcs_sales, or Flipkart's sales report, .xlsx), for Meesho an optional `returns_file` (tcs_sales_return .xlsx) and `reduce_stock` (default false). `summary` = `{month, total, valid, invalid, existing, party, new_party, new_products: [names], totals: {sales_qty, sales_taxable, sales_total, returns_*, net_taxable, net_cgst, net_sgst, net_igst, net_total, file_total}, notes: [text], preview: [{type: sales|credit_note, type_label, state, existing, number, status, lines: [{product, qty, taxable, gst_rate, total, sales_qty, returns_qty, sales_taxable, returns_taxable}], taxable, cgst, sgst, igst, round_off, total}]}`. Any entry in `errors` stops the whole month: commit → `422 IMPORT_HAS_ERRORS`. Commit → `summary.created|skipped`. Vouchers carry `sales_channel` (`"meesho"`, `"flipkart"` or null).
**Everything from XML (T-272).** Same endpoints with `type=books_xml`, an `.xml` file and `openings` (boolean, default true). `summary` = `{openings, openings_in_file: count, total, valid, invalid, existing, left_out, amount, kinds: [{kind, total, ready, existing, problems, left_out, amount}], new_ledgers: [names], new_products: [names], preview: [{row, kind, number, date (d-m-Y), party, total, status: "Ready"|"Already in your books"|"Has problems"|"Left out", notes}]}` (up to 500 preview lines, those with problems first in line when cut; `kind` is `Ledger`, `Item` or an entry kind; `total` null for masters). `mode` works as above. At most 1,000 entries; the check and the commit can take a minute each for a large file. Commit → `summary.created|skipped|already_in_books`.
`POST /companies/{company}/backup-export` → `202` `{export_id, id, status: "pending", url: null, expires_at: null, created_at}`; a second request within 10 minutes returns the export already being built (T-103). `GET /exports/{id}` (only exports of the signed-in account's companies, else `404`) → same shape with `status` = `pending|processing|done|failed|expired`; when done, `url` is a signed download link (no token needed) that works until `expires_at` (24 hours). The ZIP holds one `.xlsx` per table and `company.json`.
`GET /companies/{company}/exports/tally-sales?from=YYYY-MM-DD&to=YYYY-MM-DD&voucher_type=Sales` → file download `Sales-XML-{Company}-{from}-to-{to}.xml` (`application/xml; charset=UTF-16LE`): posted sales invoices in the range as a Tally import file (T-105). `voucher_type` is the Tally voucher type name (optional, default `Sales`, max 50). `422` when there are no posted sales invoices in the range, `to` is before `from`, or the range is longer than 400 days. Export rate limit applies.
`GET /companies/{company}/exports/excel?sheets[]=clients&sheets[]=entries&from=YYYY-MM-DD&to=YYYY-MM-DD` → file download `Data-Excel-{Company}-{today}.xlsx` (T-280), a sheet for each of `clients`, `suppliers`, `ledgers`, `account_groups`, `products`, `product_categories`, `entries`, `entry_items`; none = all. Dates are needed for the last two (at most 400 days). Needs `backup.use`; export rate limit applies.

`GET /companies/{company}/exports/books-xml?from=YYYY-MM-DD&to=YYYY-MM-DD&types[]=sales&types[]=receipt&masters=1&openings=0&own_types=0` → file download `Books-XML-{Company}-{from}-to-{to}.xml` (T-272): entries of the voucher types in `types[]` (the `voucher_type` values, all 13 allowed) with the masters they use; `masters=1` adds every master, `openings=1` their opening balances, `own_types=1` uses "Aristo …" voucher types. No `types[]` with `masters=1` → masters only, `Masters-XML-{Company}.xml`, dates not needed. `422` when nothing is chosen, nothing is found (without `masters`), or the range is longer than 400 days. Export rate limit applies.

## 4. Rate limits
General 120/min per token; auth 10/min per IP; PDF/export 20/min per token; reports 60/min per token. `429` with `Retry-After`.

## 5. Versioning
Breaking changes → `/api/v2`. Additive fields allowed in v1 at any time; the app must ignore unknown fields.
