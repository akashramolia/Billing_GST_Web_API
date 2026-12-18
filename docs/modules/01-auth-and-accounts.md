# 01 — Auth, Sign-up & Accounts

## Purpose
Let a business sign up for "Aristo: Billing & GST", log in on web and app, and manage its own login.

## Scope
- **v1:** self sign-up (name, business name, email, mobile, password), email verification, login, logout, forgot/reset password, change password, profile, logged-in devices (API tokens) list + revoke, **account deletion request** (Google Play and Apple require apps with sign-up to offer account deletion in-app and via a web link). One user per account. Free plan auto-assigned.
- **Later:** multiple users per account with roles (admin, accountant, billing operator), 2FA, Google sign-in, OTP login.

## Email sending
Sender: `info.aristo.org@gmail.com` (D9). Sent via Gmail SMTP (`smtp.gmail.com:587`, TLS) with a Google **app password** stored only in the server `.env`. Gmail limits sending (~500/day) — move to a domain mailbox or transactional email service when volume grows.

## Data
`accounts`, `users`, `subscriptions`, `plans`, `personal_access_tokens`, `password_reset_tokens`. See ARCHITECTURE §8.1.

## Behaviour & rules
1. Sign-up creates in one transaction: `account` → `user` (owner) → `subscription` (plan `free`, no end date). No company yet.
2. After email verification the user is sent to "Create your first company" (module 03).
3. Login with email + password; throttled 5/min. Suspended account → generic "Account suspended, contact support".
4. After login: if the account has 1 company → open it; if many → company picker; if none → create company.
5. Password reset link valid 60 min. Changing password revokes other sessions/tokens. Every change or reset (API, web, emailed link) is audit-logged and emails the owner "Your Aristo password was changed" (`PasswordActions`, T-143).
6. Email uniqueness is global (one email = one user). Mobile is required at sign-up and unique across users (T-145).
8. Every self sign-up emails the super admins with the new user's details (`SignupAlert`, T-144; module 02).
7. Every sign-up / login / password change is recorded in the audit/security log.

## Screens (web)
`/billing/register`, `/billing/login`, `/billing/forgot-password`, `/billing/reset-password/{token}`, `/billing/verify-email`, profile page inside the app panel (name, business name, email, mobile, theme, plan, change password (also in the user menu of both panels; the admin login has "Forgot password?" too), devices, Delete account with password confirm; rules in `ProfileActions`, shared with the API).

## API
`POST /auth/register`, `POST /auth/login` (email, password, device_name → token, user), `POST /auth/logout`, `POST /auth/forgot-password`, `POST /auth/reset-password`, `GET /auth/me`, `PUT /auth/me`, `PUT /auth/password`, `GET /auth/devices`, `DELETE /auth/devices/{id}`, `POST /auth/email/resend`, `POST /auth/delete-account` (password confirm; account marked for deletion, tokens revoked, data purged after 30 days by a scheduled job). Public web page `/billing/delete-account` explains the process (store listing link).

## Acceptance criteria
- New user can sign up, verify, log in on web and app with the same credentials.
- Wrong password 6 times in a minute → 429.
- Revoking a device token logs that device out immediately (next API call → 401).
- Platform admin users cannot log into the subscriber panel as a subscriber unless they also own an account (separate flag).
