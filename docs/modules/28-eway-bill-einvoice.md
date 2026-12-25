# 28 — E-way bill and e-invoice (T-245)

Menu (Akash 24 Dec): Billing → E-way bill (generate, cancel, register, print) and E-invoice (generate, cancel, register); Tools & utilities → both logins.

## How it works now
There is no direct connection to the government portals. The user downloads a file here, uploads it on the portal and brings the number back:
1. **E-way bill**: add transport details → tick bills → download JSON → "Generate bulk" on ewaybillgst.gov.in → enter the 12-digit number. Valid until = one day per 200 km (20 km for over dimensional cargo), ending at midnight; it can be changed.
2. **E-invoice**: tick bills → download JSON → "Bulk upload" on the e-invoice portal → upload the portal's JSON answer (IRN, Ack, signed QR code), or type the IRN of one bill.

A direct connection needs an API provider (GSP) chosen and paid by Akash. The login pages keep the API user name and password for it (password encrypted, never shown or returned, not in backups).

## Rules
- E-way bill for posted sales, delivery challans, purchases, credit and debit notes with stock that hold goods. Shown by default above ₹ 50,000 (`billing.eway_bill_above`); some states have another limit inside the state, so smaller bills can be shown too.
- Portal codes: sale and purchase = Supply (1); credit note = Sales return (7), document CHL; debit note = Other (8) "Purchase return", CHL; challan = reason chosen by the user, CHL. A bill without tax is BIL.
- E-invoice for posted sales and credit notes to a buyer with GSTIN; always B2B (exports and SEZ are not covered). One IRN for a bill for ever: after a cancel make a new bill.
- `PortalDocument::problems()` names what is missing (PIN codes, address, state, HSN, number longer than 16) before a file is made.
- The signed QR code names seller, number, type and total; all four must fit the bill. The portal's signature itself is not checked.
- Cancel within 24 hours, on the portal first; then noted here. An e-way bill goes before its e-invoice.
- `PortalDocuments` (called by VoucherService): a bill with an active IRN can't be edited, cancelled or deleted; one with an e-way bill can't until 24 hours have passed. Anything that ever had a number can't be deleted.
- Prints: IRN, Ack, QR code and e-way bill number on all five bill designs; the e-way bill has its own one-page PDF.

## Not tried yet
The files follow the published formats (e-way bill bulk 1.0.0621, e-invoice schema 1.1) but have not been uploaded to the real portals. Try one bill of each first.

## Code
`app/Domain/Gst/Portal/*`, `app/Actions/Gst/*`, `EwayBillController`, `EInvoiceController`, `PortalLoginController`, `PortalRegister` report, pages `EwayBill*`, `EInvoice*`, tables `eway_bills`, `e_invoices`, `portal_logins`. Tests: `GstPortalTest`.
