# Phase19 implementation report — 25 December 2026

## Scope and base

- Backend base: `c92cace20925bd4b40a48a86e977a830cbbe9a58`.
- ADMIN base: `1b5d9b83041eb043c7d22bb1891330365bd36b28`.
- Only `RAVEN23-BACKEND` and `RAVEN23-ADMIN` are in scope. The main Flutter application repository remains unchanged.
- Work is committed directly to `main`; no branch was created.

## Implemented backend slice

- Added `admin_memberships`, `admin_owner_registry`, `admin_login_challenges`, `admin_sessions`, and `admin_audit_logs`.
- Reused the existing `users` record and password hash for RAVEN23 email/password authentication.
- Added verified Google ID-token authentication through the existing `GoogleIdTokenVerifier`; it resolves or safely links the same account and never creates a user.
- Added RFC 6238 TOTP enrollment/verification, encrypted secret storage, five-minute one-time challenges, five-attempt limit, and independent hashed admin session tokens.
- Added middleware that explicitly rejects ordinary Sanctum tokens, validates active membership/MFA state on every admin request, and enforces server-side permissions.
- Added one-time CLI owner bootstrap and endpoints to grant, change, list, and revoke administrator memberships. Only existing verified non-guest RAVEN23 accounts qualify.
- Added focused authentication/security tests covering password identity reuse, Google account linking, MFA-before-session, normal-token rejection, permission denial, owner bootstrap, and absence of public registration.

## Not completed / external gates

- CI is pending for the implementation commit; only successful same-SHA gates can close this code slice.
- Production migration and deployment are not performed. Render Auto Deploy remains disabled.
- The owner bootstrap command has not been run against production, and no live database rows were changed.
- The ADMIN Google Android client needs package `com.m5ham3ds.raven23admin` and SHA-1 for a stable distributed signing certificate. Current CI signing is generated/debug and must not be used as a long-lived Google OAuth identity.
- Real Android Google login, installed-device TOTP enrollment, and server-deployed login remain pending those external gates.

## Security notes

No password, token, Google ID token, TOTP secret, MFA code, or private signing material was added to source control or audit metadata. No changes were made to the RAVEN23 app repository.
