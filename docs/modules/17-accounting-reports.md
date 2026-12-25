# 17 — Accounting Reports

## Purpose
Tally-style books and final accounts, computed live from `ledger_entries` + opening balances + FIFO closing stock.

## Common features
Date range, monthly summary toggle, FY selector, ledger filter, group filter, PDF + XLSX export, drill-down (group → ledger → voucher), cancelled vouchers excluded, "Difference in opening balances" shown when openings don't tally.

## Reports
| # | Key | Report | Notes |
|---|---|---|---|
| 1 | `day-book` | Day Book | All vouchers in date range: date, type, no, party/particulars, Dr, Cr |
| 2 | `cash-book` | Cash Book | Ledger book for Cash-in-Hand ledgers with running balance |
| 3 | `bank-book` | Bank Book | All bank accounts or one; own menu entry, see module 25 |
| 4 | `ledger` | Ledger Book | Opening, entries (date, particulars = contra ledger(s), voucher type/no, Dr, Cr, running balance), closing; monthly summary view |
| 5 | `group-summary` | Group Summary | Group → sub-groups/ledgers with opening, Dr, Cr, closing |
| 6 | `trial-balance` | Trial Balance | Group-wise (collapsible) or ledger-wise; closing Dr/Cr; totals must match; opening/period/closing columns option |
| 7 | `profit-loss` | Profit & Loss A/c | Trading section: Opening stock + Purchases (net of returns) + Direct exp vs Sales (net of returns) + Direct income + Closing stock (FIFO) ⇒ Gross profit; then Indirect exp/income ⇒ Net profit |
| 8 | `balance-sheet` | Balance Sheet | Liabilities (Capital incl. current P&L, Loans, Current Liabilities incl. Duties & Taxes, Creditors) vs Assets (Fixed, Investments, Current Assets incl. Closing stock, Debtors, Cash, Bank); must balance |
| 9 | `receivables` | Receivable Outstanding | Bill-wise for debtors with due dates and ageing |
| 10 | `payables` | Payable Outstanding | Bill-wise for creditors |
| 11 | `bill-wise` | Bill-wise Outstanding | Per party, each bill: amount, adjusted, pending, due, overdue days |
| 12 | `voucher-register` | Voucher Register | Any type, filterable |
| 13 | `journal-register` | Journal Register | |
| 14 | `payment-register` | Payment Register | Mode-wise totals |
| 15 | `receipt-register` | Receipt Register | Mode-wise totals |
| 16 | `credit-note-register` | Credit Note Register | With original invoice ref |
| 17 | `debit-note-register` | Debit Note Register | With original bill ref |
| 18 | `gst-input` | GST Input Tax Report | Input CGST/SGST/IGST by voucher, rate-wise, supplier-wise; less DN |
| 19 | `gst-output` | GST Output Tax Report | Output CGST/SGST/IGST by voucher, rate-wise, customer-wise; less CN; net payable = output − input |
| 20 | `cash-flow` | Cash Flow Statement | Simple direct method: opening cash+bank, inflows by ledger group, outflows by group, closing (v1); indirect method later |

