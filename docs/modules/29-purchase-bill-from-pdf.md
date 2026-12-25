# 29 — Purchase bill from PDF (T-247)

## Purpose
Akash 25 Dec 2026: "I want to add purchase bill base on pdf like this" (a supplier's tax invoice PDF). Upload the PDF, check what was read, save the purchase. Works for any supplier's layout; there is no code per supplier.

## Steps (web: Billing → Purchase → Purchase bill from PDF, or "Add from PDF" on the purchase list)
1. Choose the PDF (10 MB at most) and press Read bill.
2. Supplier, bill no., dates and lines are shown; everything can be corrected, and lines removed.
3. Save makes the purchase (stock, input GST, supplier balance) through `VoucherService::create`.

## Rules
1. **Supplier**: found by GSTIN, else by name. Not found = added on save with GSTIN, PAN, address, pincode and state. A name already used by a customer gets " (Supplier)".
2. **Product**: the product this supplier's name was saved as before, else the same name (spaces, signs and capitals apart). Not found = added on save with HSN, unit, GST % and purchase rate (sales rate 0). If another product is chosen, the supplier's own name stays as the line's description, and the next bill finds the product by it.
3. **Our GST engine works out the bill.** If it agrees with the printed total within a rupee, the supplier's round-off is used and the totals are equal to the paisa. If not, a warning shows both totals; saving is still possible.
4. Warnings: total differs, no total found, bill made out to another GSTIN, IGST / CGST differs from the supplier's state, bill already in the books (the save is then refused as in module 12). Problems that stop the save: empty name, bill no. or date, wrong figures, a GST % not in the company's GST tax masters.
5. Supplier, products and purchase are saved in one transaction. The draft carries a `client_uuid`, so saving twice makes one purchase.
6. The PDF is deleted once read; nothing is stored until Save.
7. Loading, freight, packing and similar amounts before GST are booked to an expense ledger, not to a product (T-273, Akash 25 Dec: "it should go to charges ledger"). `ChargeLedgers` picks the ledger: the one this supplier's charge went to before, else an expense ledger of that name or kind, else a new one under Direct Expenses (Loading & Unloading Charges, Packing Charges, Freight & Forwarding Charges, Insurance Charges, Other Purchase Charges). The user can choose another ledger, or say "It is a product" / "It is a charge" on the line. Lines of the item table count as charges when their name has only such words.

## Reading (`BillParser`)
Words with their place come from `StatementPdf`. The heading row of the item table is found by its names; each figure goes under the nearest heading and is proved with quantity × rate − discount = amount. GST % is taken from the line, the HSN tax summary, or the bill's only rate. Rates that include GST are worked back. Copies (original, duplicate) in one file are read once.

**Not read:** scans and photos (no text in the PDF), PDFs with a password, charges after GST (TCS), a discount on the whole bill (the warning shows).

## Code
`app/Domain/Purchases/`, page `PurchaseFromPdf`, `Api\V1\PurchaseBillPdfController`. API: [22-rest-api.md](22-rest-api.md) § Purchase bill from PDF. Sample bills: `tests/fixtures/purchase-bills/make.cjs`.

## Acceptance criteria
- [x] Akash's sample bill is read and saved with the same total (₹ 2,048.00).
- [x] Seven sample layouts and our five invoice designs are read, within the state and from another state.
- [x] Same bill twice is refused; another account gets 404.
- [x] App screen (T-248, app PR 39).
- [x] Two more real bills Akash sent (₹ 2,788.00 and ₹ 3,843.00) are read with the same total.
- [x] A bill drawn in pieces by Crystal Reports, with loading and forwarding below the table, is read (T-266; Akash's bill of ₹ 16,334.00).
