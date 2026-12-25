# Phase 21 — Optional MFA and working operations surfaces — 26 December 2026

## Scope
- ADMIN and Backend only, both on `main`.
- The primary `m5ham3ds/RAVEN23` repository remains untouched.

## Authentication decision
- Password and Google authenticate the existing canonical RAVEN23 user identity.
- Active administrator membership remains mandatory; ordinary Sanctum tokens remain rejected.
- TOTP is now opt-in per administrator membership. With `mfa_enabled=false`, successful first-factor authentication returns a short-lived, hashed-at-rest ADMIN session directly and creates no TOTP challenge or setup secret.
- With `mfa_enabled=true`, login continues to require the already-enrolled TOTP challenge and verification.
- The middleware accepts a session without MFA only when that membership has MFA disabled; enabled but unconfirmed or missing-secret memberships fail closed.

## Operational API surfaces
- Overview uses real aggregate counts from users, devices, push subscriptions, notification outbox, memberships and sessions.
- Users has permission-checked search and pagination and exposes account/profile metadata only; it does not expose passwords, Google subjects, bearer tokens or push tokens.
- Notifications reports outbox status, delivery metadata and subscription counts. Encrypted payloads and provider tokens are never selected. Push delivery remains disabled/deferred under D-050/D-051.
- Runtime configuration reports non-secret service health/configuration metadata only.
- Audit log resolves actor/subject identity and redacts sensitive metadata keys.
- Release management adds a forward-only release catalog with draft/publish/block/restore actions and audit entries. This catalog is admin-managed metadata; it is not yet wired into the primary mobile app's update flow, which remains out of scope.

## Tests
- Password login without MFA must return a session directly and no challenge.
- Existing enabled MFA still gates session issuance.
- Owner can read dashboard/users/notifications/runtime/audit and manage a release draft.
- Ordinary Sanctum-token denial, membership and permission checks remain in the existing regression suite.


## CI repair — first Phase21 validation

- Authentication regression suite passed (run #51860892086; 261 tests / 2,763 assertions in Docker feature suite).
- Pint run #51860892005 identified three style-only corrections: optional-MFA boolean negation spacing, an imported `Str` symbol in the release controller, and ordered route imports.
- The portable Docker required-file manifest now explicitly verifies the new ADMIN controllers, middleware, release migration 029 and focused feature tests, so later builds cannot silently omit the new release files.


## CI repair — Pint follow-up

- A second Pint run removed import and route-ordering errors but identified unary negation style in newly added controller guards. Those guards now use explicit null and integer checks, removing ambiguous unary syntax.


## CI repair — complete Laravel brace and logical-NOT formatting

- Corrected the empty dependency-injection constructor's method brace position and normalized logical NOT operator spacing in the two new ADMIN controllers to Laravel Pint's preset.


## CI repair — explicit boolean comparisons

- Replaced remaining unary logical-NOT operators in `AdminAuthController` with equivalent explicit null/boolean comparisons to satisfy the repository's Laravel Pint fixer set without weakening checks.
- Corrected constructor brace placement for a multiline signature.


## CI follow-up

- Removed the last unary negation from the Google MFA confirmation guard using equivalent explicit boolean checks.


## CI repair — empty constructor body

- Normalized the promoted-dependency constructor to Pint's single-line empty-body convention. No runtime behavior changed.


## CI repair — non-empty dependency constructor

- Converted promoted constructor dependencies into explicit readonly fields initialized inside a non-empty constructor body. This retains immutability and dependency injection while satisfying both Laravel Pint's brace-position and empty-body rules.


## CI repair — constructor signature layout

- Reduced the constructor signature to one line so the Laravel functions-opening-brace rule is unambiguous; dependency assignments remain explicit and readonly fields are preserved.
