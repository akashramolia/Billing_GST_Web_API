# 18 — Dashboard

## Purpose
At-a-glance health of the selected company for the selected FY.

## Scope
- **v1 tiles:** Today's Sales, This Month's Sales, Total Purchase (FY) (= Purchase Register total; debit notes and net in the tile's `sub`, T-146), Total GST (output − input, FY and month), Total Customers, Total Suppliers, Total Products, Low Stock Alerts (count + list top 10), Receivable and Payable totals, Cash + Bank balance.
- **v1 charts:** Monthly sales (bar, Apr→Mar), Monthly GST (stacked CGST/SGST/IGST), Sales vs Purchase line.
- **Quick actions:** New Sale, New Purchase, Receipt, Payment, Add Client, Add Product.
- **Later:** top customers/products, overdue invoices list with WhatsApp reminder, opening-balance-difference warning card (v1 shows a simple alert banner).

## Rules
- All figures exclude cancelled vouchers; sales figures are net of credit notes (label clearly "Net sales").
- Computed with aggregate queries; cache per company for 60 s and bust on voucher save.

## API
`GET /companies/{c}/dashboard?fy=` → `{ tiles: {...}, charts: { monthly_sales: [...], monthly_gst: [...] }, low_stock: [...] }`.

## Acceptance criteria
Tile values equal the corresponding reports for the same period.
