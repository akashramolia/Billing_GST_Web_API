# 27 — GST returns: GSTR-1, IFF, GSTR-3B, GSTR-2A / 2B

Menu GST utility (Akash's list, 24–25 Dec 2026). Task T-243. Code: `app/Domain/Gst/Returns`, reports `gstr-1`, `gstr-3b`,
`gstr-2a`, `gstr-2b` (web page, PDF, Excel and API like every other report).

## Return period
Picked by month (`return_month=2026-12`; nothing picked = last month). `return_type`: `monthly`, `iff` (first two months of a quarter,
registered buyers only), `quarterly`, `quarterly_iff` (the quarter, but B2B bills and notes only of its last month).

## GSTR-1
Posted sales and credit notes. The GSTIN printed on the bill decides B2B or B2C.

| Table | Content |
|---|---|
| 4A B2B | bills with a GSTIN, per GST rate |
| 5A B2C large | inter-state bills without GSTIN above ₹1,00,000 |
| 7 B2C small | other bills without GSTIN per place of supply and rate, less their credit notes; Meesho and Flipkart bills always (module 31) |
| 9B notes | registered; unregistered only when the bill was B2C large |
| 8 nil | lines with GST 0%. The books don't tell nil rated, exempt and non-GST apart, so all go under nil rated |
| 12 HSN | B2B and B2C apart, less credit notes; services as unit NA without quantity |
| 13 documents | first and last number per series; cancelled = numbers in between that are cancelled or deleted |

`meta.notes` lists what to correct first: no HSN, wrong GSTIN, no place of supply. Not included: amendments (9A, 9C, 10), exports, SEZ,
advances, supplies through e-commerce operators.

## GSTR-3B
3.1, 3.2, 4 (ITC), 5 and 6.1. Debit notes lower the ITC. An expense with ITC off is counted in 4(A)(5) and taken out in 4(B)(1).
6.1 uses only the credit of the period, in the order of rule 88A; the credit balance on the portal is not known here.

## GSTR-2A / GSTR-2B
The JSON file from the portal is uploaded (web button, `POST /gst-statements`). It must be of the company's GSTIN. A new file of the same
month replaces the earlier one. Read: B2B, credit / debit notes and their amendments. Not read: import of goods, ISD.

Matching with purchases, GST expenses, fixed assets and debit notes:
1. GSTIN and bill number (letters and digits only, leading zeros ignored), then
2. GSTIN and the same amounts within 45 days (`found_by_amount`).

Result: Matched (₹1 tolerance), Amount differs, Not in books, Not on portal. A bill the supplier filed in another uploaded month is not
called missing. Credit notes are minus amounts.

## Portal files
`export=json` on `gstr-1` and `gstr-3b`. The layout follows the portal's offline tools as published. **Not yet tried on the portal
itself**: open one file in the offline tool before relying on it.

## Tests
`GstReturnsTest` (known answers for every table, IFF and quarter, credit order, matching, refused files, API, isolation, web).
