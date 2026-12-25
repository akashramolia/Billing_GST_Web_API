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
6. **Sales bills from XML (T-217, Akash 24 Dec):** web **Tools → Import XML → Sales bills only** (also the **Import sales (XML)** button on Sales invoices) and the app's Sales list menu. Takes a sales voucher export in Tally's "Import Data" layout (what Tally writes and what our **Export sales (XML)** writes): UTF-16 or UTF-8, BOM or not, control characters such as `&#4;` dropped. **Check file** shows every bill: number, date, client (new or existing), items, total in the file, total here, status and notes, plus the list of new clients and products. Rules:
   - The bill keeps its own number. A number that fits the default series takes that slot and moves the series past it; any other number goes in an **Imported bills** series (prefix `IMP/`, not default) so the default series is not disturbed. A number already used for sales in that financial year = **Already in your books**: skipped, never changed. The same number twice in the file: the second is refused.
   - Cash bills (party ledger "Cash" or a cash-in-hand ledger here) stay cash sales, as in the file: no client, the buyer's name and address printed on the bill (Akash 24 Dec, SS/81).
   - GST follows the file: CGST + SGST in the file = supply in our state, IGST = other state, whatever state the client has here; a client whose state here differs from the file gets a note (Akash 24 Dec, SS/84).
   - Client: same name (case and spaces ignored); else the only client with the same GSTIN; else a new client (name, GSTIN, state from the file or GSTIN, address, pincode). A ledger with that name that is not a client (e.g. a supplier) stops the bill.
   - Items: product with the same name (case and spaces ignored); else a new product (unit from the quantity, e.g. Nos → NOS, unknown units added for the company; HSN/SAC; GST % from the line's IGST rate; SAC starting 99 = service, else goods; sales rate from the bill).
   - Line amount in the file wins over qty × rate (rate worked back at 4 dp, as T-214). The file's round-off is kept when under ₹1 so the total matches the bill as issued. Larger differences, and charges in the file that are not tax or round-off (freight etc.), show as notes.
   - With negative stock off, a goods bill that would take stock below zero on its date (earlier bills in the file counted) is stopped with a note; enter opening stock/purchases first or allow negative stock.
   - Cancelled, deleted and optional vouchers, other voucher types, bills without items and dates outside a financial year are left out with a note. Max 2,000 bills per file.
7. **Everything from XML (T-272, Akash 25 Dec):** web **Tools → Import XML → Everything in the file**, API `type=books_xml`, `BooksXmlImporter`. Groups, units, item groups (= product categories), items, ledgers, and sales, purchase, receipt, payment, contra, journal, credit note, debit note, delivery note, receipt note, stock journal and optional sales (= proforma) entries. It uses the readers and rules of the Tally sync (module 24) through a connection that exists only inside the import's transaction (`tally_connections.purpose = file`). Rules:
   - **Check file** does the whole import in a transaction and takes it back, so the preview is what will happen. Counts and amount per kind, new ledgers and items, and up to 500 lines with those that have problems first.
   - Entries are saved by date; on one day goods in come first, then goods out, then money. At most 1,000 entries in a file (and the upload limit of 10 MB); longer periods go in parts.
   - Our own entry (REMOTEID), or one with the same number, date and amount, is "Already in your books" and never changed. The same number with another date or amount is a problem.
   - A ledger or item missing from both the file and the books is added only when the entry itself says what it is (party of a bill, sales / purchase ledger, tax ledger, item). Otherwise the entry is a problem that asks to export the masters too.
   - Opening balances and opening stock come in (tick box, on) for new ledgers and items and those with none here.
   - Voucher types unknown to the file are taken by their words ("Sales Online" = Sales). Attendance, payroll, orders and other kinds are left out and listed.
   - With negative stock off, an entry that would take an item below zero on any day is a problem.
   - GST expense and fixed asset entries come back as purchase bills with the same amounts, because the layout has no such kinds.
   - Refused while Tally sync is on for the company.

Keeping Tally and Aristo in step all the time is module 24 (Tally sync), not an import.

## Templates
`clients.xlsx`: Firm Name, Address, City, State, Pincode, GSTIN, PAN, Mobile, Email, Opening Balance, Dr/Cr, Credit Days, Credit Limit.
`suppliers.xlsx`: same.
`products.xlsx`: Name, Code, Category, Type, Unit, HSN/SAC, GST %, Purchase Rate, Sales Rate, Opening Qty, Opening Rate, Min Stock.
`ledgers.xlsx`: Name, Group, Opening Balance, Dr/Cr, GSTIN, State, Mobile.

## API
`GET /import-templates/{type}`, `POST /companies/{c}/imports` (multipart; `type=sales_xml` with an `.xml` file for sales bills, `type=books_xml` for everything in the file), `GET /imports/{id}`, `POST /imports/{id}/commit`.

## Acceptance criteria
- 1,000-row client file imports in < 60 s with error report for bad GSTINs.
