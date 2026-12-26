# Security — Aristo: Billing & GST (Web + API)

Financial and GST data of many businesses lives in one database. A single tenant leak is the worst possible bug. Treat this document as a checklist for every PR.

## 1. Tenant isolation (highest priority)

- [ ] Every tenant model uses the `BelongsToCompany` trait (global scope + `creating` hook that sets `company_id` from the current company, never from input).
- [ ] `EnsureCompanyAccess` middleware on every company route (web + API): the `{company}` must belong to `auth()->user()->account_id`, else **404**.
- [ ] Route-model binding for nested resources is scoped (`->scopeBindings()`), so `/companies/1/ledgers/99` fails if ledger 99 is in company 2.
- [ ] Validation `exists:` rules are company-scoped (`Rule::exists('ledgers','id')->where('company_id', $company->id)`).
- [ ] Reports, exports, PDFs, share links go through the same scoping.
- [ ] Admin panel queries are the only place with `withoutGlobalScopes()`, and only behind `is_platform_admin`.
- [ ] Automated test: for every API resource, user A cannot read/update/cancel user B's record (see `TESTING.md` §4).

## 2. Authentication

- Email + password only (v1). Passwords hashed with bcrypt/argon2 (Laravel default), min 8 chars, checked against `Password::defaults()->uncompromised()` where network allows.
- Email verification required before creating a company.
- Password reset via signed, expiring token (60 min).
- Login throttling: 5 attempts/minute per email+IP (web and API), lockout message is generic ("These credentials do not match").
- API: Sanctum personal access tokens, one per device (`device_name`), revocable from the web panel ("Logged-in devices"). Token expiry: 90 days of inactivity (configurable).
- Logout revokes the current token. Password change revokes all other tokens and sessions.
- Session cookies: `Secure`, `HttpOnly`, `SameSite=Lax`, path `/billing`, cookie name unique (`aristo_billing_session`) so it doesn't collide with the main aristo.org.in site.
- Tally connector (module 24): an 8-letter code from the company's Tally sync page (hashed, 15 min, once) is traded for a random 64-character token; only its hash is stored. The token reaches that company's sync endpoints and nothing else, and dies on Disconnect, on pairing another PC, and when the admin turns the sync off.
- Platform admin accounts: separate panel, strong password, (post-launch) 2FA.

## 3. Authorization

- Users and roles (module 30): the owner may do everything inside their own account, other users only what their role allows. Deny by default: a company API route missing from `ApiPermissions`, or a panel page without `LimitedPage`/`LimitedResource`, is owner only.
- Hiding a button is not enough: the API middleware and the page or action itself must refuse.
- Suspended accounts (`accounts.status = suspended`) cannot log in; existing tokens rejected.

## 4. Input & output

- All input through `FormRequest` validation; never `$request->all()` into `create()`. Models use `$fillable`, never `$guarded = []`.
- Eloquent / query builder bindings only; no string-concatenated SQL. Raw expressions only with bindings.
- Blade `{{ }}` escaping; `{!! !!}` forbidden except for vetted, server-generated HTML (e.g. PDF templates with escaped data).
- CSRF on all web forms (Laravel default; Livewire handles it).
- File uploads: logos (png/jpg/webp ≤ 1 MB, re-encoded via GD to strip payloads), imports (xlsx/xml ≤ 10 MB). Validate MIME by content, store under `storage/app/private`, random filenames, never execute.
- Excel export: prefix cells starting with `= + - @` with `'` to prevent CSV/formula injection.
- Tally XML import: disable external entities (XXE) — use `LIBXML_NONET`, no `LIBXML_NOENT`.

## 5. Transport & headers

- HTTPS only (Hostinger SSL); `.htaccess` redirects HTTP → HTTPS for `/billing`.
- Headers: `Strict-Transport-Security`, `X-Content-Type-Options: nosniff`, `X-Frame-Options: SAMEORIGIN`, `Referrer-Policy: strict-origin-when-cross-origin`, basic CSP compatible with Livewire/Alpine.
- CORS: API is used by the mobile app (no browser origin needed) → CORS closed except the app's own web origin.

## 6. Secrets & configuration

- `.env` lives only on the server, outside `public_html`. `APP_DEBUG=false`, `APP_ENV=production` in production.
- Laravel project root sits **outside** `public_html`; only `public/` contents are exposed under `/billing`. Deny web access to dotfiles, `composer.*`, `storage`, `vendor` via `.htaccess`.
- DB user has privileges only on the billing database. DB host `localhost`/`127.0.0.1` (never the remote host).
- The GitHub repositories are private. The server reads this one with a read-only deploy key (`~/.ssh/billing_deploy`), never with a personal token.
- Rotate `APP_KEY` never (it encrypts data); store a copy safely offline.
- Bank statements (module 25): password patterns and saved passwords never appear on a screen, in an API answer, an audit row or a log. Saved passwords are encrypted with `APP_KEY`. The uploaded PDF is deleted once read. Import is for platform admins only.

## 7. Public share links (WhatsApp)

- `shared_links.token` = 40+ random chars; link expires (default 7 days); only shows that single voucher PDF; no listing. Subscriber can revoke.
- Rate-limited and `noindex`.
- The WhatsApp pay page `/pay/{token}` (module 33) uses the same tokens and rules; WhatsApp links last 30 days.
- WhatsApp webhook (module 33): no login, so every POST must carry Meta's `X-Hub-Signature-256` (HMAC-SHA256 of the raw body with the app secret) or gets 403; GET verify needs the verify token. WhatsApp access tokens and app secrets live in the server `.env` or encrypted in `whatsapp_settings`, never in Git, a screen after saving, the API or a log. Chat replies only go to the mobile number saved on the client; while testing, `WHATSAPP_ALLOWED_NUMBERS` limits who gets anything.

## 8. Data protection, audit & backup

- Audit log on every voucher/master create/update/cancel/delete with user, IP, user agent, old/new values. Audit rows are append-only (no UI to edit/delete).
- Daily backup (`spatie/laravel-backup`): DB dump + `storage/app/private`, compressed and encrypted (zip password from `.env`), keep 7 daily + 4 weekly; plus Hostinger's own daily backups. Monthly restore drill (post-launch).
- Personal data (party mobile/email/GSTIN) stays in the subscriber's company; no sharing with third parties. Privacy policy page required for Play Store / App Store.
- Account deletion request flow (store requirement) — post-launch task, but must exist before app store submission if the store demands it.

## 9. Dependencies

- `composer audit` in CI; fail on high/critical.
- Lock file committed; update monthly.
- `openspout/openspout` is not installed (`replace` in `composer.json`, T-235). Filament asks for it only for its own `ExportAction`, which we don't use; its 4.x line has an open advisory (GHSA-84qc-g7hh-cwgg). Excel in and out goes through `maatwebsite/excel`. Don't use Filament's `ExportAction`/`ExportBulkAction`; `NoFilamentExcelExportTest` checks this. Never silence an advisory with `audit.ignore`; update or remove the package.

## 10. Abuse & rate limits

- API: 60 requests/min per token (general), 10/min for auth endpoints, 10/min for PDF/export generation.
- Signup: rate-limited per IP + email verification; honeypot / simple captcha if spam appears.

## 11. Security review gates

- Before launch: run the checklist in §1–§7, manual cross-tenant test with two accounts, `composer audit`, confirm `APP_DEBUG=false`, confirm `/billing/.env` and `/billing/../` are not reachable.
