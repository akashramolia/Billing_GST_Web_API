# 24 — Tally sync (both ways, T-230)

## Purpose
Akash 24 Dec 2026: "Sync data with tally like livekeeping does", and on the question how: **both ways**. Entries made in Tally appear in Aristo; bills made in Aristo go to Tally.

**Status: built and tested against a simulated Tally only. Not yet tried on a real TallyPrime.** It is off for every subscriber until the super admin turns it on (admin → subscriber → **Turn on Tally sync**; `accounts.tally_sync`, `PlanGate::allows($account, 'tally_sync')`).

## How it works
Tally listens on port 9000 of the customer's PC, which our server cannot reach. A small Windows program, the **connector** (`connector/`, Go), runs next to Tally, asks Aristo every 45 seconds what to do, reads from or saves in Tally, and hands back the answer. The PC must be on, online, and Tally open with the company loaded. All rules live on the server; the connector only carries out reads of known objects and saves of masters and vouchers (it refuses anything else, and never deletes).

1. **Connect** (Tools → Tally sync): download, set Tally to answer (F1 → Settings → Connectivity → Both, port 9000), type the 8-letter code (15 minutes, works once).
2. **Choose** the open Tally company and the first date (default: start of the financial year; not before books begin).
3. **Read**: all masters, then vouchers month by month. Nothing is written on either side.
4. **Check** what was found, choose the ledgers and voucher types, press **Start sync**.
5. **On**: changes in Tally are read every 10 minutes (records with a higher AlterID); the full list is compared once a day and on **Sync now**, which is how deletions and missed changes are found. Bills made here are sent at the next poll and then read back.

Connection status: `off → choose → reading → review → active ⇄ paused`.

## Rules
1. **Each entry is changed where it was made.** A voucher made in Tally is read-only here while the sync is on or paused (`MANAGED_IN_TALLY`; web, app and API). A voucher made here is sent again every time it is saved.
2. **Nothing is deleted by itself.** Deleted on one side = listed under Needs attention with the choice to delete / cancel on the other side or leave it. An entry deleted here that is read from Tally again goes back to that list.
3. Our bill changed in Tally = Needs attention: use Tally's version (it then belongs to Tally) or send ours again.
4. **Tally's figures are kept to the paisa** (`MirrorFigures`): ledger amounts, tax and round-off are posted as Tally has them, not recalculated. Double entry is still checked by `PostingEngine`.
5. Same bill on both sides (type, year, number, party, date and amount) = joined. Same number but another bill = the user decides.
6. Masters: same name (ignoring case and spaces) = joined, only empty fields are filled; then same GSTIN; else a new record. Aristo's built-in ledgers (Sales, Output CGST, Cash …) keep their name. Masters Tally does not have are created there with the first bill that needs them; **a master in Tally is never changed**.
7. Opening balances and stock come from Tally only when no voucher here is dated before the first day of the sync, and never replace one entered here.
8. Voucher types: sales, purchase, receipt, payment, journal, credit note, debit note, and types made under them. Contra and shapes ours cannot hold (a receipt with bank charges) come in as a journal named `{Tally type}/{number}`. Stock journals, orders, delivery notes, payroll, memo and optional vouchers are left out and listed so.
9. Freight, TDS or other ledgers after tax become product-less lines ("other charges"), printed under the tax on every invoice design. Bills without stock items use a service product that stands for the ledger: every income, expense and fixed asset ledger on the bill is an item line, a machine bought with insurance included. The GST rate goes on the ledgers whose amounts explain the tax (income and expense, those with the fixed assets, or the fixed assets alone); the others get 0%. On a bill with stock items such a ledger is an item line only when it explains the rest of the tax.
    After saving, `BillCheck` compares the bill's items × GST rates with Tally's GST (₹1 slack plus a paisa per line), and its charges with its items. A bill that does not add up is saved with Tally's total and ledgers and listed under Needs attention (reason `check`) until the user presses "I checked it, it is right". The XML import shows the same text in its Notes column.
