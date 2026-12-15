# 14 — Journal Voucher

## Purpose
Adjustment entries between any ledgers: depreciation, provisions, outstanding/prepaid expenses, corrections, opening adjustments, contra (cash↔bank) in v1.

## Scope
- **v1:** multi-line Dr/Cr entry; running Dr and Cr totals and difference; must balance to save; narration per voucher and per line; bill-wise allocation on party lines; templates (presets) for Depreciation, Outstanding Expense, Prepaid Expense, Provision (they only pre-select ledger groups and narration text).
- **Later:** recurring journals, reversing journals (auto-reverse on next period start).

## Fields
Voucher No (auto), Date*, Lines (Dr/Cr, Ledger*, Amount*, line narration), Narration.

## Behaviour & rules
1. Σ Dr = Σ Cr, else `UNBALANCED_VOUCHER` with the difference shown.
2. Same ledger may not appear on both Dr and Cr in one voucher (warning).
3. No stock effect in v1.

## Screens / API
Entry grid with live totals. API `/companies/{c}/journals` (CRUD minus delete, `cancel`, `pdf`). Journal Register report (module 17).

## Acceptance criteria
- Unbalanced voucher cannot be saved on web or API.
- Depreciation preset posts Dr Depreciation (Indirect Expenses) / Cr Fixed asset ledger.
