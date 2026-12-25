# 25 — Bank Book and bank statement import (T-231)

## Purpose
Akash 25 Dec 2026: a **Bank Book** menu with all bank transactions, and in it an option to import a bank statement PDF of any bank, password protected or not. Bank-wise password patterns are kept in one place that no screen shows. If they do not open a PDF, the password is asked and its pattern saved when it can be told.

**Status: built and tested with invented sample statements only (`tests/fixtures/bank-statements`). Not yet tried on a real statement of any bank.**

## Who
- **Bank Book** (Accounting voucher → Bank book, and Reports → Registers): everyone who can open the company.
- **Import**: the main admin and group admins ("group manager" = the admin panel's Group admin role, confirmed by Akash 25 Dec), while they have the subscriber's account open through Impersonate / Switch subscriber. Business owners do not see the button; the page is closed to them (403) and the API answers `403 FORBIDDEN`. Check: `BankStatementService::allowed()`.

## Bank Book
The `bank-book` report with its own menu entry: all bank accounts together (with a Bank account column) or one account with running balance; Deposit, Withdrawal, Ref / cheque no., the narration under the ledger name, totals, print, PDF, Excel.

## Import, step by step
1. Choose the bank account (a ledger in the group Bank Accounts) and the PDF (10 MB at most).
2. A protected PDF is tried with the saved passwords and patterns. If none opens it, the password box appears.
3. The entries are listed with date, particulars, withdrawal, deposit, balance, a suggested ledger and a status. Nothing is in the books yet.
4. Many at once (Akash 25 Dec): search (every word must be in the text, reference, date, amount, ledger or voucher number; "suspense" finds entries without a ledger), tick the box in the heading to select all shown, choose one ledger and press **Assign ledger**. **Don't save** / **Save these** choose which entries Save takes. A new search clears the selection.
5. **Save** makes a Receipt for each deposit and a Payment for each withdrawal, dated as in the statement.

## Rules
0. Assign ledger also works on entries already saved: the ledger is changed in their voucher through `VoucherService::update` (History, month lock and Tally rules hold). A voucher with several ledgers or settled bills is left as it is, with the reason on the line.
1. Entries are saved only through `VoucherService::create`, each in its own transaction with a `client_uuid` made from the line, so pressing Save twice makes nothing twice. Month lock and closed years hold: such a line stays in the list with the reason.
2. Ledger suggestion (`LedgerGuess`): what was chosen before for the same text → a party whose name or mobile is in the text → Cash for ATM / cash entries, bank charges, interest. An entry without a ledger goes to **Suspense A/c** (made when first needed, group Suspense A/c); it can be moved by editing the voucher.
3. The same entry in an earlier statement of that account = "In books", not saved again. An entry typed by hand (same account, side and amount, within 5 days; 90 days when the cheque / reference number is the same) = matched and not saved unless chosen with "Save these".
4. Every amount is checked with the balance printed beside it. An entry that does not agree is marked "Check amount" and is not hidden.
5. If the statement prints another account number than the ledger has, a warning is shown.
6. The PDF is deleted as soon as it has been read. One that waits for its password is dropped after a day.
7. A scanned PDF (picture, no text) cannot be read; the message says so.

## Passwords
- `bank_password_patterns`: the one place for all banks. `bank` (first four letters of the IFSC), `pattern`, `source` (`known` = seeded in the migration, `learnt`), `uses`. No screen, API answer or log shows it. The seeded ones come from public web pages that do not always agree, so they are best guesses; a wrong one only fails to open the file.
- Pattern parts: `{name:4:lower|upper|title}`, `{dob:DDMM|DDMMYY|DDMMYYYY|YYYY}`, `{cust}`, `{acct}`, `{mobile}`, `{pan}`, `{pan:lower}`; a negative number takes the last digits (`{mobile:-5}`). Anything else is a separator.
- `bank_account_secrets`: per bank account, encrypted with the app key: the password that worked, and names / numbers read from the statement that build the next one. Hidden from arrays and JSON.
- Both passwords a PDF can have are accepted: the one for opening and the owner's.
- At most 250 tries per file; the PDF is parsed once.
- After a typed password opens a file, `PasswordBook::explain()` looks for the parts it is made of. Found = the pattern is saved for that bank and used for every subscriber. Not found = only the password is kept, for that account.

## Reading a PDF
`StatementPdf` (package `prinsfrank/pdfparser`) gives words with their place on the page. `StatementParser` finds the heading row (date, narration, ref, withdrawal / deposit or one amount column with Dr / Cr, balance), puts words under the headings, joins text that runs over several lines, and turns newest-first statements round. There is no code per bank. Not supported: the old "R5" encryption, scanned pages.

## Data
`bank_password_patterns`, `bank_account_secrets`, `bank_statements` (locked / review / done), `bank_statement_lines` (new / matched / duplicate / imported, `voucher_id`).

## Code
`app/Domain/BankStatements/`, pages `BankBook` and `ImportBankStatement`, `Api\V1\BankStatementController`. API: [22-rest-api.md](22-rest-api.md) § Bank statements.

## Acceptance criteria
- [x] Protected and open sample PDFs give the right entries, opening and closing balance.
- [x] Unknown password is asked once; the next statement of that account opens by itself; a pattern learnt at one bank account opens another account of the same bank.
- [x] Owners cannot import (web and API); another company's statement answers 404.
- [x] Same statement twice makes no second entry; entries typed by hand are recognised.
- [ ] One real PDF of each bank in use read correctly.