10. Our bills go in as voucher types "Aristo Sales", "Aristo Receipt" … with manual numbering, because Tally renumbers imported bills of a type with automatic numbering. The user can choose the usual types instead: then a sale, credit note or debit note that got another number needs attention, while a receipt, payment, purchase or journal is accepted and its number in Tally is shown.
11. Month lock and closed years hold for the sync too: the entry waits under Needs attention.
    Every entry read from Tally must end as synced, skipped or Needs attention. One that stays `incoming` would be tried forever and hold up what goes to Tally, so `SyncRunner` turns it into Needs attention.
12. More than 20 entries and over a fifth gone at once = the sync pauses (an old Tally backup was restored).
13. Negative stock is allowed for entries from Tally, whatever the company setting.

## Data
`tally_connections` (one per company: status, hashed code and token, Tally company and GUID, sync_from, settings, cursors), `tally_links` (one per Tally record or synced voucher: kind, record_id, origin `tally|aristo`, state `incoming|outgoing|sent|synced|attention|skipped`, reason, message, hash), `tally_tasks` (work for the connector; pruned after a week). What was read is stored under `companies/{id}/tally/` only while it is being processed.

## Code
`app/Domain/TallySync/`: `Connections` (what the user does), `Connector` (pair, poll, results), `Planner` (what to ask or send), `Ingest` (answers → links), `SyncRunner` (links → books; cron `tally-sync` every minute and each poll), `MasterApplier`, `VoucherMapper`, `VoucherApplier`, `VoucherXml` (our voucher → Tally), `TallyOutbox` (hooks in `VoucherService`), `VoucherReader`, `MasterReader`, `TallyXml`. Page `App\Filament\App\Pages\TallySync`.

## Connector API (not for the Flutter app)
`/api/v1/tally-connector/…`, bearer token of one connection (not a user token).
- `POST pair` `{code, device, version}` → `{token, company}`; `422 PAIR_CODE_INVALID`. Auth rate limit.
- `POST poll` `{version, tally: bool, companies: [{name, guid}]}` → `{status, wait, company, problem, tasks[]}`; task `op=export` (`kind, object, fields[], from, to, after_alter_id, ids`) or `op=import` (`parts: [{kind: masters|voucher, xml}]`).
- `POST tasks/{id}/result`: gzip XML (`Content-Type: application/gzip`), or JSON `{parts: [{created, altered, cancelled, combined, ignored, errors, exceptions, last_voucher_id, line_errors[]}]}`, or `{error}`.
- `401` = disconnected, `403` = sync off or account suspended.

## Connector program
Settings in `%LOCALAPPDATA%\Aristo\TallyConnector` (token encrypted with DPAPI for the Windows user; the log holds only errors). Its page is `http://127.0.0.1:47650` (Host check + key per start). Starts with Windows for that user. A new number in `connector/VERSION` on `main` publishes a GitHub release and puts the program on the `connector-download` branch. The repository is private, so users can't download from GitHub: the deploy script copies it to `public/downloads` on the server, which the download button serves (`billing.tally_connector_file`). The program is **not code-signed**: Windows SmartScreen warns on first start ("More info" → "Run anyway").

## Trying it without Tally
```
FAKE_TALLY_STATE=/tmp/tally.bin php -S 127.0.0.1:9000 tests/Support/fake-tally-server.php
cd connector && go run . -server http://127.0.0.1:8000/api/v1 -data /tmp/connector
```

## To check on a real TallyPrime (use a copy of a company first)
- The list of open companies and their GUID; opening balances as on the first day of the sync.
- `AlterID` / `MasterID` filters, and how long a month of vouchers takes.
- Our vouchers: numbers kept in "Aristo …" types, a second send changes the same voucher (REMOTEID) and does not add one, cancel by Master ID.
- GST shown correctly in Tally's GSTR-1 for our bills; bill-wise references; rupee sign and Gujarati/Hindi names.
- Tally releases other than TallyPrime (Tally.ERP 9) and companies with TallyVault or user security.

## Later
Stock journals, godowns and batches, cost centres, foreign currency, e-invoice/e-way fields, code signing, a tray icon.

## Acceptance criteria
- Every ledger balance is the same on both sides after a sync (known-answer test, `tests/Feature/Api/TallySyncTest.php`).
- Nothing is written before Start; nothing is deleted without a click.
- A connector token reaches one company's sync and nothing else.
