# 05 — Ledger Master

## Purpose
Every account (party, bank, cash, sales, expense, tax) is a ledger under a group. All postings hit ledgers.

## Scope
- **v1:** create/edit/view/delete ledgers; opening balances; party details; bank details; ledger-wise transaction history (Ledger Book report); prevent deletion if used; auto-creation of system ledgers per company.
- **Later:** cost centres, interest calculation, multi-currency, TDS/TCS ledger types.

## Fields
Ledger Name* (unique per company), Under Group*, Opening Balance (default 0) + Balance Type (Dr/Cr), GST Applicable (Yes/No), GSTIN, PAN, Address, State, State Code (auto), Pincode, Mobile, Email, Credit Limit, Credit Days, Bank Name, Account No, IFSC, Maintain bill-by-bill (default Yes for debtors/creditors), Active.
For tax ledgers: Tax type (CGST/SGST/IGST/Other) and Input/Output — used only by system ledgers in v1.

## Behaviour & rules
1. Opening balance applies at the company's books-beginning date; Σ of all opening Dr must equal Σ opening Cr for a "balanced" opening — if not, the difference is shown in Trial Balance as "Difference in opening balances" (like Tally) and a warning appears on the dashboard.
2. Ledgers used in any `ledger_entries` or `bill_references` cannot be deleted → message "Ledger has transactions; deactivate instead".
3. System ledgers (`is_system`, `system_key`) cannot be deleted or moved to another group; renaming allowed.
4. Ledgers under Sundry Debtors/Creditors are parties; editing them here or in Client/Supplier master edits the same row.
5. IFSC format validated (`^[A-Z]{4}0[A-Z0-9]{6}$`).
6. Credit limit: when a sales voucher would push the customer's balance above the limit → warning (not block) in v1.

## Screens
Ledger list (search, filter by group, balance column), form, "Ledger Book" button opening module 17's ledger report.

## API
`GET/POST /companies/{c}/ledgers`, `GET/PUT/DELETE /ledgers/{id}`, `GET /ledgers/{id}/statement?from&to` (ledger book), `GET /ledgers/{id}/balance?date`.

## Acceptance criteria
- Ledger with entries cannot be deleted; without entries can.
- Ledger statement opening + Σ Dr − Σ Cr = closing, matches Trial Balance.
