# 03 — Company Master, Financial Years & Voucher Series

## Purpose
A subscriber can run several businesses (companies). Everything else belongs to a company.

## Scope
- **v1:** create/edit/view/delete company; fields from client spec; logo upload; state dropdown with auto state code; GSTIN/PAN validation; company switcher; financial years (Apr–Mar) create/select/lock; voucher numbering series per FY and voucher type; company-level settings (module 20).
- **Later:** composition dealer type, multiple GSTINs per company (branches), FY close & carry-forward wizard beyond automatic opening balances.

## Fields
Company Name*, Address*, City, State* (dropdown, all states + UTs), State Code (auto, read-only), GSTIN (optional; required if "GST registered"), PAN, Mobile*, Email, Pincode* (6 digits), Logo (png/jpg/webp ≤ 1 MB), GST registration type (Regular / Unregistered), Books beginning date (default 1 Apr of current FY), Bank details (for invoice print), Invoice terms & conditions, Authorised signatory name, Signature image (optional).

## Behaviour & rules
1. On create, `CompanyProvisioner` runs in one transaction: default groups, system ledgers, current FY, default voucher series for 7 types, default settings. (ARCHITECTURE §8.7)
2. GSTIN first two digits must equal the state's GST code; PAN auto-filled from GSTIN chars 3–12.
   On the web forms (company, ledger, client, supplier and the quick add party form in vouchers) the PAN field fills as soon as a valid GSTIN is typed or pasted (`GstinPan`). A PAN typed by hand stays until the GSTIN itself changes. On save the server fills an empty PAN from the GSTIN.
   A Regular (GST registered) company must have a valid GSTIN (format, check digit, state). The web form requires it; the server checks it when a company is created or switched to Regular, or when its GSTIN is removed. An API create that sends no `gst_registration_type` is not checked (the app's company form does not send one yet). Older Regular companies saved without a GSTIN can still be edited until one of those happens.
3. Delete company: allowed only if it has **no vouchers**; otherwise "deactivate/archive". Delete requires typing the company name to confirm.
4. Company switcher shown in the panel top bar; API uses `/companies/{company}`.
5. **Financial year:** label `2026-27` = 01-04-2026 to 31-03-2027. Creating the next FY copies voucher series (reset to 1). Opening balances for the next FY are computed (closing of previous), not copied manually. Locking an FY blocks any voucher create/edit/cancel dated in it.
6. **Voucher series:** per (company, FY, voucher type): prefix, suffix, start number, zero padding, preview e.g. `INV/26-27/0001`. Multiple series per type allowed (e.g. `INV` and `CASH`), one default. Changing prefix after vouchers exist affects only new vouchers.
7. Plan gate: `PlanGate::allows($account, 'create_company')` checked (always true in v1).

## Screens
Company list/picker, Company form (tabs: Details · GST & Tax · Bank & Invoice · Logo/Signature), Financial Years list, Voucher Series list per FY (web: Tools → Invoice & voucher numbering). The web panel has a financial year picker like the app's (profile menu → Financial year); the dashboard, voucher lists, reports and numbering open in the picked year. A company with no vouchers can be deleted (app, API and web Company & settings page); one with vouchers cannot.

## API
`GET/POST /companies`, `GET/PUT/DELETE /companies/{company}`, `POST /companies/{company}/logo`, `GET/POST /companies/{company}/financial-years`, `POST .../financial-years/{fy}/lock|unlock`, `GET/POST/PUT /companies/{company}/voucher-series`.

## Acceptance criteria
- Creating a company makes 19 groups, all system ledgers, FY 2026-27 and 7 series, verified by test.
- Wrong GSTIN/state combination rejected with a clear message.
- Two companies of the same account have fully separate data.
