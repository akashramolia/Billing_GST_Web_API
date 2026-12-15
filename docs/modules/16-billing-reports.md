# 16 — Billing & GST Reports

## Purpose
Sales, purchase, GST and quantity reports from the client spec §7. All read from vouchers/lines/stock tables (same data as accounting).

## Common features (every report)
Filters: date range (from/to), quick presets (Today, This month, Last month, This FY, Custom), month-wise, financial year selector; party / product / category filter where relevant. Totals row. **Export PDF and XLSX** (same columns as screen). Cancelled vouchers excluded (Sales register can optionally show them as cancelled with zero). Drill-down to the voucher.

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
`GET /companies/{c}/reports/{key}?from=&to=&fy=&group_by=&party_id=&product_id=&category_id=&export=pdf|xlsx`. Without `export` returns JSON `{data: rows, meta: {totals, filters}}`.

## Acceptance criteria
- Monthly summary totals = Sales register totals for the same period.
- GST rate-wise total tax = Σ Output tax ledger credits for the period (tie-out test).
