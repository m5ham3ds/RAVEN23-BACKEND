# Phase16 report — Flutter / Laravel integration reconciliation

**Date:** 21 December 2026
**Backend baseline:** 763ce00f4c247afc7a5221a8e3e43e55a305a749
**App baseline at review:** 69129e97862af2bc1b6255d960acd300926079c3
**Backend API manifest:** 9a71792808e21634f4c4cb115ce9fbda1c1e09d6 (42 records)
**State:** Source audit completed for this snapshot; implementation remains IN_PROGRESS.

## Executive result

The app does not need a new authentication stack. It already has Laravel repositories, bearer/session handling, and flows for email/password, Google OAuth and guest sessions. The Backend has matching routes and extensive local/SQLite/PostgreSQL tests. Remaining work includes client API completeness, UX/deep-link integration, policy mismatches and real-device/staging acceptance.

## Confirmed evidence

- Backend current main docs head 763ce00: Docker #877, Security #623, Authentication #499 and Pint #621 all SUCCESS.
- Backend code SHA 0134486: Docker #876, Security #622, Authentication #498 and Pint #620 all SUCCESS.
- App commit 69129e9: CI #384 was in progress. OAuth metadata test, Flutter setup/SDK, formatting, analyze and focused Flutter tests succeeded through the pre-build test step. Gradle wrapper and subsequent Android stages had not completed.
- Manifest 9a71792 contains exactly 42 route/method/auth records.

## Source-to-source findings

1. Email/password, Google and guest auth routes exist. Google ID-token verification is separate from Firebase.
2. Backend supports profile/account operations.
3. Backend verifies one-time email and password-reset tokens, but external delivery is fail-closed (RAVEN23_AUTH_MAIL_ENABLED=false). Flutter lacks a complete reset-token/deep-link and email-verification UI.
4. At audit start, Backend signed-in device GET/DELETE routes existed but Flutter had no full session list/revoke UI. This client gap is now implemented in App main commit `b738d43a2be11d8d380eb6c57abcc9a5ce3bf5c5`; CI #390 is pending.
5. Flutter change-password accepts 7-character new passwords, while Laravel requires at least 8.
6. Hosted Ads/config/announcements routes are absent; app commit 69129e9 disables ads in MigrationFlags but main.dart still unconditionally configures HostedAdsRepository.
7. Legacy Firebase session exchange remains absent; Phase12A and app Phase65C remain open.
8. No disposable staging or physical Android E2E target was identified; 10.0.2.2 is emulator loopback, not an address for a physical phone.

## Work performed

- Reopened the app repository scope pursuant to owner direction; D-061 records D-054 supersession limited to app-repository access.
- Added the Phase16 cross-repository plan and this report.
- Backend API inventory is being reconciled to the 42-record manifest, including verify/resend/device endpoints and read-only billing routes.
- App commit 69129e9 changed only lib/core/config/migration_flags.dart and test/core/migration_flags_test.dart. It disables Hosted Ads in the default feature set but does not yet prove the catalog loader is disabled.

## Not performed

No Backend runtime PHP/schema/migration changes. No OAuth/Firebase console or provider settings. No external mail, Push, payment or storage provider selection/activation. No secrets, real accounts, production database, migration, deployment, DNS or cutover. No live Google login or physical-device call to the Backend.

## Next acceptance work

1. Complete app CI #384 before adding follow-up code to avoid cancelling the active build.
2. Disable HostedAdsRepository end-to-end when ads is false and prove it sends no request.
3. Correct password length to 8 in the Flutter change-password screen and add a widget regression test.
4. Implement reset/verify/deep-link wrappers/UI only after action-link scheme is specified; leave mail delivery disabled until provider decision.
5. Add signed-in device list/revoke client functionality using existing owner-scoped routes.
6. Run both repositories' relevant CI. Defer live E2E until disposable staging is separately approved.

**Conclusion:** the source-level account/API foundation is materially present, but not fully integrated in real usage. Phase16 remains IN_PROGRESS and the project is not production-ready.


## CI refresh — 21 December 2026

- Backend main at this CI refresh: `5fe45c8afa60a67ca9fca4b5ac34bfcbb688fd8a` (documentation-only changes).
- Docker #880: SUCCESS — PostgreSQL integration role, synthetic Neon PostgreSQL 18 migration rehearsal, encrypted backup/restore, non-root HTTP/readiness and isolated release rollback gates completed.
- Security #626: SUCCESS — secret, dependency, filesystem and exact production-image gates completed without a reported gate failure.
- Authentication #502: SUCCESS.
- Pint #624: SUCCESS.
- App CI #384: SUCCESS on App SHA `69129e97862af2bc1b6255d960acd300926079c3`; Flutter format/analyze, focused tests, Android ABI/offline tests, ARM64 APK build and ABI/size audit all passed. The subsequent current app fixes are in SHA `2639d79dc21345cf6b9ec2d1f75b0d00d61182f5`, with App CI #386 pending/running at report refresh.
- No live E2E, Google production login, external mail, staging deployment, production DB or real accounts were used.


