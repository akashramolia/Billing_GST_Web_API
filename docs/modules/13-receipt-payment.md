# 13 — Receipt & Payment Vouchers

## Purpose
Record money received from customers/others and money paid to suppliers/expenses, with bill-wise adjustment and printable receipts.

## Scope
- **v1:** receipt and payment entry; modes Cash / Bank / UPI / Cheque; multiple party lines per voucher; bill-wise adjustment against outstanding bills; advance / on-account; reference (UTR/transaction no, cheque no & date); receipt/payment PDF; registers.
- **Later:** contra voucher type, bank reconciliation, post-dated cheques, payment reminders via WhatsApp/SMS, UPI QR on invoice, payment gateway links.

## Fields
**Receipt:** Voucher No (auto), Date*, Cash/Bank ledger* (Cash-in-Hand or Bank Accounts group), Payment mode*, UTR / Transaction No, Cheque No & date (if cheque), Lines: Received from ledger* + Amount* + bill allocations (bill, amount, type `against`/`advance`/`on_account`), Narration.
**Payment:** same with "Paid to" ledgers (supplier, expense, or any ledger), Reference No, Cheque No.

## Behaviour & rules
1. Receipt: Dr Cash/Bank (total) / Cr each party line. Payment: Dr each line / Cr Cash/Bank.
2. Payment mode `cash` requires a ledger from Cash-in-Hand; `bank/upi/cheque` requires Bank Accounts ledger.
3. Bill allocation total per line must equal line amount (remaining goes to `on_account` automatically if user chooses).
4. Allocation cannot exceed bill's outstanding.
5. Showing outstanding bills of the selected party (oldest first) with "auto-adjust FIFO" button.
6. Cash balance going negative → warning.
7. PDF: "Receipt" / "Payment Voucher" with company header, party, amount in words, mode, reference, bills adjusted, signature.

## Screens / API
Lists with filters (date, party, mode). API: `/companies/{c}/receipts`, `/companies/{c}/payments` (CRUD minus delete, `cancel`, `pdf`, `share-link`), `GET /companies/{c}/ledgers/{id}/outstanding-bills`.

## Acceptance criteria
- Receipt of 1,000 against invoice of 1,180 → invoice outstanding 180; customer outstanding report matches.
- Multi-line payment balanced and each ledger updated.
