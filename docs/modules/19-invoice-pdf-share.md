# 19 — Invoice Formats, PDF, Print & WhatsApp Share

## Purpose
Professional GST invoice PDFs (and voucher PDFs), selectable formats, printing, and sharing.

## Scope
- **v1:** 5 invoice formats (templates) — **Classic** (bordered), **Modern** (clean, logo header), **Compact** (A5 / half-page), **Traditional (boxed)** (code `tally`: header boxes, Sl/Description/HSN/Quantity/Rate/per/Amount, tax and round-off lines in the item box, HSN tax table, tax in words, PAN, declaration) and **Memo style** (code `miracle`: name band, Debit Memo / Cash Memo, M/s. party box, SrNo/Product/HSN/Qty/Rate/GST %/Amount, GSTIN and bank box, GST and bill amount in words, rate-wise Central/State tax, terms). Company default format + override per invoice. Labels never use another software's brand name (T-213, Akash 21 Dec); the codes `tally` / `miracle` stay so saved settings keep working. Original / Duplicate / Triplicate copy labels. Logo, signature, bank details, terms, amount in words, HSN-wise tax summary table, QR for UPI (optional, if UPI ID set). PDFs for receipt, payment, CN, DN, journal. Report PDFs. Browser print (web) from the PDF. WhatsApp share via public link.
- **Later:** thermal 58/80 mm format + Bluetooth printing (app), custom template designer, e-Invoice IRN QR, email invoice to customer.

## Behaviour & rules
1. PDFs rendered server-side with dompdf from Blade views in `resources/views/pdf/`. Fonts: DejaVu Sans (₹ glyph) + a Devanagari-capable font for Hindi names.
2. Templates are registered in `invoice_templates` (code, name, view, paper size). Adding a template = new Blade view + one entry in `App\Pdf\InvoiceDesigns::ALL` (the seeder, web pickers and API validation all read that list; the deploy re-runs `ReferenceDataSeeder`, which seeds the row).
3. Header and footer are fixed on every page (T-216, Akash 23 Dec). The header (company, title, party / invoice-number block, column titles) is the item table's `<thead>`, which dompdf repeats; the footer (`#pdf-footer`, position fixed) holds bank details, terms and signatory and is the same on every page. `App\Pdf\FixedPagePdf` renders the footer alone to measure it, keeps that much room at the bottom of each page, then adds empty item rows so the totals row (`#pdf-end`) sits right on the footer of the last page; it writes "Page X of Y" and "Continued on next page" on the footer's last line and carries the item column lines down to the footer on pages that end early. Totals print once, on the last page. Rows never split. Reports, P&L / Balance Sheet and receipt / payment / journal PDFs repeat their header block on every page too.
4. Cancelled → "CANCELLED" watermark.
5. **WhatsApp share (web):** `POST .../share-link` creates `shared_links` token (expires 7 days) → opens `https://wa.me/<party mobile>?text=<message with link>`; the link `/billing/s/{token}` streams the PDF. Message template per company setting ("Dear {party}, please find invoice {no} for ₹{total}: {link}").
6. **App share:** app downloads PDF via API and uses the OS share sheet (WhatsApp shows there); link-based share also available.
7. **Payment QR (T-223, Akash 24 Dec):** `App\Pdf\UpiQr` makes a QR for each sales bill: `upi://pay?pa&pn&mc&tr&am&cu=INR&tn`, where `am` is the bill's grand total and `tn` the bill number. The payee is read from the QR image uploaded in settings (UPI link or Bharat QR; the result is cached by file path), else the company's `upi_id`. A business QR's merchant code and fixed reference (`mc`, `tr`) are kept; an amount or signature in the uploaded QR is never copied, nor is the reference of a QR that has its own amount. There is no `mam`, so payment apps that follow the UPI spec lock the amount. An image that cannot be read as UPI, with no `upi_id` saved, prints as uploaded. Cancelled bills print no QR.
8. Print: web opens PDF in new tab with print dialog.

## API
`GET /.../{type}/{id}/pdf?format=classic|modern|compact|tally|miracle&copy=original` (binary `application/pdf`), `POST /.../{id}/share-link` → `{url, expires_at}`, `DELETE /share-links/{id}`.

## Acceptance criteria
- Each format renders case-1 invoice with all Rule 46 particulars and correct totals.
- 60-line invoice paginates cleanly.
- Expired/revoked link returns 404.
