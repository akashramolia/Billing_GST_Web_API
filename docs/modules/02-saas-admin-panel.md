# 02 — SaaS Admin Panel

## Purpose
Owner's control room for the SaaS: see who subscribed, manage plans (future), suspend abusive accounts, view usage.

## Scope
- **v1:** Filament panel at `/billing/admin`, only `is_platform_admin` users. Pages: Dashboard (total accounts, new this week, companies, vouchers this month), Subscribers list (account, owner email, mobile, plan, companies count, last login, status), Subscriber detail (companies, usage counts — **no editing of their accounting data**), suspend/reactivate account, resend verification, trigger password reset email. Plans CRUD (only `free` active). Audit/security log viewer. System health (last backup time, failed jobs count, queue backlog).
- **Later:** paid plans + payment gateway (Razorpay), trials, coupons, invoices to subscribers, announcements/broadcast email, impersonate (read-only) for support, feature flags per plan, usage limits enforcement UI.

## Data
`accounts`, `users`, `plans`, `subscriptions`, `audits`, `failed_jobs`, backup status (from spatie/laravel-backup).

## Behaviour & rules
1. Admins see subscriber metadata and counts. Opening a subscriber's actual vouchers is **not** in v1 (privacy); if support access is needed later it must be explicit, logged impersonation.
2. Suspending an account revokes all tokens and blocks login; data is kept.
3. Plans have `limits` JSON; `PlanGate` reads it. v1 Free plan: no limits (or generous limits set by Akash).
4. Admin actions are audited.

## Screens
Filament resources: `AccountResource`, `PlanResource`, `AuditResource`; widgets: stats overview, sign-ups chart.

## API
None (admin is web only).

## Acceptance criteria
- Non-admin hitting `/billing/admin` → redirected to login / 403.
- Suspend → that user's app gets 401 on next call and web shows suspended message.
- Plan limits stored and readable via `PlanGate` even though not enforced in v1.
