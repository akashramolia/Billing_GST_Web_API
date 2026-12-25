# 26 — Challans, proforma, stock, GST expense and fixed asset vouchers; salesmen

Asked by Akash 24–25 Dec 2026 (menu list, "start building all items which are missing"). Tasks T-239..T-242.

## Purpose
The documents of the menu that did not exist. All are extra `VoucherType`s on the same engine (module 10), so numbering,
edit, cancel, delete, PDF, history and month lock work the same way.

| Type | Menu | Prefix | Accounts | Stock |
|---|---|---|---|---|
| `delivery_challan` | Billing → Sales | DC | none | out, until billed |
| `proforma` | Billing → Sales | PI | none | none |
| `purchase_challan` | Billing → Purchase | PCH | none | in, until billed |
| `stock_journal` | Billing → Stock voucher | STK | none | in and out |
| `gst_expense` | GST expenses voucher | EXP | expense Dr, input GST Dr, supplier or cash/bank Cr | none |
| `asset_purchase` | GST expenses voucher | AST | fixed asset Dr, input GST Dr, supplier or cash/bank Cr | none |

"None" types (`VoucherType::isMemo()`) write no ledger entries and stay out of the Day Book, GST reports and Tally.

## Rules
- **Billing a challan / proforma**: one bill can take several open ones of the same party. `vouchers.billed_in_id` points to the
  bill. The bill then owns the stock movements; goods up to the challan's quantity keep the **challan's date**, more goods move on
  the bill's date, fewer goods means the rest is back in stock. The purchase bill's rate becomes the cost.
- A billed challan can't be edited, cancelled, deleted or billed twice (`VOUCHER_BILLED`). Cancelling or deleting the bill opens it
  again and its stock moves again.
- An edit that does not send `source_voucher_ids` keeps the links. The web form shows them read-only on a saved bill.
- **Stock voucher**: each line is stock in or out (stored as Dr / Cr). Out goes at FIFO cost, in at the typed rate or the last known
  cost. No ledger entries: the value reaches P&L through closing stock.
- **GST expense / fixed asset**: ledger lines with an amount before GST. Expense lines need a ledger of nature Expense, asset lines
  one under Fixed Assets. Supplier, or the cash / bank ledger it was paid from (then no bill stays open). `itc_eligible = false` adds
  the GST to the cost and leaves it out of the ITC register and rate-wise input. The same supplier bill number can't be used twice
  across purchases, expenses and assets. Reverse charge is not handled here.
- In Tally these two go as vouchers of a type under *Purchase* (module 24).
- **Salesmen**: master with name, mobile, active. Optional on sales bills, challans and proformas. A credit note against a bill takes
  the bill's salesman. Used salesmen can't be deleted, only made inactive. Report `sales-register-salesman` (net of returns).

## API
`/delivery-challans`, `/proforma-invoices`, `/purchase-challans`, `/stock-vouchers`, `/gst-expenses`, `/fixed-assets` (same routes as
the other vouchers), `/salesmen`, `POST /vouchers/bill-payload`. Fields: module 22.

## Tests
`NewDocumentsTest` (stock dates, billing, re-opening, postings, ITC, API, isolation, web forms, PDFs).
