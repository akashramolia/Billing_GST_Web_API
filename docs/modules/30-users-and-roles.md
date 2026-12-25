# 30 — Users and roles

T-201, asked by Akash on 25 Dec 2026. A business owner adds people to their own account. Each has their own email login and one role, which decides what they see and do on the web, in the app and over the API. Replaces the 15 Dec decision "no per-user permissions".

Not to be confused with super admins and group admins (`users.admin_role`), who run the SaaS admin panel.

## Rules

- **Owner** (`users.is_owner`): the login that signed up. May do everything and has no role. Can't be edited, turned off or removed.
- **Only the owner** may manage users and roles, create or delete a company, restore a backup, unlock a month or a year, change the business name and delete the account.
- Every other user has one role (`users.account_role_id`), for all companies of the account. A user without a role can do nothing.
- Starter roles, made for every account and free to change or delete: **Manager** (everything a role can have), **Accountant** (everything except company settings and Tally sync), **Billing operator** (sales bills, e-way bills, receipts, clients; sees products), **View only**.
- A permission is `area.action`. Areas and their actions are in `App\Domain\Access\Permissions::AREAS`. Any other action of an area brings View with it.
- "Cancel & delete" covers cancelling and deleting vouchers, and deleting masters.
- Names needed to fill a voucher (clients, ledgers, products, units) can be read by everyone who may use some voucher. Balances need View of that area.
- Lists that mix voucher types (`/vouchers`, bill payments) show only the types the user may view.
- A user turned off or removed is logged out everywhere. A removed user keeps their name in History, and their email is free again.
- A role that is in use can't be deleted. A change of a role works on the next click of its users.
- Changes to users and roles are in the audit log and in the History item of the ⋮ menu.
- Importing bank statements stays with super and group admins.

## Where it is enforced

| Place | How |
|---|---|
| API | middleware `role` (`EnsureRole`) on every `/companies/{company}` route; the map is `App\Domain\Access\ApiPermissions` |
| Web pages | trait `LimitedPage` or `LimitedResource` on each page and resource; `ReadOnlyWithoutEdit` shows edit pages read only |
| Web buttons | `->visible(fn () => static::may('delete'))`; Filament refuses hidden actions also when called directly |
| Downloads | `PanelReportExportController`, `PanelVoucherPdfController` |

**A new route or page is owner only until it is given a permission**, and `UsersAndRolesTest` fails to remind you. Add the route to `ApiPermissions`, the trait to the page, and a new report key to `Permissions::report()`.

## Web

Tools & utilities → **Users** and **Roles**, for the owner only. Without a password, a new user gets the usual "set your password" email.

## API

See 22-rest-api.md § Users and roles.

## Acceptance

- [x] The owner adds, edits, turns off and removes users, and edits roles, on web and API.
- [x] Every company API route, report and panel page has a permission.
- [x] A role without a right gets 403 on the API, no menu item, no button and no page on the web.
- [x] Users and roles of another account are 404.

## Possible later

- Limit a user to some companies of the account.
