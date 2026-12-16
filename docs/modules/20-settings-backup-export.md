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
| **Backup (subscriber download)** | Settings → Backup | Download company data as ZIP (XLSX per master + vouchers + lines + entries, plus a JSON file) |
| **Restore** | — | **Later.** v1: restore is done by support from server backup on request (self-service restore of a multi-tenant DB is risky) |

## Rules
1. Settings stored in `companies.settings` JSON with typed accessor + defaults in `config/billing.php`.
2. Changing GST registration type is blocked if vouchers exist in the current FY (warning + confirm in later version).
3. Large exports (> 5,000 rows) are queued; user gets a download link (stored in `exports`, expires 24 h).

## API
`GET/PUT /companies/{c}/settings`, `POST /companies/{c}/backup-export` → `{export_id}`, `GET /exports/{id}` → status/url.

## Acceptance criteria
- Turning round-off off → new invoices have round_off 0 and grand total with paise.
- Company ZIP export opens in Excel with correct data.
