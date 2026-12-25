# 16 — Billing & GST Reports

## Purpose
Sales, purchase, GST and quantity reports from the client spec §7. All read from vouchers/lines/stock tables (same data as accounting).

## Common features (every report)
Filters: date range (from/to), quick presets (Today, This month, Last month, This FY, Custom), month-wise, financial year selector; party / product / category filter where relevant. Totals row. **Export PDF and XLSX** (same columns as screen). Cancelled vouchers excluded (Sales register can optionally show them as cancelled with zero). Drill-down to the voucher.

**Look (T-097..T-099, T-135, T-136):** the app shows up to 4 headline figures in its summary card (`meta.summary`, built by `ReportSummary` from the report's totals). The web page, PDF/print and Excel do **not** show summary boxes (Akash 18 Dec); when the report is filtered by party, ledger, product, category or group, their header names it (`meta.filter_labels`, e.g. "Party: Abc Ltd"). Then the table with a header that stays visible, striped rows, "–" for nil amounts, negatives in red, the main amount column in bold and a navy totals row. Web adds period chips (Today, This month, Last month, This quarter, This FY), search (totals then follow the search) and click-to-sort on flat lists (not on grouped reports or running-balance books). A row opens its voucher, else its ledger statement.
**PDF:** A4 (landscape above 6 columns), company logo/name/address/GSTIN/state, report title and period, summary boxes, numbered rows, header repeated on every page, totals row, "For <company> / Authorised signatory", footer "Generated … · Page x of y". The web Print button opens the same PDF inline.
**Excel:** company/title/period block, summary line, navy header row, frozen panes (header + first column), auto-filter, Indian number format (`12,34,567.89`; columns that contain negatives use `-1,234.00`), real dates, totals row with `SUBTOTAL(9, …)` so it follows the filter, landscape/portrait A4 fitted to width with the header repeated.

## Reports (v1)
| Key | Report | Columns / content |
|---|---|---|
| `sales-register` | Sales Register — daily / monthly / yearly / date-wise (grouping option) | Date, Invoice no, Party, GSTIN, Taxable, CGST, SGST, IGST, Round off, Total; group subtotals |
| `sales-register-customer` | Customer-wise Sales Register | Party, invoices count, qty, taxable, taxes, total |
| `sales-register-product` | Product-wise Sales Register | Product, HSN, qty, unit, taxable, taxes, total |
| `sales-summary-monthly` | Monthly Sales Summary | Per month: no. of invoices, total qty, taxable, CGST, SGST, IGST, total GST, invoice amount |
| `gst-rate-wise` | GST Tax Report (rate-wise) | For 0/5/12/18/28%: taxable, CGST, SGST, IGST, total GST, invoice value — for sales (output), purchases (input) tabs; net of credit/debit notes option |
| `quantity-product` | Product-wise Quantity Sold | Product, qty sold, returned, net |
| `quantity-monthly` | Monthly Quantity Sold | Month × qty (optionally per product) |
| `quantity-category` | Category-wise Quantity Sold | Category, qty, value |
| `quantity-total` | Total Quantity Sold | Single totals by unit |
| `stock-current` | Current Stock | Product, category, unit, qty, FIFO value, min alert, low-stock flag |
| `stock-register` | Stock Register | Product, date, voucher, in qty, out qty, balance qty, value |
| `purchase-register` | Purchase Register (+ supplier-wise, product-wise variants) | Date, voucher no, supplier bill no/date, supplier, GSTIN, taxable, taxes, total |
| `outstanding-customer` | Customer Outstanding | Party, opening, billed, received, CN, balance, overdue (aged 0-30/31-60/61-90/90+) |
| `outstanding-supplier` | Supplier Outstanding | Mirror |
| `pl-summary` | Profit & Loss Summary | Sales (net), COGS (FIFO), gross profit, indirect exp/income, net profit — shortcut of module 17 P&L |
| `hsn-summary` | HSN Summary (prep for GSTR-1) | HSN, description, UQC, qty, taxable, taxes |

## Later
GSTR-1 (B2B, B2CL, B2CS, CDNR, HSN, docs issued) with JSON export, GSTR-3B summary, GSTR-2B reconciliation, sales by salesperson.

## API
`GET /companies/{c}/reports/{key}?from=&to=&fy=&group_by=(none|date|day|month|year|party; date = none)&party_id=&product_id=&category_id=&export=pdf|xlsx`. Without `export` returns JSON `{data: rows, meta: {totals, filters}}`.

## Acceptance criteria
- Monthly summary totals = Sales register totals for the same period.
- GST rate-wise total tax = Σ Output tax ledger credits for the period (tie-out test).

## Web menu (T-280, replaces T-236 and T-271)
The company menu is exactly the list Akash gave on 24 Dec (names, order and up to four levels): Masters, Billing, Accounting Voucher, GST Expenses Voucher, Reports, Admin Report, GST Utility, Financial Report, Tools & Utilities. Screens he did not list are under **Other**, so the nine headings hold only the listed items.
- One menu is open at a time: opening a heading closes the other one, and the same for sub-headings inside it. A page opens with only the way to itself open. "Search menu" finds a screen at any level.
- The tree is `PanelMenu::tree()`; the view is `filament/app/menu.blade.php` with the styles in `filament/theme-head.blade.php`. Filament's own menu knows two levels and leaves groups open, so it is not used: `$navigationGroup`, `$navigationParentItem` and `$navigationSort` on a page do nothing. Add a new page, resource or report to the tree, or `PanelMenuTest` names it.
- A line is left out when the role or the plan does not open it, and a heading when nothing is left under it.
- A report page has no buttons for the other reports (Akash 25 Dec: "remove this block, it's confusing"); the line above its title shows where it is in the menu (`PanelMenu::trail()`). `Reports::SECTIONS` says which page holds a report. Old links to a report page redirect to the page that now holds the report. `receivables` / `payables` are the same reports as customer / supplier outstanding and `gst-output` is the rate-wise report; they are only kept for the API.

## Reports added with the menu (T-238)
| Key | Report | Content |
|---|---|---|
| `purchase-register-supplier` | Supplier-wise Purchase Report | like customer-wise sales, on purchases less debit notes |
| `purchase-register-product` | Product-wise Purchase Register | like product-wise sales, on purchases less debit notes |
| `purchase-summary-monthly` | Monthly Purchase Report | like the monthly sales summary |
| `gst-itc-register`, `gst-output-register` | GST ITC / Output Register | bill by bill; notes as minus amounts, totals tie to the tax ledgers |
| `stock-category-register` | Stock Category Register | opening, in, out, closing quantity and FIFO value per category |
