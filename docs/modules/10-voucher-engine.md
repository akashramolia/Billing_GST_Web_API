# 10 — Voucher & Posting Engine (Core)

## Purpose
The Tally-style heart: every business transaction is a voucher that posts balanced ledger entries, stock movements and bill references, atomically, with numbering and audit.

## Scope
- **v1:** voucher types Sales, Purchase, Receipt, Payment, Journal, Credit Note, Debit Note; numbering series; create, edit, cancel, duplicate; idempotency; audit; FY lock checks.
- **Later:** Contra voucher (cash↔bank; v1 handled via Payment/Journal), Stock Journal, optional vouchers, post-dated cheques, recurring vouchers, approvals.

## Components
- `VoucherNumberService::next(company, fy, type, series)` — locks `voucher_series` row (`lockForUpdate`), returns formatted number and increments. Called inside the save transaction so a failed save rolls the number back (no gaps from failures).
- `PostingEngine::post(Voucher $v)` — builds entries from voucher type rules (below), validates Σ Dr = Σ Cr, writes `ledger_entries`, calls `FifoStockService` for item lines, writes `bill_references`.
- `PostingEngine::unpost(Voucher $v)` — removes entries/movements/bill refs (used by edit and cancel).
- Actions: `CreateVoucher`, `UpdateVoucher`, `CancelVoucher`, `DuplicateVoucher` (+ type-specific wrappers like `CreateSalesInvoice`).

## Posting rules
Notation: T = taxable total, C/S/I = CGST/SGST/IGST totals, R = round off (+ means added), G = grand total.

| Type | Debit | Credit |
|---|---|---|
| Sales | Party (or Cash for cash sale) G; Round Off if R<0 | Sales ledger(s) T (per line ledger, default `Sales`); Output CGST C, Output SGST S or Output IGST I; Round Off if R>0 |
| Purchase | Purchase ledger(s) T; Input CGST C, Input SGST S or Input IGST I; Round Off if R>0 | Party (or Cash) G; Round Off if R<0 |
| Credit Note (sales return) | Sales Return T; Output CGST/SGST or IGST | Party G (round off as sales, reversed) |
| Debit Note (purchase return) | Party G | Purchase Return T; Input CGST/SGST or IGST |
| Receipt | Cash/Bank ledger Σ | Each "received from" ledger its amount |
| Payment | Each "paid to" ledger its amount | Cash/Bank ledger Σ |
| Journal | lines marked Dr | lines marked Cr |

"Financial" credit/debit notes (no items, e.g. rate difference/discount) post to a chosen ledger instead of Sales/Purchase Return, with optional GST.

## Lifecycle
1. **Create:** validate → allocate number → save voucher + lines → `post()` → audit `created`. All in one `DB::transaction`. Accept `client_uuid`; if a voucher with that uuid exists for the company, return it (no duplicate).
2. **Edit:** allowed while status `posted` and FY not locked (both old and new dates). In one transaction: snapshot old (audit), `unpost()`, update voucher + lines, `post()`, rebuild FIFO from min(old date, new date). Number is kept unless a new one is typed (see Bill number); changing type is not allowed. Changing FY (date moved to another FY) not allowed in v1.
3. **Cancel:** reason required; `unpost()`; status `cancelled`, `cancelled_at`, `cancel_reason`; number kept and shown as "Cancelled" in registers with zero amounts; audit `cancelled`. Cannot be un-cancelled in v1.
4. **Delete:** not allowed for posted vouchers.
5. **Duplicate:** returns a new unsaved voucher pre-filled from the source (today's date, new number on save).

## Bill number (T-226)
- `voucher_number` is optional on create (empty = next automatic number) and on edit (missing = keep the number).
- Refused when another voucher of the same type and year has it (cancelled ones count), or when it was on a deleted voucher (`DUPLICATE_NUMBER`). Sales and credit notes: at most 16 letters, digits, `/` and `-` (GST Rule 46). A number a bill was changed *from* may be typed again.
- A number that fits a series takes that slot and moves the series past it; others go in the "Imported bills" series. `next()` skips numbers already in use.

## Month lock (T-227)
- `month_locks` has one row per locked month. `MonthLockService::assertOpen` runs on create, edit (old and new date), cancel and delete of every voucher type, and in the sales XML import preview. View, print, share and duplicate still work.
- The business locks a current or past month. `MonthLockService::canUnlock` decides who unlocks, from `billing.month_unlock_by`: `owner` (default, Akash 25 Dec: the business and Aristo admins) or `admin` (Aristo platform or group admin only, also while impersonating).
- Both actions are written to the company's History.

## Validation rules (all types)
- Month of the date is not locked.
- Date inside an unlocked FY of the company; not before books-beginning date.
- All ledgers/products belong to the company and are active.
- Σ Dr = Σ Cr (exact). Amounts > 0. At least one line.
- Party required for Sales/Purchase/CN/DN unless "Cash" is chosen.
- CN/DN: if linked to an original voucher, returned qty per product ≤ original qty − already returned.

## Bill-wise references
- Sales/Purchase with a party having `maintain_bill_by_bill` → `bill_references` `new` (bill no = voucher no for sales / supplier bill no for purchase, due date = date + credit days).
- Receipt/Payment lines may allocate amounts `against` existing bills, or `advance` / `on_account`.
- CN/DN may be adjusted `against` the original bill.
- Outstanding of a bill = new amount − Σ against amounts.

## Audit
`audits` row per create/update/cancel with full voucher + lines JSON snapshot, user, IP, user agent. Viewable on the voucher ("History" tab).

## Acceptance criteria
- Property test: any valid voucher → balanced entries.
- Edit doesn't create duplicate entries (entry count for voucher stable).
- Cancel removes effect from TB, stock, outstanding; number remains used.
- Concurrent creates produce unique sequential numbers.

## History (T-140)
Every voucher and master has a **History** item in its ⋮ / More menu (no History tab). It lists who created, edited, cancelled or deleted the record, when, and for an edit each changed field with its old and new value. See `docs/modules/22-rest-api.md` § History / audit.
