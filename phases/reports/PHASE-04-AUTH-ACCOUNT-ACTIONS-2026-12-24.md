# Phase04 account actions — password change, password recovery and email change

**Date:** 24 December 2026  
**Repository:** `m5ham3ds/RAVEN23-BACKEND`  
**Branch:** `main` only  
**Implementation SHA:** `071a68a70bd8ccd7b98c79ba79fa489ace88c84d`  
**Parent:** `cb916bffc16e830eb2f4ab279ed9c3c6f0b98ef8`  
**Status:** PARTIAL — password-change server lifecycle regression accepted; email-change fail-closed guard accepted; actual mail delivery remains WAITING_EXTERNAL.

## Scope and source audit

Reviewed the current `AuthController`, API routes, notification outbox, queue worker entrypoint, Render service/environment metadata, Flutter request payloads, and both repositories' `phases` rules.

Relevant endpoints:

- `POST /api/v1/auth/forgot-password`
- `POST /api/v1/auth/reset-password`
- `POST /api/v1/user/change-password`
- `POST /api/v1/user/change-email`

The app sends the backend's expected fields: `email` for forgot-password; `current_password` + `password` for password change; `current_password` + `email` for email change.

## Changes made

Only these files changed in the implementation commit:

1. `app/Http/Controllers/Api/AuthController.php`
2. `tests/Feature/AuthLifecycleTest.php`

### Password change

The existing handler already validates the current password, applies the new password, and revokes every Sanctum token in a database transaction. Added a direct lifecycle regression proving:

- an incorrect current password returns 422 and leaves the hash and active sessions unchanged;
- a correct current password updates the hash and revokes all active tokens;
- old sessions receive 401;
- the old password no longer signs in and the new password does.

No password-change runtime behavior or password policy was weakened.

### Email change

The old handler could update the email and invalidate the old verification/recovery records even while mail was disabled, then return success with `verification_email_sent=false`. It now:

- checks mail/action-link readiness before touching the account when the address changes;
- returns 503 without mutating the account if verification delivery is not configured;
- enqueues the verification record inside the same transaction as the email update;
- rolls back the address and recovery-token changes if the verification record cannot be queued;
- logs only request reference and exception type if enqueueing fails.

The existing-password account's current password remains required. The linked Google credential is not used as a substitute for the password.

## Confirmed production blockers for email-based actions

Read-only Render inspection on 24 December confirmed:

- the service is still live on `cb916bffc16e830eb2f4ab279ed9c3c6f0b98ef8`, deploy `dep-dcmlmep42hec73f11m7g`;
- the listed environment-variable names do not include `RAVEN23_AUTH_MAIL_ENABLED`, `RAVEN23_AUTH_ACTION_URL`, or a configured mail transport;
- no dedicated Render Background Worker or Cron Job exists in the workspace for the backend service.

Backend defaults intentionally fail closed (`RAVEN23_AUTH_MAIL_ENABLED=false`, `MAIL_MAILER=log`, empty action URL). Outbound recovery and verification use the encrypted notification outbox and `mail` queue; the relay command `notifications:outbox-dispatch` is scheduled, but this Render service has no worker/scheduler deployment to process the mail queue.

Consequently:

- Forgot-password is expected to return 503 rather than send a reset email on the current live service.
- Email change on the new source code returns 503 and leaves the old address untouched until mail is operational.
- A provider, verified sender/domain, safe HTTPS/deep-link action URL, queue worker and periodic outbox dispatcher are all still required. D-050/D-051 defer provider selection until the complete Backend plan is finished. None was chosen, provisioned, or enabled in this work.

## CI evidence on the implementation SHA

All four Backend gates passed on the same SHA `071a68a70bd8ccd7b98c79ba79fa489ace88c84d`:

- Authentication Regression #51640721050 — SUCCESS: SQLite 33 passed / 306 assertions; PostgreSQL 5 passed / 140 assertions.
- Pint #51640721108 — SUCCESS.
- Security #51640721048 — SUCCESS (Gitleaks, source/image scans; no fixable HIGH/CRITICAL gate failure).
- Docker Validation #51640721085 — SUCCESS; SQLite Feature suite 188 passed / 2,070 assertions; restricted PostgreSQL integration/readiness, runtime checks, isolated rollback traffic switch, SBOM and signed release evidence all passed.

## Production and data boundaries

- No Render deployment of `071a68a` was performed. Live service remains on `cb916bf`.
- No environment variables, provider credentials, mail provider, worker, cron job, OAuth client, Firebase configuration, production database records or production migrations were changed.
- No real mailbox delivery was claimed.
- No password or recovery secret was read or logged.

## Acceptance matrix

| Item | Result | Evidence / remaining condition |
|---|---|---|
| Change password validates current password | PASS (automated) | SQLite AuthLifecycleTest; PostgreSQL lifecycle suite remains passing |
| Change password revokes all active sessions | PASS (automated) | New regression asserts both issued tokens are invalidated |
| Forgot-password code and fail-closed guard | PASS (existing backend tests) | External delivery NOT TESTED; current live config intentionally returns 503 |
| Email-change guard preserves current account email when mail is disabled | PASS (automated) | New regression asserts old email and reset token remain |
| Email verification mail reaches mailbox | WAITING_EXTERNAL | Provider, action URL, worker and scheduler are absent |
| Physical-phone change-password journey | NOT TESTED in this task | User's earlier failure needs its exact on-device response if it persists after source release |
| New backend code live on Render | NOT DEPLOYED | Requires separate owner approval |

## Next permitted work

1. Keep Phase04 PARTIAL; do not mark it COMPLETE.
2. After the provider decision at the end of the Backend plan, configure and verify mail delivery with a safe action-link host, worker and outbox scheduler in an approved environment.
3. Only then test forgot-password request → mailbox link → reset → sign in, plus change-email → verification link → verified state.
4. Deploy `071a68a` only after separate explicit owner approval.