## Addendum — App-side signed-in device sessions — 21 December 2026

The owner authorized direct integration work on the Flutter repository, still using `main` only. App commit `b738d43a2be11d8d380eb6c57abcc9a5ce3bf5c5` adds the account device-session page and owner-scoped client calls for the existing Backend list/revoke routes. The client explicitly maps Laravel's `device_name` and `created_at` response fields, uses no-store requests with the current session owner, and clears the local session after revoking the current device or all tokens. Repository and widget tests were added to Android CI. App CI #390 is the validation run for this implementation; it is not yet accepted at this report timestamp.

The standalone smoke test and optional migration E2E were aligned to the implemented health and billing catalog routes. Missing bootstrap, ads and active-message endpoints are no longer treated as existing routes by those tests. This does not implement or approve Phases14/15, enable purchases, or enable external providers.

Backend source SHA remains `a481b52b6ae5cc085d98889498bc42d52e7f7b89`; Docker #881, Security #627, Authentication #503 and Pint #625 are all SUCCESS. No Backend PHP, route, migration, database or infrastructure changes were made in this client-only slice. Phase16 remains IN_PROGRESS until the app CI gates, remaining email/deep-link flows and disposable non-production live E2E are accepted.


## App CI follow-up — widget-test timeout diagnosis and correction — 21 December 2026

- App commit `b738d43a2be11d8d380eb6c57abcc9a5ce3bf5c5` introduced the signed-in-device screen and client operations against the existing Backend routes.
- App CI #390 failed in the focused Flutter group due to test setup order: EasyLocalization accessed SharedPreferences before the SessionHarness installed its mock. The test setup was corrected in App commit `27a5191cb94f4237b53bceefcae779ed39d6af9f`.
- App CI #391 then passed formatting and Analyze and recorded 554 passing tests, but the new signed-in-device widget test did not settle; its indeterminate loading animation kept `pumpAndSettle` waiting until the 10-minute widget-test timeout. This is a test lifecycle failure, not evidence of a Backend API assertion failure. It did not reach Android ABI tests or APK build.
- App commit `32292eb624e6cc1f01d4ece5b3b013e180112762` replaces the unbounded `pumpAndSettle` in that widget test with six bounded 100 ms frames and an explicit assertion that the authenticated `/api/v1/user/devices` request occurred. This should expose an unresolved request as a direct contract assertion instead of a long timeout.
- App Android CI #392 is running against `32292eb`; Phase16 16E is still CI-PENDING and must not be accepted until the full Flutter, Android ABI/offline and ARM64 APK/audit gates pass.
- Backend main remains `147560a30fdb6346fb33494049a294feaf196a39`. No Backend runtime, route, database, migration or infrastructure changes were made for these App-side test repairs. Backend full CI at source `a481b52b6ae5cc085d98889498bc42d52e7f7b89` remains Docker #881, Security #627, Authentication #503 and Pint #625 — all SUCCESS.
- No live Google, real email, physical-phone-to-staging, production DB, external provider, deployment or production-readiness claim is made.


## App CI #394 — Phase16 16E signed-in sessions ACCEPTED — 21 December 2026

- App main validation SHA: `a9e9a5ae68322ac066a6b0dae8bf2132d29d4afb`.
- App Android CI #394 completed SUCCESS; all 33 workflow steps succeeded, including Flutter formatting/analysis, focused Flutter regression tests, Android ABI/offline-download tests, ARM64-only release APK build, ABI/size audit, and artifact/diagnostic uploads.
- The implementation covers the existing Backend Sanctum routes: `GET /api/v1/user/devices`, `DELETE /api/v1/user/devices/{tokenId}`, and `DELETE /api/v1/user/devices`. Client maps `device_name` and `created_at`, uses no-store requests with account-owner scope, asks for confirmation before revocation, and clears local auth state when current/all tokens are revoked.
- Regression coverage verifies token bearer header, current-owner checks, stale-owner rejection, JSON mapping, revoke-one/revoke-all and widget rendering. The UI widget test uses an injected repository; production path uses AuthRuntime's authenticated session.
- CI #390–#393 were intermediate test-harness setup/lifecycle/matcher failures; #394 is the first full run to pass every workflow step. The old statements that #393 is pending are superseded by this acceptance note.
- This establishes automated Flutter/Android build and mocked-contract acceptance only. It does not establish a live Android-to-Backend round trip or production readiness.
- Phase16 remains IN_PROGRESS for recovery/verification action links and real mail (provider disabled), Google Android live E2E, Firebase exchange policy/endpoint, multi-device sync E2E, disposable staging and physical-device verification. No Backend PHP, route, schema, migration, database or infrastructure change was required for 16E.



## Addendum — App-side 66D/66F automated acceptance — 21 December 2026

