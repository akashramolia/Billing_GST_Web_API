# 08 — Inventory & FIFO Valuation

## Purpose
Track stock quantity automatically from vouchers and value closing stock by **FIFO** for P&L, Balance Sheet and stock reports.

## Scope
- **v1:** automatic stock in/out from purchase, sales, credit note (in), debit note (out), opening stock; stock register; current stock report; FIFO valuation; low stock; negative stock setting.
- **Later:** stock journal/adjustment voucher (damage, physical count), godowns/locations, batch/expiry, manufacturing (BOM).

## Data
`stock_movements` (every in/out), `stock_fifo_layers` (remaining qty per inward lot). Services never create movements.

## Behaviour & rules
1. Only `PostingEngine` creates movements, in the same transaction as the voucher.
2. Inward (opening, purchase, credit note/sales return) → movement `in` + FIFO layer at the line's **taxable rate per unit** (purchase cost excl. GST; credit-note returns at the original sale's cost if linked, else current FIFO cost).
3. Outward (sale, debit note/purchase return) → movement `out`; consume layers oldest first; movement value = Σ consumed layer qty × rate (COGS).
4. **Back-dated entries:** if a voucher is created/edited/cancelled with a date earlier than the product's latest movement, rebuild that product's layers and outward values from that date forward (`FifoStockService::rebuild($product, $fromDate)`). Runs synchronously for small histories; queued if > N movements.
5. Closing stock value at date D = Σ remaining layers as of D. Used as "Closing Stock" in P&L (trading) and "Stock-in-Hand" in BS. Opening stock for the FY = closing of the previous day.
6. **Negative stock:** company setting `allow_negative_stock`, default **No** (D3, 15 Dec). When No, a sale/debit note that would take a product below zero on that date is blocked with "Insufficient stock: available X". When the company turns it on, the save is allowed with a warning; outward value uses the last known rate and the rebuild fixes it once stock arrives.
7. Cancelled vouchers → their movements removed, rebuild from that date.

## Reports
Stock Register (product-wise in/out/balance by date), Current Stock (qty, FIFO value), Low Stock — specified in module 16.

## API
`GET /companies/{c}/stock?as_of=` (current stock), `GET /products/{id}/stock-ledger`.

## Acceptance criteria
See TESTING §6 known-answer cases. Stock qty on product list = Σ in − Σ out at today.
