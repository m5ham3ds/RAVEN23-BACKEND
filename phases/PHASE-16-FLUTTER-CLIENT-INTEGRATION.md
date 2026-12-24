# Phase16 — Flutter client integration with RAVEN23 Laravel Backend

**Status:** IN_PROGRESS — app-side 66D/66E/66F have automated acceptance; live end-to-end acceptance remains open.
**Date opened:** 21 December 2026
**App repository:** m5ham3ds/RAVEN23
**Backend repository:** m5ham3ds/RAVEN23-BACKEND
**Branch policy:** main only in both repositories. No branches.

## 1. Owner direction

The owner explicitly reopened the primary Flutter repository for integration with the Backend on 21 December 2026. Backend D-054 is superseded only for repository access, as recorded in D-061. Laravel remains authoritative for accounts and sessions. Google Sign-In remains independent from Firebase Authentication.

## 2. Audited baselines

- Backend main: 763ce00f4c247afc7a5221a8e3e43e55a305a749; Docker #877, Security #623, Authentication #499 and Pint #621 succeeded on this docs head.
- Backend last code-verified source SHA: 013448688e3816d3edc4dd3f7f0836942e4a99d7; Docker #876, Security #622, Authentication #498 and Pint #620 succeeded.
- API manifest: 9a71792808e21634f4c4cb115ce9fbda1c1e09d6, 42 route/method/auth records.
- App main at audit start: 69129e97862af2bc1b6255d960acd300926079c3; Android CI #384 was in progress. OAuth metadata test, Flutter setup, formatting, analyze and focused Flutter tests had succeeded through the pre-build test step; Android wrapper/build gates had not completed.
- Both repositories were inspected on main; no new branch was created.

## 3. Confirmed API coverage

Backend exposes email/password register and login; Google OAuth; guest; logout; profile/update; change-email/password; account deletion; password reset request/consume; email verify/resend; signed-in device list and revocation; preferences and supported bookmarks/recently-watched/playlists/Wellness sync.

Flutter already has Laravel repositories/session management for email/password, Google, guest sessions, restore, logout, profile, email/password change, deletion, forgot request, and several sync functions.

## 4. Confirmed gaps and mismatches

1. Flutter change-password accepts 7 characters; Backend enforces at least 8.
2. Backend has no hosted ads catalog/impression/click routes. App commit 69129e9 disables the ads flag by default, but main.dart still unconditionally configures HostedAdsRepository. The loader must be disabled and tested for zero HTTP requests.
3. AuthRepository has a reset method, but Raven23AuthService/screen/deep-link workflow is not complete. Backend password recovery returns 503 while RAVEN23_AUTH_MAIL_ENABLED=false.
4. Backend email verify and notification endpoints exist; Flutter has no complete resend/receive/deep-link/verify flow. Real delivery remains disabled.
5. Backend supports signed-in device listing and session revocation; Flutter currently has push-subscription registration rather than a full device-session management UI.
6. POST /auth/firebase/exchange does not exist. Phase12A and app Phase65C remain open. Do not substitute Google ID verification, match solely by email, or delete local source data/legacy owner namespaces.
7. No disposable staging or physical Android E2E URL was identified. Emulator 10.0.2.2 is not a physical-phone endpoint.
8. Other absent contracts: config/bootstrap, hosted ads, announcements/messages, playlist imports and payment/top-up flows.

## 5. Ordered implementation gates

