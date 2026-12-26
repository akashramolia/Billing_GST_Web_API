# 06 — Client Master & Supplier Master

## Purpose
Friendly screens for customers and suppliers. Under the hood each is a **ledger** (module 05) with `party_type`.

## Scope
- **v1:** add/edit/delete/search clients & suppliers; GSTIN validation (format + checksum + state match); auto ledger under Sundry Debtors / Sundry Creditors; customer-wise sales history; supplier-wise purchase history; outstanding balance per party.
- **Fetch details (T-222):** a button in the GSTIN field fills firm name (if empty), address, city, PIN code, state and PAN through `GstinLookup`; also on company and ledger forms.
- **WhatsApp consent (T-282):** "Agreed to WhatsApp messages" on clients (`whatsapp_opt_in`, time kept in `whatsapp_opt_in_at`); reminders go only to clients who agreed (module 33).
- **Later:** multiple shipping addresses, contact persons.

## Fields (both)
Firm Name*, Address, City, State* (needed for place of supply), State code (auto), GSTIN, PAN, Mobile, Email, Pincode, Opening Balance + Dr/Cr (client default Dr, supplier default Cr), Credit Limit, Credit Days (both shown in an "Advanced" section).

## Behaviour & rules
1. Create client → creates `ledgers` row: group = Sundry Debtors, party_type = `customer`. Supplier → Sundry Creditors, `supplier`. A user may move a party ledger to a sub-group of Sundry Debtors/Creditors.
2. GSTIN optional (unregistered/B2C party). If given: 15 chars, regex `^[0-9]{2}[A-Z]{5}[0-9]{4}[A-Z][1-9A-Z]Z[0-9A-Z]$`, checksum valid, first 2 digits = selected state code. PAN auto-filled from GSTIN.
3. Duplicate GSTIN within the same company → warning (allowed, e.g. same firm as both client and supplier should instead be one ledger — show a hint).
4. Delete blocked if the ledger has transactions (same as module 05).
5. Search by name, mobile, GSTIN, city.

## Screens
Clients list (name, mobile, GSTIN, city, outstanding), client detail with tabs: Details · Sales history (invoices, CN) · Receipts · Ledger · Outstanding bills. Same for suppliers with purchases/payments. Web: History and Outstanding bills tabs on the client/supplier page, plus a New sales invoice / New purchase button that opens the voucher with the party filled in.

## API
`GET/POST /companies/{c}/clients`, `GET/PUT/DELETE /clients/{id}`, `GET /clients/{id}/history`, `GET /clients/{id}/outstanding`; same for `/suppliers`. `id` is the ledger id.

## Acceptance criteria
- Creating a client shows it in Ledger Master under Sundry Debtors.
- GSTIN `24...` with state Maharashtra (27) is rejected.
- Client outstanding = Σ unpaid bill references, equals ledger closing balance when bill-wise is complete.
