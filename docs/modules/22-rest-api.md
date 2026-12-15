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
Error: `{ "message": "...", "code": "UNBALANCED_VOUCHER", "errors": { "field": ["..."] } }` — `errors` only on 422. Codes used: `VALIDATION_FAILED, UNAUTHENTICATED, FORBIDDEN, NOT_FOUND, CONFLICT, RATE_LIMITED, UNBALANCED_VOUCHER, FY_LOCKED, FY_NOT_FOUND, LEDGER_IN_USE, PRODUCT_IN_USE, GROUP_IN_USE, DUPLICATE_BILL, RETURN_QTY_EXCEEDED, ACCOUNT_SUSPENDED, EMAIL_NOT_VERIFIED, PLAN_LIMIT`.
HTTP: 200, 201, 204, 401, 403, 404, 409, 422, 429, 500.

## 3. Endpoints

### Auth & profile
| Method | Path | Notes |
|---|---|---|
| POST | `/auth/register` | name, business_name, email, mobile, password, password_confirmation, device_name → `{token, user}` |
| POST | `/auth/login` | email, password, device_name → `{token, user}` |
| POST | `/auth/logout` | revokes current token |
| POST | `/auth/forgot-password` | email |
| POST | `/auth/reset-password` | token, email, password, password_confirmation |
| POST | `/auth/email/resend` | resend verification |
| GET/PUT | `/auth/me` | profile |
| PUT | `/auth/password` | current_password, password, password_confirmation |
| GET | `/auth/devices` · DELETE `/auth/devices/{id}` | tokens |
| POST | `/auth/delete-account` | password → account scheduled for deletion (30 days), tokens revoked |

### Global lookups (no company)
`GET /states`, `GET /units`, `GET /gst-rates`, `GET /invoice-templates`, `GET /import-templates/{type}` (xlsx), `POST /tools/validate-gstin`.

### Companies & setup
| Method | Path |
|---|---|
| GET, POST | `/companies` |
| GET, PUT, DELETE | `/companies/{company}` |
| POST | `/companies/{company}/logo` (multipart) |
| GET, PUT | `/companies/{company}/settings` |
| GET, POST | `/companies/{company}/financial-years` · POST `.../{fy}/lock` · `.../{fy}/unlock` |
| GET, POST, PUT | `/companies/{company}/voucher-series[/{id}]` |
| GET | `/companies/{company}/dashboard?fy=` |

### Masters (all under `/companies/{company}`)
| Resource | Routes |
|---|---|
| Groups | `GET, POST /groups` · `GET, PUT, DELETE /groups/{id}` · `GET /groups/{id}/summary` (`?tree=1` on index) |
| Ledgers | `GET, POST /ledgers` · `GET, PUT, DELETE /ledgers/{id}` · `GET /ledgers/{id}/statement` · `GET /ledgers/{id}/balance?date=` · `GET /ledgers/{id}/outstanding-bills` |
| Clients | `GET, POST /clients` · `GET, PUT, DELETE /clients/{id}` · `GET /clients/{id}/history` · `GET /clients/{id}/outstanding` (id = ledger id) |
| Suppliers | same as clients under `/suppliers` |
| Categories | `GET, POST /categories` · `PUT, DELETE /categories/{id}` |
| Units (company) | `GET, POST /units` · `PUT, DELETE /units/{id}` |
| Products | `GET, POST /products` · `GET, PUT, DELETE /products/{id}` · `GET /products/{id}/stock-ledger` |
| Stock | `GET /stock?as_of=` |

### Vouchers (all under `/companies/{company}`)
Per-type endpoints (preferred by the app):

| Type | Base path | Extra routes |
|---|---|---|
| Sales invoice | `/sales-invoices` | `POST /calculate`, `/{id}/cancel`, `/{id}/duplicate`, `GET /{id}/pdf`, `POST /{id}/share-link` |
| Purchase | `/purchases` | calculate, cancel, duplicate, pdf |
| Receipt | `/receipts` | cancel, pdf, share-link |
| Payment | `/payments` | cancel, pdf |
| Journal | `/journals` | cancel, pdf |
| Credit note | `/credit-notes` | calculate, cancel, pdf, share-link |
| Debit note | `/debit-notes` | calculate, cancel, pdf |

Each base path: `GET` (list; filters `from`, `to`, `fy`, `party_id`, `status`, `search`), `POST` (create), `GET /{id}`, `PUT /{id}` (edit). **No DELETE.**
Generic: `GET /vouchers?type=&from=&to=` (Day-Book style list), `GET /vouchers/{id}/history` (audit).
`POST /{id}/duplicate` returns a pre-filled unsaved payload. `POST /{id}/cancel` body `{reason}`.
`GET /{id}/pdf?format=classic|modern|compact&copy=original|duplicate|triplicate` → `application/pdf`.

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

### Reports
`GET /companies/{company}/reports/{key}` with `from, to, fy, group_by, party_id, product_id, category_id, ledger_id, group_id, monthly, export=pdf|xlsx`. Keys: see modules 16 and 17 (e.g. `sales-register`, `gst-rate-wise`, `trial-balance`, `profit-loss`, `balance-sheet`, `day-book`, `ledger`).
JSON: `{ data: rows[], meta: { totals: {...}, filters: {...} } }`. With `export` → binary file.

### Import / export
`POST /companies/{company}/imports` (multipart: type, file) · `GET /imports/{id}` · `POST /imports/{id}/commit` · `POST /companies/{company}/backup-export` · `GET /exports/{id}`.

## 4. Rate limits
General 60/min per token; auth 10/min per IP; pdf/export 10/min per token. `429` with `Retry-After`.

## 5. Versioning
Breaking changes → `/api/v2`. Additive fields allowed in v1 at any time; the app must ignore unknown fields.
