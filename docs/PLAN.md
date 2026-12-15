# Development Plan — task-wise (web + API)

Approved to start by Akash on 15 Dec 2026. Source of truth for status is `TASKS.md`; this file gives the **order** and the **PR batches**. Each batch = one PR to `main`, merged by Akash.

Planned by task order, not dates (Akash, 15 Dec). Batches run in this order; B5 (API) is built alongside B3–B6, module by module.

| Batch / PR | Order | Tasks | Output | Needs from Akash |
|---|---|---|---|---|
| **B1 Foundation** | 1 | T-001, T-002, T-003, T-020–T-023, T-025 | Laravel 13 + Filament 5 skeleton, `/billing` subfolder config, all migrations + global seeders, enums, money helpers, CI (Pint, Larastan, Pest on MySQL) | — |
| **B2 Domain core** | 2 | T-024, T-026–T-035 | Tenancy scope + middleware, PlanGate, CompanyProvisioner, GSTIN validator, GST calculator, voucher numbering, PostingEngine, FIFO, bill references, audit, voucher Actions — all with known-answer tests | — |
| **B3 Auth + masters (web)** | 3 | T-040–T-043, T-045, T-050–T-058 | Sign-up/login/verify/reset, profile/devices, account deletion, admin subscribers, landing/privacy, company + FY + series, groups, ledgers, clients, suppliers, categories, units, products | Gmail app password for `info.aristo.org@gmail.com` (T-007) |
| **B4 Vouchers (web) + PDF** | 4 | T-060–T-066, T-070–T-074 | Sales, purchase, receipt, payment, journal, CN, DN screens; 3 invoice formats; voucher PDFs; print; WhatsApp share links | — |
| **B5 API** | with 3–6 | T-110–T-118 | `/billing/api/v1` for every module + tenant-isolation suite; contract kept equal to app repo | — |
| **B6 Reports + dashboard + settings + import** | 5 | T-080–T-086, T-089–T-091, T-100, T-102, T-120 | Report framework (PDF/XLSX), P0 reports, dashboard tiles, company settings, Excel import | — |
| **B7 Deploy + launch** | 6 | T-004–T-009, T-011, T-130–T-134 | Hostinger DB + folders, GitHub Actions deploy, cron, backups, headers, main-site deploy exclusion, QA, tie-outs, go-live | SSH access to Hostinger (hPanel → Advanced → SSH), DB creation OK, how Aristo-Business deploys |

P1 tasks (T-010, T-044, T-052 extras, T-056, T-067, T-068, T-087, T-088, T-092–T-094, T-096, T-101, T-103) are picked up only when a P0 batch finishes early.

## Working rules
- Each batch: branch `claude/project-thread-oc11dz` → PR → Akash merges → next batch starts from updated `main`.
- TASKS.md status/progress updated in every PR.
- Tests run on MySQL/MariaDB in CI; locally on MariaDB.
- API changes are announced to the Flutter thread the same day.
