# 21 — Import (Excel & Tally)

## Purpose
Let businesses move in fast: bring masters (and later transactions) from Excel or Tally.

## Scope
- **v1 (P0 — needed before launch for verifying data, D7):** Excel import of **Clients, Suppliers, Products, Ledgers with opening balances** using downloadable templates; preview with row-level validation errors; import only valid rows or all-or-nothing (user choice).
- **Post-launch:** **Tally import** from Tally XML export (masters: groups, ledgers, stock items, units; then vouchers), opening stock import, voucher import from Excel.

## Behaviour & rules
1. Upload `.xlsx` (≤ 10 MB) → stored privately → parsed in a queued job → `imports` row with summary (`total`, `valid`, `errors[]`).
2. Preview screen shows first 50 rows and all errors (row, column, message). Confirm to commit.
3. Commit runs in a transaction (all-or-nothing mode) or per row.
4. Matching: by name (case-insensitive) within company; existing → skip or update (user choice). The choice on screen when **Import now** is pressed is the one used (T-146). When some names already exist, the preview offers **Import and update N existing** or **Import N new only** right there (T-147). A deleted product/ledger with the same name is restored and updated instead of failing.
5. GSTIN/PAN/state validated same as forms; state accepted as name, 2-digit code or "24-Gujarat" / "Gujarat (24)". A blank State is taken from the GSTIN. Spaces, non-breaking and zero-width characters in a GSTIN (copied from the portal or a PDF) are removed before checking (T-146).
6. Tally XML: parse with XXE disabled; map Tally groups to our groups by name; unknown parents created as sub-groups; Tally ledgers under Sundry Debtors/Creditors become clients/suppliers.

## Templates
`clients.xlsx`: Firm Name, Address, City, State, Pincode, GSTIN, PAN, Mobile, Email, Opening Balance, Dr/Cr, Credit Days, Credit Limit.
`suppliers.xlsx`: same.
`products.xlsx`: Name, Code, Category, Type, Unit, HSN/SAC, GST %, Purchase Rate, Sales Rate, Opening Qty, Opening Rate, Min Stock.
`ledgers.xlsx`: Name, Group, Opening Balance, Dr/Cr, GSTIN, State, Mobile.

## API
`GET /import-templates/{type}`, `POST /companies/{c}/imports` (multipart), `GET /imports/{id}`, `POST /imports/{id}/commit`.

## Acceptance criteria
- 1,000-row client file imports in < 60 s with error report for bad GSTINs.