- App main `56cd9e73196258739a6b8a20d964e825e60adda1`; [Android CI #402 SUCCESS](https://github.com/m5ham3ds/RAVEN23/actions/runs/50723690316), all 33 steps completed.
- 66D action-link UX (reset/verify/resend wrapper) passed App CI #396. External mail remains disabled/fail-closed.
- 66F Recently Watched client upgrade to v2 is accepted at code/contract test level: device-bound sessions, stable cursor pagination, snapshot ID/revision/time validation, local apply before ACK, cursor persistence only after exact ACK success, pending-write replay after full sync ACK, and no fallback to v1 on identity errors.
- Tombstone conflict resolution now matches server effective-timestamp precedence; owner-transfer tests cover the v2 first-pull/ACK/replay sequence. Focused CI now includes Bookmark Sync and Wellness test suites as well.
- #402 test/build evidence: 76 Flutter test files / 571 tests passed; 25 Android JVM contract cases passed (22 Media3/offline + 3 Mihon ABI); ARM64 release-flavor APK built/audited at 45.04 MiB, `arm64-v8a` only, app ID `com.m5ham3ds.raven23`; Google OAuth signer fingerprint matched.
- APK artifact ID `17405104699`; diagnostics/report artifact ID `17406206058`.
- No Backend PHP/API/schema/migration/runtime changes, no live server/Google/mail/production account, no Staging or physical-phone E2E. Preference synchronization remains without an app consumer pending the per-device vs account-wide policy.
- Phase16 remains IN_PROGRESS; 66G live Staging and phone acceptance remains WAITING_EXTERNAL.

## Addendum — 16G1 real Flutter-to-Laravel HTTP integration accepted — 21 December 2026

- **App source:** `790dc28b922f109288e9797bbd109c597411ec0f`.
- **Workflow:** [RAVEN23 Laravel HTTP Integration #9 — SUCCESS](https://github.com/m5ham3ds/RAVEN23/actions/runs/50732531622).
- **Backend source checked out and tested:** `ffb20470cb02e03476ba5c5bbe06c979d530b575`.
- Job created an ephemeral PostgreSQL 16 service, installed the current Backend dependencies, ran all migrations only after a strict CI database guard, started Laravel on `127.0.0.1`, and checked its health route.
- Flutter then used the production app's real Dio IO client against that Laravel HTTP server. The successful test covered register, session owner/token, same-device login replacing the older token, authenticated profile, signed-in device list, Recently Watched v2 full snapshot, server ACK and cursor persistence after ACK, logout and rejection of an unauthenticated profile call. Test result: `00:00 +1: All tests passed!`.
- First two attempts failed because `TestWidgetsFlutterBinding` intercepted HttpClient requests and returned synthetic HTTP 400 responses; the Laravel server only saw readiness probes. The fix removed explicit widget binding and SharedPreferences mock use from this pure HTTP test, replacing preferences with the existing `FakeKvStore` while retaining real Dio networking. #9 is the successful corrected attempt.
- This is **16G1 PASS** and not a Cloud Staging deployment, a Render round trip, or a physical-phone test. It uses only synthetic CI data and a disposable test database.
- The owner explicitly directed that a separate Cloud Staging environment is not required for this integration slice. See D-062. This does not authorize deployment to the current Render service or production database operations.
- No Backend runtime/API/schema/migration code changed; no production data or account was read, modified or deleted. Phase16 remains IN_PROGRESS; 16G2 phone check and external Google/mail/Firebase/Preferences gates remain open.


## Addendum — 16G1 expanded real HTTP verification: guest upgrade and multi-device session revocation — 21 December 2026

- **App main:** `cbc4e689f1c6b201241bc2639d21456956551faf`.
- **Laravel HTTP Integration #14:** [SUCCESS](https://github.com/m5ham3ds/RAVEN23/actions/runs/50830822360) — two tests passed.
- **Backend main tested by the workflow:** `484479641e382fe17a368ba82c58fa525a7317ba`.
- The test starts a real Laravel HTTP server and uses a PostgreSQL service isolated to the GitHub Actions run. The Flutter app's real Dio client and repositories issue the requests; account and device values are synthetic.
- In addition to the earlier register/login/profile, device listing and Recently Watched v2 snapshot/ACK, the first test signs in a secondary device, revokes that device, proves its token receives HTTP 401 while the primary stays authenticated, revokes all sessions, and proves the primary token also receives HTTP 401.
- The second test upgrades a tracked guest account to a registered account, confirms the user ID is retained, confirms the token changes, and proves the old guest token is rejected.
- This extends **16G1 PASS**. The earlier HTTP integration #9 remains historical evidence; #14 is the newer, stronger run on the current App and Backend main heads.
- This does not test the deployed Render service or a physical Android phone. No Cloud Staging, deployment, Neon/production DB, credentials/secrets, DNS, mail, Push, Google/Firebase settings or external provider was changed. No Backend runtime code change was needed.
- **16G2 remains open:** the owner must install an ARM64 APK and verify the configured published API endpoint once a compatible Backend version is deliberately made available. Phase16 remains IN_PROGRESS; live Google OAuth, external mail delivery, Firebase exchange/identity policy and Preferences consumer/policy remain open.