# Google + password account linking — 24 December 2026

**Repository:** `m5ham3ds/RAVEN23-BACKEND`  
**Branch:** `main` only.

## Owner-reported device evidence

The owner confirms that Google sign-in now succeeds on the Android device for a Google-created account. When trying Google sign-in with the same Gmail already used to register an email/password account, the app displayed:

`This email already has a password account. Sign in with your password first.`

The Backend source shows this was HTTP 409 `email_password_account_exists`, returned after successful Google token verification and email matching. It is an account-linking policy rejection, not an OAuth configuration failure.

## Authorized behavior

Owner decision D-063 authorizes both credential methods to authenticate the same RAVEN23 account when the email is exactly the same after normalization and Google proves authority over it.

Automatic linking requirements:
- Laravel validates the Google ID token signature, issuer, expiration and configured Web client audience.
- Google `sub` is non-empty and `email_verified` is strictly boolean `true`.
- Normalized token email exactly matches the existing account email.
- Google is authoritative for the email: the domain is `gmail.com`, or a verified Google Workspace token carries the signed `hd` claim.

Google documents these authority cases and warns that `email_verified=true` alone does not establish current ownership of a third-party email address without `hd`: https://developers.google.com/identity/sign-in/web/backend-auth

## Implementation

- Backend commit `d47d802dc98c4fdcc8133462b1a43babb01961a2` changes `AuthController::google()` to attach the verified Google `sub` to a matching eligible password account.
- Existing password hash is not rewritten. The original `provider=email`, email, name, username, photo/profile data and admin `is_account_verified` state remain unchanged. Google-verified email status is recorded if it was not previously verified.
- `google_id` remains the unique stable Google identity. A different Google `sub` already attached to the account remains an HTTP 409. Non-Gmail third-party addresses without Google Workspace `hd` remain ineligible for automatic linking.
- No new route, schema migration, email-only client matching, account merge, password reset, Firebase Auth enablement, or verifier/audience change is included.
- App runtime changes are unnecessary: the Flutter client already sends the ID token to Laravel and consumes the returned Sanctum session.

## Regression coverage

- SQLite feature tests verify Gmail and verified Workspace links, both login methods returning the same user ID, repeat Google login, preserved password hash/name/provider/admin verification, and refusal for third-party email without `hd`.
- PostgreSQL integration test and workflow selection were added in commit `e6cee228391eeda1c15513e01d038d4e5a4b31d8` to exercise the same flow with actual PostgreSQL/Sanctum sessions.
- Acceptance remains **PENDING** until Docker, Security, Authentication and Pint all pass on one Backend SHA, followed by the owner phone test confirming both methods open the same account and the password remains usable.
