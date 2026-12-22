# 11 — Sales Invoice (Sales Voucher)

## Purpose
Create GST tax invoices quickly; each invoice is the Sales voucher (posting + stock out in one go).

## Scope
- **v1:** create/edit/view/list; auto number series; customer required on every bill (T-215); party picker with "add new client" inline; product lines with auto rate/HSN/GST; discount %; live CGST/SGST/IGST; round off; terms; narration; PDF (selectable format, module 19); print; WhatsApp share; duplicate; cancel; stock reduction; due date from credit days; credit-limit warning.
- **Later:** barcode scan entry, shipping address / consignee, transport details (e-way), e-Invoice IRN/QR, multiple price lists, quotation/proforma/delivery challan → invoice conversion, recurring invoices, thermal print.

## Fields
Header: Series, Invoice No (auto, read-only), Date*, Customer* (required, T-215), Billing address (from party, editable on invoice), Party GSTIN (from party), Place of Supply* (default party state), Reverse Charge (Yes/No), Payment Terms / Credit days → Due date, Sales Ledger (default `Sales`), Invoice format (default from settings), Narration.
Lines: Product*, Description, HSN (auto), Qty*, Unit (auto), Rate* (auto from product), Discount %, Taxable (calc), GST % (auto), CGST, SGST, IGST (calc), Amount (calc).
The line amount before GST can also be typed, e.g. to round it (T-214, web + app, every item voucher): the rate is worked back from it with `GstCalculator::rateForTaxable` and stored at 4 dp; typing qty, rate or discount still updates the amount.
Footer: Taxable total, CGST, SGST, IGST, Round off, **Grand total**, amount in words, terms & conditions, bank details.

## Behaviour & rules
1. Totals via GST engine (module 09); posting via engine (module 10).
2. Stock out per goods line (FIFO, module 08). Blocked if stock would go negative, unless the company setting allows negative stock (default No).
3. Customer state ≠ company state ⇒ IGST automatically; changing Place of Supply recalculates.
4. Customer is required (Akash 22 Dec, T-215): web form and API (create/edit) refuse a sales bill without `party_ledger_id` with "Choose a customer for this sales bill.". For walk-in sales, make a client such as "Cash" and pick it. Bills saved earlier without a customer (posted to the system `Cash` ledger, name/mobile in `billing_name`, `billing_mobile`) still open, print and show in reports; an edit of one must pick a customer.
5. Edit/cancel per module 10. Cancelled invoices print with a "CANCELLED" watermark.
6. Invoice number unique per company + FY + series (Rule B5).

## Screens
Invoice list (date, no, party, taxable, tax, total, status, due; filters: date range, party, status) → actions View, Edit, PDF, Print, Share, Duplicate, Cancel. Fast entry screen (keyboard grid). Invoice view page (rendered like print).

## API
`GET/POST /companies/{c}/sales-invoices`, `GET/PUT /sales-invoices/{id}`, `POST /sales-invoices/calculate`, `POST /sales-invoices/{id}/cancel`, `POST /sales-invoices/{id}/duplicate`, `GET /sales-invoices/{id}/pdf?format=`, `POST /sales-invoices/{id}/share-link`.

## Acceptance criteria
- Invoice of TESTING §3 case 1 produces exact totals, entries, stock −10, number `INV/26-27/0001`.
- Editing qty updates entries and stock; no duplicate entries.
- PDF shows all mandatory GST invoice particulars (Rule 46: supplier name/address/GSTIN, serial no ≤ 16 chars, date, recipient name/address/GSTIN, HSN, description, qty+unit, value, discount, taxable value, rate & amount of each tax, place of supply with state, reverse charge, signature).