- 16A — Route/DTO reconciliation: compare every consumed endpoint, method, auth mode, payload/response/error shape and feature flag to routes/api.php and contracts/api-v1.json.
- 16B — Auth client correctness: align password validation and response mapping; test register/login/Google/guest/restore/profile/logout/change-email/change-password/delete with mock adapter and Backend feature tests.
- 16C — Unsupported features off: disable Hosted Ads catalogue loading when its feature flag is false, not merely telemetry. Keep unrelated network banner providers unchanged.
- 16D — Recovery and verification UX: ACCEPTED at automated client/build level by App CI #396. Action-link parsing, reset completion, email-verification consumption and resend wrapper are implemented. External mail delivery remains disabled/fail-closed.
- 16E — Device sessions: ACCEPTED by App CI #394 on app SHA `a9e9a5a`; owner-scoped list, revoke-one, revoke-all, response mapping and local session clearing are covered by repository/widget tests.
- 16F — Sync contract verification: ACCEPTED at automated client/contract level by App CI #402. Recently Watched v2 device-bound snapshot/page/ACK, owner-transfer replay and local tombstone precedence are covered. Bookmark, Playlist and Wellness tests are included in CI. Live cross-device E2E remains under 16G.
- 16G1 — ACCEPTED through real Flutter-to-Laravel HTTP in GitHub Actions (E2E #14, App `cbc4e68`, Backend `4844796`): register/login/profile, Recently Watched v2 snapshot/ACK, guest upgrade/token rotation, revoke-one and revoke-all with old-token HTTP 401 checks. Uses a per-run PostgreSQL database and local Laravel server; no Cloud Staging is required per D-062. 16G2 — physical Android verification against a compatible published API remains WAITING_EXTERNAL/OWNER_TEST; no deployment is implied or authorized.

Each subphase needs exact changed-file lists, both relevant CI evidence and a phase report. Mocks do not count as live E2E.

## 6. External and production boundaries

Mail/Push/payment/hosting providers remain deferred by D-050/D-051. No credentials, console settings, provider environment, bucket, staging/production provisioning, deployment, DNS or cutover is changed. Legacy Firebase exchange is not added without the Secure Token verifier, UID mapping and conflict decisions. No real user accounts, production DB, destructive migration or owner re-key.

## 7. Protected-scope impact

This phase does not reopen unrelated protected feature changes by implication. Unchanged protected areas: online/offline player; source/provider catalog and PRIMARY/BACKUP order; quality policy; downloads/cache/recovery/DCIM export; subtitle discovery/selection/export; Manga/reader; Home/navigation; unrelated network banners; local data stores except explicitly tested auth-owner integration boundaries. Any required protected file touch must explain the direct auth dependency and include focused regression tests.

## 8. Initial change log — 21 December 2026

App commit 69129e97862af2bc1b6255d960acd300926079c3 changed only:
- lib/core/config/migration_flags.dart
- test/core/migration_flags_test.dart

It disables Hosted Ads in the default feature set and adds assertions for normal and Firebase-opt-in modes. This is not yet a complete ads fetch shutdown. CI #384 was still running when this document was authored.

**Disposition:** IN_PROGRESS; no live or production readiness claim.


## Implementation checkpoint — Flutter device sessions and live-contract test alignment — 21 December 2026

- App owner authorized direct integration on `main` only; app commit: `b738d43a2be11d8d380eb6c57abcc9a5ce3bf5c5`.
- 16E client implementation is now present: owner-scoped `GET /api/v1/user/devices`, `DELETE /api/v1/user/devices/{tokenId}`, and `DELETE /api/v1/user/devices`; the client maps Laravel `device_name` and `created_at` into the existing device view model and sends `sessionOwner` plus no-store cache policy.
- An account settings entry opens the signed-in devices page. Revoking a single session or all sessions is confirmed before the request; if the current token is revoked, the client clears the local session through the existing session controller.
- App tests cover response mapping, authenticated owner scoping, one-device and all-device revocation, malformed payload rejection, and rendering the server-provided sessions.
- The app's explicit foundation smoke test and opt-in migration E2E now use actual public routes (`health`, `billing/plans`) rather than unsupported `config/bootstrap`, `ads` or `messages/active` endpoints. The optional write-enabled E2E still requires an explicitly disposable non-production URL and the existing write authorization guard.
- App Android CI #390 is pending/running against the new commit at the time of this checkpoint; 16E must not be marked CI-accepted until its full test, Android ABI/offline and ARM64 APK gates pass.
- Backend main remains `a481b52b6ae5cc085d98889498bc42d52e7f7b89`; Docker #881, Security #627, Authentication #503 and Pint #625 all completed SUCCESS. No Backend runtime/API/schema changes were needed for this client-side slice.
- Phase16 remains IN_PROGRESS: reset/verification action-link UX and real mail delivery, live Google Android E2E, sync multi-device integration, and disposable staging/phone acceptance remain open. No production readiness is claimed.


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



## 9. Phase16 66D / 66F automated acceptance addendum — 21 December 2026

- App main validation SHA: `56cd9e73196258739a6b8a20d964e825e60adda1`; Android CI #402 completed SUCCESS (33/33 steps). [Workflow #402](https://github.com/m5ham3ds/RAVEN23/actions/runs/50723690316)
- 66D reset/verification action-link parser, Android App Link reception, reset completion and resend wrapper are implemented in the app and passed #396; outbound email is still fail-closed. No real email delivery is claimed.
- 66F sync-contract verification is ACCEPTED at automated client/contract level:
  - Recently Watched now requests v2 device-bound snapshots, validates stable page/snapshot metadata, reads all pages, applies them locally, then sends the ACK. The local cursor is persisted only after the server confirms the acknowledged revision.
  - First-device/full sync is read-only before ACK. Captured pending rows are replayed after snapshot application and ACK. The client never falls back to v1 on a device-identity error.
  - Unacknowledged writes remain pending; current owner is rechecked before ACK; effective update/tombstone timestamps match Laravel precedence, with server winning ties.
  - Owner-transfer/guest-remap fixtures use the v2 full snapshot/ACK/replay contract. Focused CI includes Recently Watched, Bookmark Sync, Wellness repository/engine, Playlist engine and owner-transfer tests.
- CI #402: 76 focused Flutter test files / 571 tests passed; Flutter format/analyze passed; 25 Android JVM contract tests passed (22 Media3/offline-download and 3 Mihon ABI); ARM64 release-flavor APK and size/ABI audit passed. APK 45.04 MiB, package `com.m5ham3ds.raven23`, `arm64-v8a` only; OAuth signer SHA-1 matched.
- APK artifact ID `17405104699`; build report/diagnostics artifact ID `17406206058`.
- Backend application source and API contracts were not changed in this slice; current Backend main `9d2465560ac861458f9ed3bebdb176559e2378a6` is documentation-only after the last code-verified source SHA `013448688e3816d3edc4dd3f7f0836942e4a99d7`.
- This is automated verification, not real cross-device/Staging E2E. 16G/66G live acceptance remains WAITING_EXTERNAL until a disposable non-production Backend target and synthetic account/device setup are approved. Mail delivery, live Google OAuth, Firebase exchange policy and Preferences consumer/policy remain open.

## 10. Addendum — 16G1 real HTTP acceptance without Cloud Staging — 21 December 2026

The owner directed the project to skip a separate Cloud Staging deployment and proceed directly with `main` integration. D-062 records the exact scope and safety boundary.

- **16G1 ACCEPTED:** App `790dc28b922f109288e9797bbd109c597411ec0f` passed [Laravel HTTP Integration #9](https://github.com/m5ham3ds/RAVEN23/actions/runs/50732531622). Flutter uses the real app `Dio`, `AuthInterceptor`, `AuthRepository`, `DeviceRepository`, and `RecentlyWatchedRepository`; requests reach a running Laravel HTTP server connected to an ephemeral PostgreSQL CI service.
- The workflow cloned and tested Backend main `ffb20470cb02e03476ba5c5bbe06c979d530b575`. Registration, same-device re-login/token replacement, authenticated profile, signed-in device listing, Recently Watched v2 full snapshot and ACK, cursor persistence after ACK, logout, and unauthorized profile rejection all passed.
- This is real client/server HTTP integration, not a mocked network; it is still CI-local and does not establish connectivity to the deployed Render service or physical Android behavior.
- **16G2 remains OPEN:** physical-phone verification must use a published Backend version that matches the accepted main contract. No Cloud Staging is required by D-062, but no production deployment is implied or authorized by that direction.
- No Backend runtime/PHP/routes/schema/migrations, production DB, Render/Neon resources, secrets, mail, OAuth/Firebase settings, DNS or external providers were changed by this acceptance slice.
- Phase16 remains IN_PROGRESS. Live Google Android OAuth, real email delivery, Firebase exchange/UID/account-linking policy and Preferences consumer/policy remain unaccepted.


## 11. Addendum — 16G1 expanded real HTTP guest/device-session acceptance — 21 December 2026

- **App source:** `cbc4e689f1c6b201241bc2639d21456956551faf`.
- **Workflow:** [RAVEN23 Laravel HTTP Integration #14 — SUCCESS](https://github.com/m5ham3ds/RAVEN23/actions/runs/50830822360).
- **Backend source checked out and tested:** `484479641e382fe17a368ba82c58fa525a7317ba`.
- The workflow ran Laravel over HTTP on loopback with a fresh PostgreSQL service for that run. It used the app's real Dio/AuthInterceptor/repositories and synthetic users/device identifiers.
- **PASS — test 1:** register and re-login, authenticated profile, current device list, Recently Watched v2 full snapshot and ACK with cursor persistence, a second device login, revoke-one, secondary token rejected (401), primary token still valid, revoke-all, and primary token rejected (401).
- **PASS — test 2:** anonymous guest account upgrades to a registered account without changing the numeric user ID; its token rotates and the old guest token is rejected (401).
- No production or legacy-user data was used. No separate Cloud Staging service was created. No Render/Neon/production resource, secret, DNS, mail, Push, Google/Firebase or payment provider was modified. No Backend PHP/API/schema/migration/runtime change was required.
- This accepts the CI-local **16G1 HTTP integration slice**, not a physical phone or production deployment. **16G2 remains open** for the owner's APK install and phone verification against a compatible published API. Phase16 remains IN_PROGRESS.

## 12. App Google OAuth signer evidence reconciliation — 24 December 2026

- The owner-confirmed Android SHA-1 was checked against the actual RAVEN23 build logs, not just the earlier report transcription. App Android CI run `51360891899` / job `158680567393` logged the same fingerprint for both the CI signing key and the actual APK signer: `5f5910d24c0328b2ae71ab4ec4c24340fd961610` (`5F:59:10:D2:4C:03:28:B2:AE:71:AB:4E:C4:C2:43:40:FD:96:16:10`). This is an exact match; the earlier `AB:1E:C4` comparison was a documentation error and is superseded by the dated evidence correction in `reports/GOOGLE-OAUTH-CONSOLE-SNAPSHOT-2026-12-24.md`.
- App source metadata and Gradle retain `com.m5ham3ds.raven23`. The app's Web `serverClientId` and Backend `GOOGLE_CLIENT_ID`/Google verifier audience agree exactly on `1021333219041-pvcdfbbia4qm8auut13usj6sf329ebb3.apps.googleusercontent.com`. The Backend verifier's signature/issuer/expiry/audience validation remains unchanged.
- Backend last code-validation commit `7115168af60f691394c7c4b119d200eb1debc256` passed Docker run `50923217464`, Security `50923217517`, Authentication `50923217500`, and Pint `50923217493`. App Android build `51360891899` and app-to-Laravel HTTP Integration `51360891883` also completed successfully.
- The Android OAuth Console package correction to `com.m5ham3ds.raven23` is not yet confirmed as saved by the owner. The most recent reported phone-side Google attempt remains the Credential Manager `[16] Account reauth failed` response; a successful Google ID token and Laravel session remain unobserved.
- **Disposition:** Backend Phase16 remains **IN_PROGRESS**. The CI/contract gates pass, but 16G physical-device Google OAuth acceptance and the owner-side Console package save remain open. Do not advance the integration phase or claim Google E2E acceptance until the device obtains a non-empty ID token, calls `POST /api/v1/auth/google`, and receives a valid Laravel session. No Backend runtime/API/schema/migration/secret/provider/deployment changes were made.


## 13. Owner confirmation — Android OAuth Console package correction saved — 24 December 2026

- The owner confirms the Android OAuth Client record in Google Auth Platform is now saved with package `com.m5ham3ds.raven23`. This supersedes the previous **OWNER ACTION PENDING** status for that Console field.
- Android OAuth Client ID: `1021333219041-u4n31iqa28upngeffq8goc8r12p6i9rd.apps.googleusercontent.com`.
- Android signer SHA-1 is `5F:59:10:D2:4C:03:28:B2:AE:71:AB:4E:C4:C2:43:40:FD:96:16:10`, directly confirmed against both CI keytool and actual APK apksigner output in App CI `51360891899` / job `158680567393`.
- Web audience remains exactly `1021333219041-pvcdfbbia4qm8auut13usj6sf329ebb3.apps.googleusercontent.com` in Flutter and Backend configuration.
- The Console save is owner-confirmed, not independently queried through a Google API. No code change to package, signer, Web audience, or Laravel verifier is warranted.
- Backend Phase16 remains **IN_PROGRESS**: physical-device Google E2E still needs a non-empty ID token, `POST /api/v1/auth/google`, and a valid Laravel session. The last reported device error was Credential Manager `[16] Account reauth failed`. Keep 16G open and do not claim Google E2E acceptance until that succeeds.
- No Backend PHP/routes/schema/migrations/secrets/providers/deployment settings were changed by the Console edit.


## 14. Google physical-device success and owner-authorized password-account linking — 24 December 2026

- The owner reports a successful physical Android Google sign-in with no Credential Manager/OAuth error for a Google-created account. A subsequent Google attempt for an email/password account created with the same Gmail reached Laravel and returned `409 email_password_account_exists`. This proves the Google ID-token-to-Laravel flow now works for the Google-created account; the new failure is the backend's previous account-linking policy, not OAuth setup.
- Owner decision D-063 authorizes adding Google as a second credential to the exact existing account when the verified address is Google-authoritative: `@gmail.com`, or a verified Google Workspace identity with signed `hd`. Laravel still validates ID-token signature, issuer, expiry and Web-client audience; `email_verified` must be strictly true and `sub` is the stable Google identity.
- Backend implementation commit: `d47d802dc98c4fdcc8133462b1a43babb01961a2`. Tests cover Gmail and Workspace linking, same-user Google/password sessions, password-hash/name/profile/admin-verification preservation, and rejection of third-party email without `hd`. PostgreSQL test and CI selection: `e6cee228391eeda1c15513e01d038d4e5a4b31d8`.
- No new route or schema migration is needed. No Flutter runtime change is indicated: AuthRepository already sends the Google ID token and consumes the returned Laravel session; the server owns identity linking. No Firebase Auth or Firebase exchange behavior changes.
- **Acceptance remains pending** until the newest Backend Authentication, Docker, Security and Pint workflows pass on the same main SHA, then the owner repeats the physical-phone test: Google first, password second, verify both return the same account/profile and the password still works. Until that device retest, keep the dual-login slice open.
- Other Phase16 gates remain open: external mail, Firebase UID/account-linking policy, Preferences consumer/policy and any broader multi-device journey not already accepted.
