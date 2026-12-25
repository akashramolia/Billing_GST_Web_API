# 02 — SaaS Admin Panel

## Purpose
Owner's control room for the SaaS: see who subscribed, manage plans (future), suspend abusive accounts, view usage.

## Scope
- **v1:** Filament panel at `/billing/admin`, only `is_platform_admin` users. Pages: Dashboard (total accounts, new this week, companies, vouchers this month), Subscribers list (account, owner email, mobile, plan, companies count, last login, status), Subscriber detail (companies, usage counts — **no editing of their accounting data**), suspend/reactivate account, resend verification, trigger password reset email. Plans CRUD (only `free` active). Audit/security log viewer. System health (last backup time, failed jobs count, queue backlog).
- **Later:** paid plans + payment gateway (Razorpay), trials, coupons, invoices to subscribers, announcements/broadcast email, impersonate (read-only) for support, feature flags per plan, usage limits enforcement UI.

## Data
`accounts`, `users`, `plans`, `subscriptions`, `audits`, `failed_jobs`, backup status (from spatie/laravel-backup).

## Behaviour & rules
1. Admins see subscriber metadata and counts. To see a subscriber's data the admin uses **impersonation** (T-047, Akash 16 Dec): it logs in as the subscriber's owner (first user), is audit-logged (`activity` log `admin`: "impersonation started/ended", channel web/api) and is refused for suspended or deletion-requested subscribers.
5. **Add subscriber** (T-046): business name, owner name, owner email, mobile, plan, optional password. Creates account + subscription + owner user (email marked verified). Without a password the owner gets the set-password (reset) email. Audited as "created".
6. **Web impersonation** (T-047/T-048): "Impersonate" on the subscriber list/view → the session logs in as the owner and keeps `impersonator_id`; an orange bar at the top of every subscriber-panel page shows "Viewing as …", a subscriber switcher (active subscribers, type to search) and "Stop impersonating" (POST `/impersonation/stop`, `/impersonation/switch`). Stop logs the admin back in and returns to Subscribers.
7. **App impersonation** (T-049): `POST /admin/accounts/{id}/impersonate` issues a 2-hour Sanctum token for the owner, named `impersonation:{adminId}`. Such tokens show `impersonator` in the user object, can't call `/admin/*`, and are revoked by `POST /auth/impersonation/end`. The app keeps the admin token and switches back.
2. Suspending an account revokes all tokens and blocks login; data is kept.
3. Plans have `limits` JSON; `PlanGate` reads it. v1 Free plan: no limits (or generous limits set by Akash).
4. Admin actions are audited.

8. **App versions / force update** (T-123): admin page *App versions* lists Android/iOS versions with an "Update required" toggle (plus bulk mark/allow), optional store link and message. A marked version gets 426 UPDATE_REQUIRED on every API call and the app shows only its Update page. Unlisted versions are never blocked; `/admin/*` is never blocked so an admin can unmark.

9. **Group admins** (T-04A, Akash 17 Dec): `users.admin_role` = super | group, `accounts.admin_id` = owning group admin. Only the platform (super) admin creates group admins (*Group admins* page) and can assign a subscriber to one. A group admin logs in to the admin panel and the app's admin area, adds subscribers (always theirs, default plan), and views, suspends, reactivates and impersonates only those; anything else is 404. Dashboard numbers are scoped the same way. Plans, App versions and Group admins pages are super only. Inactive group admins can't log in.

10. **Sign-up email** (T-144, Akash 18 Dec): every self sign-up, on the web or in the app, emails all active super admins "New sign-up: {business}" with name, business name, email, mobile, source (Web / Mobile app with platform and version), plan, time (IST), subscriber ID, total subscribers and an "Open in admin panel" link. Queued (database queue, drained by the scheduler every minute). Subscribers an admin adds don't send it.

## Screens
Filament resources: `AccountResource`, `PlanResource`, `AuditResource`; widgets: stats overview, sign-ups chart.

## API
Admin API for the app (T-049): see `22-rest-api.md` § Admin. Platform admins (no subscriber account) can log in with `/auth/login`.

**Unlock month** (T-227): the subscriber page lists the locked months of its companies and unlocks the chosen ones.

## Acceptance criteria
- Non-admin hitting `/billing/admin` → redirected to login / 403.
- Suspend → that user's app gets 401 on next call and web shows suspended message.
- Plan limits stored and readable via `PlanGate` even though not enforced in v1.
- Add subscriber creates a working login; impersonate shows the subscriber panel with the orange bar; switch and stop work; every start/end is in the admin activity log.
- `/api/v1/admin/*` returns 403 FORBIDDEN for subscribers and for impersonation tokens.

**Turn on / off Tally sync** (T-230, super admin only): per subscriber, off by default. Off disconnects the connector; entries stay.

## GST lookup (T-222, super admin only)
Choose the lookup service and paste its API key; test it with a GSTIN; remove the key to hide the Fetch details button everywhere. The key is encrypted in `platform_settings`, shown only as its last 4 characters, and saving or removing it is logged (without the key).

**Turn off / Turn on** on the same page switches the lookup for every subscriber and keeps the key; the admin can still test a GSTIN while it is off. **Turn off GST lookup** on a subscriber does the same for that subscriber only (`accounts.gst_lookup`, on by default). Both are logged.
