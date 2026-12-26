# 23 — Future Features (NOT in v1)

Keep the design ready for these; do not build them before launch unless Akash moves them into TASKS as P0/P1.

| Feature | Source | Design hooks already in v1 |
|---|---|---|
| Online payment for plans (Razorpay), trials (plans: module 32) | Akash | `plans`, `subscriptions`, `PlanGate` |
| Offline mode in app (SQLite + sync) | Client spec §10 | `client_uuid` on vouchers, `updated_at` everywhere; API additive |
| GSTR-1 report + JSON, GSTR-3B | Client "later" list | HSN summary + rate-wise + B2B/B2C data available |
| Barcode scanning | Client "later" list | `products.barcode` column |
| Thermal / Bluetooth printer | Akash | `invoice_templates` paper size |
| Composition scheme, TCS/TDS, cess, batch/expiry | Akash: not now | — |
| Tally XML import (masters + vouchers) | Akash | module 21 |
| Subscriber self-restore from backup | spec §9 | company export format |
| Quotation, proforma, delivery challan, sales/purchase orders | — | voucher_type enum extensible |
| Contra voucher, stock journal, godowns, cost centres, bank reconciliation | Tally parity | — |
| Payment reminders by SMS/email, UPI collect links (WhatsApp reminders: module 33) | — | share links |
| Hindi / Gujarati UI | — | `__()` strings |
| 2FA for admins and subscribers | Security | — |
