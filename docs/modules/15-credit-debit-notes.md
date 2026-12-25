# 15 — Credit Note & Debit Note

## Purpose
Sales returns / post-sale reductions (Credit Note) and purchase returns / post-purchase reductions (Debit Note), with GST reversal and stock adjustment.

## Scope
- **v1:** CN against customer, DN against supplier; **GST (item) note** with products, qty, tax and stock movement; **Financial note** without items (rate difference, discount) with optional GST; link to original invoice/bill (number + date) and pick lines from it; reason list; PDF; registers.
- **Later:** GSTR-1 CDNR/CDNUR export, auto time-limit check (GST allows CN declaration until 30 Nov of next FY — warn later).

## Fields
**Credit Note:** Voucher No (auto), Credit Note No (same as voucher no by default), Date*, Customer*, Original Invoice (picker; fills invoice no/date), Original Invoice No & Date (manual if not in system), Reason* (Sales return, Post-sale discount, Deficiency in service, Correction in invoice, Change in POS, Finalisation of provisional assessment, Others), Note type (GST item / Financial), Lines (Product, Qty, Rate, Taxable, GST %, CGST, SGST/IGST, Amount) or (Ledger, Amount, GST %), Totals, Narration.
**Debit Note:** mirror with Supplier and Original Purchase Bill.

## Behaviour & rules
1. Interstate decision copied from the original invoice when linked (place of supply must match), otherwise per party state.
2. CN posting: Dr Sales Return, Dr Output taxes / Cr Customer. DN posting: Dr Supplier / Cr Purchase Return, Cr Input taxes. (module 10)
3. Stock: CN item lines → stock **in** (returned goods); DN item lines → stock **out**. Financial notes → no stock.
4. Returned qty ≤ original qty − already returned (when linked).
5. Bill reference: CN adjusts `against` the original invoice bill (reducing outstanding) by default; user may leave on-account.

## Screens / API
Lists + entry like sales/purchase. API `/companies/{c}/credit-notes`, `/companies/{c}/debit-notes` (+ `calculate`, `cancel`, `pdf`, `share-link`).

**Web menu (T-236, T-237):** notes with stock are under Billing → Credit / debit note; notes without stock (`note_type` = `financial`: ledger, amount before GST, GST %) are under Accounting voucher → Journals. Both use the same number series.

## Acceptance criteria
- CN for 2 of 10 items on invoice of case 1 → Sales Return 200, CGST 18, SGST 18, customer −236, stock +2, invoice outstanding reduced by 236.
- Returning more than sold → rejected.
