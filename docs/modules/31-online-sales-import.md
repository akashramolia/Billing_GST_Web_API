# 31 — Meesho and Flipkart sales and returns import

Asked by Akash on 25 Dec 2026: "I want to import meesho sales and sales return excel file. Import as B2C small. In that First merge all
entry state wise and need to reduce sales return from sales. Then in ledger party name Online Selling Through Meesho, product name like
Product HSN {HSN code}@{gstrate}%". Task T-260.
And: "Same way need to do for Flipkart. Need to merge state wise. Need to reduce sales return from sales base on event type. Ladger name
Online Selling Through Flipkart. Product name same as meesho." Task T-267.

Web: Tools & utilities → Data import & export → **Import Meesho sales** / **Import Flipkart sales** (also under
**Import online sales** on Sales invoices). API: `type=meesho` or `flipkart` on the import endpoints (module 22). Code: `OnlineSalesFile` (reads the
Excel files), `OnlineSalesImporter` (merge, preview, save), `MeeshoImporter` and `FlipkartImporter` (what differs).

## Meesho files
Meesho's GST report is a ZIP with `tcs_sales.xlsx` and `tcs_sales_return.xlsx`. Columns are found by heading: `end_customer_state_new`,
`hsn_code`, `gst_rate`, `quantity`, `total_taxable_sale_value` (needed), `tax_amount`, `total_invoice_value`, `gstin`, `month_number` (used
when there). **The headings come from published guides, not yet from a real file.** Returns may be plus or minus amounts. Max 20,000 rows a file.

## Flipkart file
One monthly report (checked with a real one, Nov 2026), sheet **Sales Report**, all values as text. State = `Customer's Delivery State`, HSN, `Item Quantity`,
`Taxable Value`, rate = IGST + CGST + SGST rate, month = `Buyer Invoice Date`.
- `Event Sub Type`: Sale = sales. Return and Cancellation (Event Type Return) = taken off. Return Cancellation = the return did not happen, so it lowers the returns.
  Anything else stops the import. The event decides plus or minus: quantities are plus on returns too.
- Rows with a `Business GST Number` are B2B: left out with a note.
- Sheet **Cash Back Report** (bank offers that Flipkart pays to the seller, with GST and TCS) is left out; the preview shows its total. Decided by Akash 25 Dec: Sales Report only.

## Rules
1. The user picks the month; it must be over, in an open year and month. Bills are dated its last day.
2. Orders are added up per state, HSN and GST rate: sales less returns.
3. One sales bill per state, one line per HSN and rate, party `Online Selling Through Meesho` / `… Flipkart` (made under Sundry Debtors), place of supply =
   the state. Own state = CGST + SGST, others = IGST.
4. Where returns are more than sales for a state, HSN and rate, the difference is a **credit note** (a bill can not be minus).
   GSTR-1 then shows the minus in table 7.
5. GST is worked out on the merged taxable value. A difference under ₹1 from the files is kept as round-off, so the party owes what the files say.
6. Any row that can not be used (unknown state, GST rate not in GST tax masters, not a number) stops the whole month, so a month is never half in the books.
   Rows of another GSTIN are left out with a note.
7. Same month again: states already in the books are skipped. Delete a bill to import it again.
8. Numbers come from their own series (`MS/…`, `FK/…`, credit notes `MSR/…`, `FKR/…`), so the company's own bill numbers have no gaps.
9. Stock is not touched, unless "Reduce stock" is on: the products only stand for an HSN and a rate.

## GST returns
`vouchers.sales_channel` = `meesho` or `flipkart` marks these bills. In GSTR-1 they are always B2C small (table 7), even above ₹1,00,000 for another
state and even if the party ledger has a GSTIN, and they are not counted in table 13. A note reminds the user to fill table 14 (sales through e-commerce operators) and
the marketplace's invoice numbers in table 13 on the portal; both are not built.

`vouchers.moves_stock = false` keeps stock alone, also when the bill is edited.

## Not confirmed by Akash
Credit note for minus states, own number series, stock not touched, whole month stopped by a bad row.

## Tests
`MeeshoImportTest`, `FlipkartImportTest`.
