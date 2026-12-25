# Phase19 — Unified RAVEN23 identity and ADMIN authentication

**Date:** 25 December 2026  
**Repositories:** `m5ham3ds/RAVEN23-BACKEND` and `m5ham3ds/RAVEN23-ADMIN`  
**Scope:** backend and ADMIN repositories only. The main RAVEN23 Flutter repository remains read-only.

## Owner-approved product decision

RAVEN23 has one canonical user identity. An existing verified, non-guest `users` row may receive an administrator membership. The same RAVEN23 password or the same verified Google identity authenticates that user in ADMIN. Having an account, knowing its email, or successfully authenticating as a normal user does not independently grant administrative access.

No public ADMIN registration or second administrator password is introduced. The first owner is granted by a server-side command after deployment. Other administrators are attached to existing verified RAVEN23 accounts and receive explicit permissions.

## Security architecture

- `admin_memberships` references `users.id`; role, status, permissions and encrypted TOTP secret are server-owned.
- Password login checks the existing user password hash. Google login verifies the ID token with the existing Laravel verifier and resolves the same user by stable Google `sub` or safely linked verified Gmail/Workspace address. It never creates a user.
- TOTP enrollment is mandatory. First proof provisions an encrypted TOTP secret and returns the enrollment key only after successful account credential/Google proof. No session is issued until a valid six-digit TOTP code confirms enrollment.
- `admin_sessions` is independent of Sanctum. Only a SHA-256 token hash is stored; sessions expire, can be revoked, and are revalidated against active membership and MFA state on every request.
- `admin_login_challenges` expire after five minutes, are one-time, and lock after five invalid attempts.
- `admin.auth` and `admin.permission` middleware protect server routes. Owner identity is additionally bound to a single-row owner registry; non-owner permission delegation cannot exceed the actor's own grants.
- Audit metadata records actions and permission changes, never passwords, ID tokens, MFA codes, TOTP seeds, or bearer tokens.
- Revoking a membership revokes active admin sessions and pending challenges.

## Endpoints in this slice

- `POST /api/v1/admin/auth/login`
- `POST /api/v1/admin/auth/google`
- `POST /api/v1/admin/auth/mfa/verify`
- `GET /api/v1/admin/auth/me`
- `POST /api/v1/admin/auth/logout`
- `GET /api/v1/admin/administrators`
- `POST /api/v1/admin/administrators` — grant an existing verified RAVEN23 user selected permissions
- `PATCH /api/v1/admin/administrators/{id}/permissions`
- `DELETE /api/v1/admin/administrators/{id}`

All management routes require the separate administrator bearer session and server-side permission middleware. There is no `/admin/auth/register` endpoint.

## Owner bootstrap

After the backend release and migration are applied, run from the backend service shell:

```bash
php artisan raven23:admin:bootstrap-owner verified-user@example.com
```

The command refuses unknown, guest, or unverified accounts and refuses to replace a different active owner. It does not create a RAVEN23 account, ask for a password, display an MFA secret, or issue a session. The owner enrolls MFA during the first ADMIN sign-in.

Do not run this command against production until the new migration has been deployed and the target account is confirmed to exist and be verified. The command is not an HTTP route.

## Google Android external requirements

The ADMIN package is `com.m5ham3ds.raven23admin`, so the main app's Android OAuth client is not a substitute. Google Android OAuth must include the ADMIN package and the SHA-1 fingerprint of the stable certificate used to sign the distributed ADMIN APK. Laravel continues to verify the Google ID token against the configured Web client ID. Current CI release signing is generated/debug and is not a stable OAuth identity. Before enabling Google for distributed ADMIN APKs, configure a stable signing keystore through GitHub Actions secrets and register its SHA-1 in Google Cloud. Never commit the keystore or credentials.

The code path is independent of Firebase Auth and sends only Google's ID token to the backend over HTTPS.

## Acceptance gates

1. Existing verified RAVEN23 password account can request an admin MFA challenge only when active membership exists.
2. Existing verified Google identity resolves to the same canonical user and still requires active membership.
3. Google email linking is restricted to safe Gmail/verified Workspace policy; no separate user is created.
4. No admin session is issued before correct TOTP verification.
5. A normal RAVEN23 Sanctum token is rejected by admin routes.
6. Session expiry, logout, membership revocation, and missing permission are enforced server-side.
7. TOTP secrets and session token material are encrypted/hashed at rest and absent from audit records.
8. Only one active owner is supported; bootstrap is CLI-only and guarded.
9. Backend and ADMIN CI gates pass on the exact commits under review.
10. Production migration/deploy/bootstrap and Google Console registration are tracked separately from CI acceptance; no live change is claimed by source tests.


## CI result

All backend acceptance gates passed on `8d3f6faffba124b17dcbe897dbff3b852349c5e4`: Docker #51836968057, Authentication Regression #51836968158, Pint #51836968137, Security #51836968097, and trusted-main signed release evidence. The Docker job also passed the updated Neon PostgreSQL 18 rehearsal for all 32 repository migrations and the synthetic backup/restore + isolated rollback checks.

This does not claim production deployment or migration. Google Android OAuth remains contingent on the ADMIN-specific Android client and stable release-signing SHA-1.


## Production activation — 25 December 2026

The migration `2026_12_25_000028_create_admin_access_tables` was applied to Neon production using the isolated Render one-off migration path and the existing `raven23_migrator` role. Render confirmed migration completion; all five new admin tables exist. The owner-selected existing user `msalah564s@gmail.com` (id 249) now has the only active owner membership (id 1), bound in `admin_owner_registry` and recorded in `admin_audit_logs`. MFA intentionally remains unenrolled until first sign-in. No account/password was created or changed.

The temporary migration URL and one-off flag were emptied after migration; cleanup deploy `dep-dcnctgl6e07s73fj35r0` is live. Backend CI acceptance remains the exact SHA recorded above. See `reports/PHASE-19-PRODUCTION-ADMIN-ACTIVATION-2026-12-25.md`.
