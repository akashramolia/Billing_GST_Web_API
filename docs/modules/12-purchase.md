# 12 — Purchase (Purchase Voucher)

## Purpose
Record supplier bills; increases stock and input GST credit; posts the purchase voucher.

## Scope
- **v1:** create/edit/view/list; internal voucher number (auto) + supplier bill no & date; supplier picker; product lines; input CGST/SGST/IGST; round off; stock increase; supplier-wise history; purchase register; cancel; duplicate.
- **Later:** purchase orders, GRN, RCM posting, import of goods (IGST on import), expenses-with-GST without items (v1: use "Financial" line via Journal/Payment), attach bill image.

## Fields
Voucher No (auto), Supplier Bill No*, Supplier Bill Date*, Date (entry date, default bill date)*, Supplier* (or Cash), Supplier GSTIN (auto), Place of supply / interstate (auto from supplier state vs company state; editable), Reverse Charge, Purchase Ledger (default `Purchase`), Narration. Lines: Product*, HSN, Qty*, Unit, Rate*, Discount %, Taxable, GST %, CGST, SGST, IGST, Amount. Totals as sales.

Charges (T-273): loading, freight, packing and the like have their own rows under the items: Ledger* (any expense ledger), Amount before GST*, GST %, Name on the bill. They post Dr to that ledger with their GST to Input GST, and move no stock. In the API they are `items[]` with `ledger_id`, `amount`, `gst_rate` and no `product_id`.

## Behaviour & rules
1. Duplicate check: same supplier + same supplier bill no in the same FY → block with message (prevents double entry).
2. Stock in at taxable rate per unit (FIFO layer).
3. Posting per module 10.
4. Bill reference `new` on supplier ledger with supplier bill no and due date.

## Screens / API
List + entry screen like sales. API: `/companies/{c}/purchases` with same sub-routes as sales (`calculate`, `cancel`, `duplicate`, `pdf`).

A bill can also be read from the supplier's PDF: [module 29](29-purchase-bill-from-pdf.md).

## Acceptance criteria
- Intra-state purchase posts Input CGST/SGST, supplier credited, stock +qty at cost.
- Same supplier bill no twice → rejected.
