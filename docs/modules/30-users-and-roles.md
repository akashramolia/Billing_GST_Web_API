# 30 — Users and roles

T-201, asked by Akash on 25 Dec 2026. A business owner adds people to their own account. Each logs in with their own email and has a role, which decides what they see and do on the web, in the app and over the API. Replaces the 15 Dec decision "no per-user permissions".

T-279, same day: "I want user can have multiple companies from different subscriber". One login can work for several subscribers, with a role and companies in each, and can own an account too.

Not to be confused with super admins and group admins (`users.admin_role`), who run the SaaS admin panel.

## Rules

- **Owner** (`users.is_owner`): the login that signed up. May do everything and has no role. Can't be edited, turned off or removed.
- **Only the owner** may manage users and roles, create or delete a company, restore a backup, unlock a month or a year, change the business name and delete the account.
- **Everyone else** is a row in `account_members`: subscriber, login, role, name, mobile, on or off. Without a role they can do nothing. `users.account_id` is only the account a person owns; it is empty for people who just work for others.
- **Companies (T-276, T-279):** a member opens only the companies the owner ticks for them (`account_member_company`), one or more. The owner opens all. A new or restored company is assigned to nobody until the owner ticks it.
- `User::accessibleCompanies()` is the only place that answers "which companies may this user open?". Never query companies by `account_id` for a signed-in user.
- **Role, ownership and plan follow the open company.** `isOwner()`, `allows()`, `Access::has()` and `contextAccount()` look at the subscriber of the current company; without one, at the person's own account. For "do they own an account at all?" use `hasOwnAccount()`.
- **Adding (T-279):** name, email, mobile number (required), role, companies. No password field.
  - New email: a login is made with a generated password, and `LoginDetailsNotification` emails the login ID and password (Akash's choice; the queued mail is encrypted). The mobile number must be unused.
  - Known email: nothing about their login changes, and `AddedToBusinessNotification` tells them the business, companies and role. The same mail goes out when a member gets more companies.
  - Name and mobile that the owner types stay in the owner's list. They never change the person's own profile, and the owner does not see what the person has elsewhere.
  - Admins of the platform can't be added.
- **An admin logged in as a subscriber** sees only that subscriber's companies, never the others where its owner works.
- Starter roles, made for every account and free to change or delete: **Manager** (everything a role can have), **Accountant** (everything except company settings and Tally sync), **Billing operator** (sales bills, e-way bills, receipts, clients; sees products), **View only**.
- A permission is `area.action`. Areas and their actions are in `App\Domain\Access\Permissions::AREAS`. Any other action of an area brings View with it.
- "Cancel & delete" covers cancelling and deleting vouchers, and deleting masters.
- Names needed to fill a voucher (clients, ledgers, products, units) can be read by everyone who may use some voucher. Balances need View of that area.
- Lists that mix voucher types (`/vouchers`, bill payments) show only the types the user may view.
- A user turned off or removed can't open the companies any more; their login stays, as others may use it. A removed user keeps their name in History.
- A suspended subscriber, or one waiting for deletion, is closed to its members too. When it is deleted, people who worked only there are deleted with it.
- A role that is in use can't be deleted. A change of a role works on the next click of its users.
- Changes to users and roles are in the audit log and in the History item of the ⋮ menu.
- Importing bank statements stays with super and group admins.

## Where it is enforced

| Place | How |
|---|---|
| API | middleware `role` (`EnsureRole`) on every `/companies/{company}` route; the map is `App\Domain\Access\ApiPermissions` |
| Companies | `EnsureCompanyAccess` (API), `User::getTenants()` and `canAccessTenant()` (web, checked on every request) |
| Web pages | trait `LimitedPage` or `LimitedResource` on each page and resource; `ReadOnlyWithoutEdit` shows edit pages read only |
| Web buttons | `->visible(fn () => static::may('delete'))`; Filament refuses hidden actions also when called directly |
| Downloads | `PanelReportExportController`, `PanelVoucherPdfController` |

**A new route or page is owner only until it is given a permission**, and `UsersAndRolesTest` fails to remind you. Add the route to `ApiPermissions`, the trait to the page, and a new report key to `Permissions::report()`.

## Web

Tools & utilities → **Users** and **Roles**, for the owner only. 

After login (`/app`, `OpenCompanyController`) a person with several companies gets a list to choose from, grouped by business; with one company it opens directly. The company menu at the top left switches at any time and has List of companies.

## API

See 22-rest-api.md § Users and roles.

## Acceptance

- [x] The owner adds, edits, turns off and removes users, and edits roles, on web and API.
- [x] Every company API route, report and panel page has a permission.
- [x] A role without a right gets 403 on the API, no menu item, no button and no page on the web.
- [x] Users and roles of another account are 404.
- [x] A company that is not assigned is not listed and can't be opened on web or API.
- [x] One person works for several subscribers, with a different role in each, and switches between them.

## Possible later

- Someone who only works for others can't start a business of their own with the same email yet.