## Rules
1. Closing stock in P&L/BS = FIFO value at period end (module 08). Opening stock for FY = FIFO value at FY start − 1 day (first FY: opening stock values of products).
2. Current-year net profit appears in BS under Capital Account as "Profit & Loss A/c".
3. FY carry-forward: next FY opening balance for BS ledgers = previous closing; income/expense ledgers start at zero; previous profit added to the `Profit & Loss A/c` ledger opening. Computed, not stored, so edits in an old FY flow forward automatically.
4. Trial Balance always balances; if not, it's a bug (test asserts it).
5. **Standard T-format and Amount-first T-format (T-142; labels renamed in T-213, codes unchanged)** for `profit-loss`, `pl-summary` and `balance-sheet` (`style=tally|miracle`, default tally):
   - **Standard T-format** (`tally`): P&L = Trading part (Opening Stock, Purchase, Direct exp, *Gross Profit c/o* | Sales, Direct income, Closing Stock) then P&L part (Indirect exp, *Nett Profit* | *Gross Profit b/f*, Indirect income). Blocks are primary groups (system groups shown even when nil); detailed lists sub-groups and ledgers, `expand=1` opens every level. Balance Sheet: Liabilities | Assets with `Profit & Loss A/c` = Opening Balance, Current Period, Less: Transferred.
   - **Amount-first T-format** (`miracle`): P&L = Income Particulars (left) | Expense Particulars (right); Net Profit "Transfer To Capital A/c" to each capital ledger with its share % (equal shares; `profit_to_capital=0` shows it as one Net Profit line). Blocks are the ledgers' own groups; amount printed before the name, group total under the amounts. `gross_profit=1` adds the trading part. Balance Sheet: Liability Particulars | Asset Particulars; this year's profit added to the capital ledgers.
   - Both: a balance-sheet group goes to the side its balance falls on (a liability group with a debit balance shows under Assets); a ledger against its block's side prints as `(-)`. Options: `detail=detailed|condensed`, `layout=horizontal|vertical`, `percent=1` (% of the side total), `show_zero=1`, `scale=none|thousands|lakhs|crores`.
   - One engine (`FinalStatement`) feeds the web page, API `meta.statement`, PDF (`pdf/reports/statement`) and Excel (`StatementSpreadsheet`).

6. **Ledger Book PDF layouts (T-281, Akash 25 Dec, two sample PDFs)**, for `ledger` with one `ledger_id`: `style=standard|tally|miracle`; no `style` = company setting `ledger_print_style` (default `standard`). Web: Reports page "PDF layout" (placeholder "Company default (…)") and Company settings "Ledger statement PDF". App: export sheet chips and Invoice design screen.
   - **Standard** (`standard`): the generic report PDF, as before.
   - **Traditional** (`tally`): A4; company name and address, party name, "Ledger Account", party address, period (`1-Apr-26 to 6-Nov-26`), "Page n". Columns Date (shown when it changes) | Particulars (`To` debit / `By` credit + the biggest other-side ledger in bold) | Narration (small, cut to one line) | Vch Type | Vch No. | Debit | Credit (Indian grouping). Opening balance is the first line (`To`/`By Opening Balance`). Every page but the last ends with "Carried Over" page totals and "continued ..."; the next page has a short header and "Brought Forward". Last page: Debit/Credit totals, "Closing Balance" on the smaller side (`By` for a debit balance), grand totals.
   - **Memo style** (`miracle`): A4; company name centred, address, "Account Statement For PARTY (CITY)", "From dd/mm/yyyy To dd/mm/yyyy", "Page : n" on every page. Two sides: Credit Particulars (left) | Debit Particulars (right); each line = amount (2 dp, no grouping), date, short type (Sale, Purc, BRct/CRct, BPmt/CPmt, Jrnl, CrNt, DrNt); bills add "Bill No <number>" under (purchase/debit note: supplier bill no.). Opening "DB/CR Opening Balance" bold at the top of its side. End: smaller side's subtotal, "DB/CR Closing Balance" bold, both totals double-ruled.
   - `App\Pdf\LedgerPdf` cuts the pages itself (fixed row heights, text fitted to its column), renders and checks dompdf printed exactly the planned pages, else plans again with less room. Rows carry `voucher_kind`, `payment_mode`, `main_account` for it; `meta.key` tells the exporter it is a ledger book.

## API
`GET /companies/{c}/reports/{key}?from&to&fy&ledger_id&group_id&monthly=1&export=pdf|xlsx`. P&L / Balance Sheet also take `style, detail, layout, expand, percent, show_zero, scale, gross_profit, profit_to_capital` (rule 5). Ledger Book takes `style=standard|tally|miracle` for its PDF (rule 6).

## Acceptance criteria
- After TESTING §3 scenario, TB totals equal, P&L net profit equals BS balancing figure, cash book closing equals cash ledger balance.
