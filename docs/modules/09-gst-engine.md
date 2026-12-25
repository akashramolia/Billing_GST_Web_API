# 09 — GST Engine

## Purpose
One place that computes Indian GST for every voucher line and total, used by web, API, PDF and reports. Server is authoritative.

## Scope
- **v1:** CGST/SGST vs IGST decision, per-line tax, discount, tax-inclusive rates, round off, GSTIN/PAN validation, state codes, rate-wise summaries, HSN summary data.
- **Later:** cess, composition, TCS/TDS, RCM posting, SEZ/export (LUT, zero-rated with/without payment), e-Invoice IRN/QR, e-Way bill, GSTR-1/3B JSON.

## Components
- `StateCodes` — seeded `states` table (all states + UTs with GST codes, incl. 97 "Other Territory"; 96 "Foreign Country" for later).
- `GstinValidator` — format regex, checksum (mod-36 algorithm), state match, PAN extract.
- `GstCalculator::line(qty, rate, discountPct, gstRate, isInterstate, rateIncludesTax): LineResult`
- `GstCalculator::totals(lines[], roundOff: bool): TotalsResult`
- `GstCalculator::rateForTaxable(line, taxable): ?string` (T-214) — the 4 dp rate that gives a typed line amount (taxable, after discount, before GST): `rate = taxable × 100 / (qty × (100 − discountPct))`, × `(100 + gstRate) / 100` when the rate includes tax, then the 4 dp rate within ±0.0005 whose `line()` gives exactly that taxable (or the closest; very large quantities can land a few paise off). Null for qty 0 or 100% discount.

## Calculation (exact order)
1. `gross = qty × rate` (if rate includes tax: `rate_ex = rate × 100 / (100 + gstRate)` first, 4 dp).
2. `discount_amount = round(gross × discountPct / 100, 2)`; `taxable = round(gross − discount_amount, 2)`.
3. Intra-state: `cgst = round(taxable × gstRate/2 / 100, 2)`, `sgst = same`, `igst = 0`.
   Inter-state: `igst = round(taxable × gstRate / 100, 2)`, `cgst = sgst = 0`.
4. `line_total = taxable + cgst + sgst + igst`.
5. Voucher: `taxable_total = Σ taxable`, tax totals = Σ line taxes, `before_round = taxable_total + taxes`.
6. If company round-off ON: `grand_total = round(before_round, 0)`, `round_off = grand_total − before_round` (range −0.50…+0.49 → posted to Round Off ledger).
All rounding `HALF_UP`. Money via BigDecimal.

## Interstate decision
`is_interstate = (company.state_id ≠ place_of_supply_state_id)`. Place of supply defaults: sales → party state (or company state if party has none / B2C local); purchase → company state (supplier state is used to decide: `supplier.state ≠ company.state` ⇒ IGST). User can override place of supply on the voucher.

## Validations
- GST rate ∈ configured list. HSN format check (warning).
- Unregistered company (`gst_registration_type = unregistered`) → no tax on sales (tax fields hidden, rate forced 0 on sales), "Bill of Supply" title.
- Reverse charge flag: stored, printed "Tax payable on reverse charge: Yes". Posting unchanged in v1 (later task).

## Summaries produced
- Rate-wise: for each rate 0/5/12/18/28 → taxable, CGST, SGST, IGST, total tax, invoice value.
- HSN-wise: HSN, UQC, qty, taxable, taxes (for GSTR-1 later).
- B2B vs B2C split (party with/without GSTIN) — for GSTR-1 later.

## API
`POST /companies/{c}/sales-invoices/calculate` (and purchases, credit-notes, debit-notes) → computed lines + totals without saving. `GET /gst-rates`, `GET /states`, `POST /tools/validate-gstin`.

## Acceptance criteria
All cases in TESTING §3 pass; web live totals equal server totals.

## GST tax masters (T-246)
Masters → GST tax masters lists the GST rates of the company with their CGST / SGST / IGST split, a description and an active switch.
Rules in `GstRateActions`: 0 to 100 with two decimals, no double rate, a rate used on a product or bill keeps its percentage and can't be
deleted, only made inactive. `GstRate::options()` feeds every GST % box: the active rates and the one already chosen. Items read from Tally
with another rate add it to the list. API: `/companies/{c}/gst-rates` (module 22). Tests: `GstTaxMastersTest`.
