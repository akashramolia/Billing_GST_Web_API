# 07 — Product Master (Categories, Units, HSN/SAC)

## Purpose
Items (goods and services) sold and purchased, with GST rate and HSN, and stock.

## Scope
- **v1:** products CRUD + search; categories (one level + optional parent); units list (global defaults + company custom); GST rate from allowed list; HSN/SAC; opening stock (qty + rate → value); minimum stock alert; category filter; goods vs service (services have no stock).
- **Later:** barcode field + scanning, multiple price lists, batch/expiry, variants, MRP, images, alternate units/conversion.

## Fields
Product Name*, Code/SKU, Category, Type (Goods/Service), Unit* (PCS, NOS, KG, GM, LTR, ML, MTR, BOX, SET, PKT, DOZ, BAG, … with GST UQC mapping), HSN/SAC, GST Rate* (0/5/12/18/28), Purchase Rate, Sales Rate, Rates include tax? (Yes/No, default No), Opening Stock qty, Opening rate (value = qty × rate), Minimum Stock Alert, Active.

## Behaviour & rules
1. GST rate list comes from `config('billing.gst_rates')`.
2. HSN: 4/6/8 digits for goods; SAC: 6 digits starting `99` for services. Warn (not block) if missing for registered companies.
3. Opening stock creates an `opening` FIFO layer (module 08) dated books-beginning date; changing it rebuilds that product's layers.
4. Product used in any voucher cannot be deleted; can be deactivated (hidden from entry pickers).
5. Low stock = current qty ≤ min alert → listed on dashboard.
6. Automatic GST calculation: when the product is picked on a voucher line, rate and GST % are filled; tax computed by GST engine (module 09). If "rates include tax", the taxable rate = rate × 100 / (100 + gst).

## Screens
Products list (name, category, unit, GST, sales rate, stock qty, low-stock badge), filters (category, GST rate, low stock; web: "Low stock only" filter and a Low stock dashboard widget), form, product detail with stock ledger. Categories and Units as small CRUD pages.

## API
`GET/POST /companies/{c}/products`, `GET/PUT/DELETE /products/{id}`, `GET /products/{id}/stock-ledger?from&to`, `GET/POST /companies/{c}/categories`, `GET /units` (global) + `GET/POST /companies/{c}/units`.

## Acceptance criteria
- Product with opening 10 @ ₹50 shows stock 10, value 500.
- Category filter works; deactivated products are not offered on invoice entry.
