# 04 — Accounting Group Master

## Purpose
Chart of accounts hierarchy (Tally-style) that drives Trial Balance, P&L and Balance Sheet.

## Scope
- **v1:** default groups seeded per company; create/edit/delete custom groups and sub-groups (unlimited depth); group-wise ledger report.
- **Later:** group-level settings like "behave as sub-ledger", "net debit/credit balances for reporting".

## Fields
Group Name*, Under Group (parent; empty = primary), Group Nature* (Assets / Liabilities / Income / Expenses — inherited from parent, read-only for sub-groups), Primary Group (Yes/No — derived: yes if no parent), Affects Gross Profit (for income/expense primaries; inherited), Notes.

## Default groups (seeded, `is_system = true`)

| # | Group | Parent | Nature | Affects GP | Report side |
|---|---|---|---|---|---|
| 1 | Capital Account | — | Liabilities | — | BS |
| 2 | Loans (Liability) | — | Liabilities | — | BS |
| 3 | Current Liabilities | — | Liabilities | — | BS |
| 4 | Fixed Assets | — | Assets | — | BS |
| 5 | Current Assets | — | Assets | — | BS |
| 6 | Investments | — | Assets | — | BS |
| 7 | Sales Accounts | — | Income | Yes | P&L (trading) |
| 8 | Purchase Accounts | — | Expenses | Yes | P&L (trading) |
| 9 | Direct Income | — | Income | Yes | P&L (trading) |
| 10 | Indirect Income | — | Income | No | P&L |
| 11 | Direct Expenses | — | Expenses | Yes | P&L (trading) |
| 12 | Indirect Expenses | — | Expenses | No | P&L |
| 13 | Duties & Taxes | Current Liabilities | Liabilities | — | BS |
| 14 | Sundry Debtors | Current Assets | Assets | — | BS |
| 15 | Sundry Creditors | Current Liabilities | Liabilities | — | BS |
| 16 | Bank Accounts | Current Assets | Assets | — | BS |
| 17 | Cash-in-Hand | Current Assets | Assets | — | BS |
| 18 | Stock-in-Hand | Current Assets | Assets | — | BS |
| 19 | Branch / Divisions | — | Liabilities | — | BS |

(Tally places 13–18 as sub-groups of Current Assets/Liabilities; we do the same so the Balance Sheet nests correctly. Also seed "Suspense A/c" (Liabilities) and "Reserves & Surplus" under Capital Account.)

## Behaviour & rules
1. System groups cannot be deleted; their name can be changed but `system_key` stays.
2. A group with sub-groups or ledgers cannot be deleted.
3. A group cannot be moved under its own descendant (cycle check).
4. Nature of a sub-group is always its primary ancestor's nature.
5. Group summary balance = Σ of its ledgers and sub-groups (recursive), computed.

## Screens
Tree view list with expand/collapse; form modal; "Group Summary" report link per group. Web: each group row also has "Ledgers in this group" (Ledgers list filtered by group) and "Add sub-group".

## API
`GET /companies/{c}/groups` (flat with parent_id, or `?tree=1`), `POST`, `PUT /groups/{id}`, `DELETE /groups/{id}`, `GET /groups/{id}/summary?from&to`.

## Acceptance criteria
- New company shows the 19 groups (+ suspense, reserves) nested as above.
- Deleting a used group shows "Group has ledgers or sub-groups".
