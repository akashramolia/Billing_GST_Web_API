# 23 — Future Features (NOT in v1)

Keep the design ready for these; do not build them before launch unless Akash moves them into TASKS as P0/P1.

| Feature | Source | Design hooks already in v1 |
|---|---|---|
| Paid plans, trials, payment gateway (Razorpay), plan limits enforcement | Akash | `plans`, `subscriptions`, `PlanGate` |
| Multi-user with roles (Admin, Accountant, Billing operator) | Client "later" list | `users.account_id` many; policies per model |
| Offline mode in app (SQLite + sync) | Client spec §10 | `client_uuid` on vouchers, `updated_at` everywhere; API additive |
| e-Invoice (IRN/QR) | Akash | voucher fields can be added; template slot for QR |
| e-Way Bill | Akash | transport fields to be added on sales |
| GSTR-1 report + JSON, GSTR-3B | Client "later" list | HSN summary + rate-wise + B2B/B2C data available |
| Barcode scanning | Client "later" list | `products.barcode` column |
| Thermal / Bluetooth printer | Akash | `invoice_templates` paper size |
| Composition scheme, TCS/TDS, cess, batch/expiry | Akash: not now | — |
| Tally XML import (masters + vouchers) | Akash | module 21 |
| Subscriber self-restore from backup | spec §9 | company export format |
| Quotation, proforma, delivery challan, sales/purchase orders | — | voucher_type enum extensible |
| Contra voucher, stock journal, godowns, cost centres, bank reconciliation | Tally parity | — |
| Payment reminders (WhatsApp/SMS/email), UPI collect links | — | share links |
| Hindi / Gujarati UI | — | `__()` strings |
| 2FA for admins and subscribers | Security | — |
