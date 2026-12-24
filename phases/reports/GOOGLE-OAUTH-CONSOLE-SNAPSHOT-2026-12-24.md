# Google OAuth Console snapshot and integration baseline — 24 December 2026

**Status:** Owner-transcribed evidence snapshot. This document records what the owner copied from Google Auth Platform. It is intentionally immutable as an evidence record; apparent transcription errors are preserved and separately identified. It does not authorize changes to Google Cloud, the app identity, or Backend verification.

## Scope and architecture

RAVEN23 uses Google Android sign-in to obtain an ID token, then sends that token to Laravel through `POST /api/v1/auth/google`. The app does not use Firebase Authentication as the sign-in backend. Laravel must continue verifying the ID token signature, issuer, expiry and audience; do not weaken verification to work around a client configuration mismatch.

Repositories:
- App: `m5ham3ds/RAVEN23`, `main`.
- Backend: `m5ham3ds/RAVEN23-BACKEND`, `main`.

## 1. Google Auth Platform → Branding (owner transcription)

- App name: `RAVEN23`.
- User support email: `msalah564s@gmail.com`.
- Authorized domain shown: `raven23-m5ham3ds.firebaseapp.com`.
- Developer contact email: `msalah564s@gmail.com`.
- No homepage, privacy policy or terms-of-service URL was supplied in the transcription; their state is unknown.

The Branding page is not proof that Android OAuth package/SHA-1 or Web client ID values match the app.

## 2. Google Auth Platform → Clients → Android client (owner transcription)

- Android OAuth Client ID: `1021333219041-u4n31iqa28upngeffq8goc8r12p6i9rd.apps.googleusercontent.com`.
- Name: `Android client for com.m5ham3d.raven23 (auto created by Google Service)`.
- Package name: `com.m5ham3d.raven23`.
- SHA-1 exactly as transcribed: `5F:59:10:D2:4C:03:28:B2:AE:71:AB:4E:C4:C2:43:40:FD:96:16:10`.
- Console note: changes may take 5 minutes to a few hours.

### Android mismatch against the source/build baseline

The actual RAVEN23 app package in Gradle and CI is `com.m5ham3ds.raven23`, with an **s** after `m5ham3d`. The package transcribed from the Android OAuth client is `com.m5ham3d.raven23`, without that s.

The current CI APK signer fingerprint is:

`5F:59:10:D2:4C:03:28:B2:AE:71:AB:1E:C4:C2:43:40:FD:96:16:10`

The owner-transcribed Android OAuth fingerprint contains `AB:4E:C4`, while the CI fingerprint contains `AB:1E:C4`. They are not identical. The remote Android client is therefore **not yet verified as matching** the installed CI APK. Do not call it a confirmed match.

## 3. Google Auth Platform → Clients → Web client (owner transcription)

- Client type: Web application.
- Name: `Web client (auto created by Google Service)`.
- Client ID as transcribed: `102133219041-pvcdfbbia4qm8auut13usj6sf329ebb3.apps.googleusercontent.com`.
- Authorized JavaScript origins as transcribed:
  - `http://localhost`
  - `http://localhost:5000`
  - `https://raven23-m5ham3ds.firebaseapp.com` (URL normalized from the transcription; exact Console value not independently checked).
- Authorized redirect URI as transcribed:
  - `https://raven23-m5ham3ds.firebaseapp.com/__/auth/handler` (normalized from the transcription; exact Console value not independently checked).

The Web client ID currently configured by the RAVEN23 app and expected by Backend is:

`1021333219041-pvcdfbbia4qm8auut13usj6sf329ebb3.apps.googleusercontent.com`

The transcribed ID appears to differ in the numeric prefix. Verify the complete value character-by-character in Google Auth Platform before asserting it matches. Do not replace the configured Web audience with an Android client ID.

## 4. Canonical app/backend integration values

These are the repository/build baseline, distinct from the owner's transcription of the Console:

| Item | Source/build baseline |
|---|---|
| Android application package | `com.m5ham3ds.raven23` |
| CI APK signer SHA-1 | `5F:59:10:D2:4C:03:28:B2:AE:71:AB:1E:C4:C2:43:40:FD:96:16:10` |
| Web/server OAuth client ID | `1021333219041-pvcdfbbia4qm8auut13usj6sf329ebb3.apps.googleusercontent.com` |
| Google exchange endpoint | `POST /api/v1/auth/google` |

Do not conflate these values with the owner-transcribed console values above. The CI signer value applies to the CI-built artifact identified by the app repository's build report; another APK signed with another key may have another fingerprint.

## 5. Security and change-control constraints

1. Preserve the exact owner transcription in this file as historical evidence, including apparent typos.
2. Do not silently normalize or replace values in this snapshot.
3. Any verified correction must be a new dated addendum with evidence and exact values.
4. Do not delete/recreate OAuth clients, change package IDs, change the configured Web client ID, change Laravel audience verification, or enable Firebase Authentication as a speculative fix.
5. Never commit OAuth client secrets, private keys, access tokens or ID tokens.
6. A successful CI build proves local package/signature/source consistency only; it does not prove the live Console configuration is correct.

## 6. Diagnostic state and acceptance gate

The owner's recent device attempts returned Credential Manager detail `[16] Account reauth failed`, with cleanup diagnostics reporting success before and after the attempt. This is a provider-side failure before a confirmed ID-token-to-Laravel exchange; it does not establish that Laravel rejected a token.

Phase66G Google physical-device acceptance remains open until all are observed:
- Google authentication returns a non-empty ID token.
- RAVEN23 sends `POST /api/v1/auth/google`.
- Laravel verifies the token against the configured Web client audience and creates/returns a valid app session.
- Email/password authentication remains unaffected.

**Immediate investigation priority:** verify exact Android package and SHA-1 in the Android client, and exact Web client ID in the Web client, against the canonical source/build baseline above. No code-side audience or package changes should be made until those external values are accurately verified.

## 7. Snapshot integrity

This report is a dated baseline record and must not be edited in place to make an unverified value appear correct. Append separately dated addenda when new evidence is obtained. Changes to runtime configuration require explicit owner approval and a documented, tested reason.


---

## Owner clarification — corrected OAuth client IDs and intended Android package correction — 24 December 2026

This addendum records the owner's latest clarification. It does not alter the earlier dated transcription; the earlier values remain preserved as historical evidence.

### Values now explicitly confirmed by the owner

- Android OAuth Client ID: `1021333219041-u4n31iqa28upngeffq8goc8r12p6i9rd.apps.googleusercontent.com`.
- Web OAuth Client ID (the `Web client (auto created by Google Service)`): `1021333219041-pvcdfbbia4qm8auut13usj6sf329ebb3.apps.googleusercontent.com`.
- Android SHA-1 supplied again by the owner: `5F:59:10:D2:4C:03:28:B2:AE:71:AB:4E:C4:C2:43:40:FD:96:16:10`.

### Package name correction planned by the owner

The owner intends to change the Android OAuth client's package name in Google Auth Platform to the exact RAVEN23 application ID:

`com.m5ham3ds.raven23`

This is a planned owner-side Console edit. It has not been independently observed or verified as saved yet. Until the owner confirms the edit has been saved, report the Console package correction as **PENDING**, not complete.

### Web client ID comparison

The clarified Web client ID exactly matches the Web/server client ID configured in RAVEN23 source and expected by the Laravel verifier:

`1021333219041-pvcdfbbia4qm8auut13usj6sf329ebb3.apps.googleusercontent.com`

This resolves the prior numeric-prefix transcription discrepancy for the Web client ID. Keep this Web client ID as the `serverClientId` / ID-token audience. Do not substitute the Android OAuth client ID in Flutter or Laravel.

### Android SHA-1 comparison — still unresolved

The owner-reconfirmed Console SHA-1 is:

`5F:59:10:D2:4C:03:28:B2:AE:71:AB:4E:C4:C2:43:40:FD:96:16:10`

The CI-extracted signer SHA-1 for the recorded RAVEN23 APK remains:

`5F:59:10:D2:4C:03:28:B2:AE:71:AB:1E:C4:C2:43:40:FD:96:16:10`

They differ at one hexadecimal pair: the owner-supplied value has `4E`; the CI signer has `1E`. These fingerprints are not equal. Do not mark the Android OAuth client as matching the CI APK until the exact certificate fingerprint is rechecked against the intended installed/build artifact and the Console value is corrected or otherwise verified.

### Change-control and current state

- Android OAuth Client ID: owner-confirmed value recorded above.
- Android package correction to `com.m5ham3ds.raven23`: **OWNER ACTION PENDING**.
- Android SHA-1 exact match with CI APK: **UNRESOLVED**.
- Web OAuth Client ID source/Backend match: **CONFIRMED** by exact string comparison.
- No repository application code, Backend code, client IDs, signing configuration, or live Google Cloud settings were changed by this documentation update.
- Preserve this addendum as a later evidence point; do not rewrite the earlier snapshot. After the owner saves the Console package correction and the Android SHA-1 is verified, append another separately dated addendum with the observed values.


## Verified CI signer evidence correction — 24 December 2026

This dated addendum supersedes the earlier conclusion in this report that the owner-supplied Android SHA-1 differed from the CI APK signer. The earlier `AB:1E:C4` transcription in this report was incorrect.

### Direct evidence from the build job

- Repository: `m5ham3ds/RAVEN23`, branch `main`.
- Tested app source commit: `a2d90f0257645a43e4f4a458640f7a3b63ae3865`.
- GitHub Actions Android build run: `51360891899`.
- Job: `Build Android APK`, job ID `158680567393`.
- The job derived the CI development signing certificate fingerprint with `keytool` and emitted:
  `5f5910d24c0328b2ae71ab4ec4c24340fd961610`.
- The same job inspected the built APK signer using `apksigner verify --print-certs` and emitted the exact same digest:
  `5f5910d24c0328b2ae71ab4ec4c24340fd961610`.

The two independently logged values are identical. In colon-separated form, the verified fingerprint is:

`5F:59:10:D2:4C:03:28:B2:AE:71:AB:4E:C4:C2:43:40:FD:96:16:10`

This exactly matches the SHA-1 the owner reconfirmed. The current `android/google-oauth-clients.json` also contains that compact fingerprint, and the workflow's metadata/signing checks passed. Therefore:

- Owner-supplied Android SHA-1 vs CI signing key: **CONFIRMED MATCH**.
- CI signing key vs actual APK signer: **CONFIRMED MATCH**.
- Android package in app source/Gradle: `com.m5ham3ds.raven23`.
- Web OAuth client in app metadata and Dart `serverClientId`: `1021333219041-pvcdfbbia4qm8auut13usj6sf329ebb3.apps.googleusercontent.com`.
- Backend Web-client audience configuration: exact same Web client ID.

### Remaining external and device gates

This CI evidence does not query or prove that the Android OAuth client record in Google Auth Platform has the corrected package name saved. The owner said the package name will be corrected to `com.m5ham3ds.raven23`; until the owner confirms that save, the Console package field remains **OWNER ACTION PENDING**.

The last reported physical-device Google attempt still returned Credential Manager detail `[16] Account reauth failed`; no successful ID token, `POST /api/v1/auth/google`, or Laravel session has been established for that attempt. Google Android live E2E remains **OPEN**. Keep Phase66G / Backend Phase16 physical-device acceptance open, and do not open Phase67 until the required phone-to-Laravel acceptance is observed.

No OAuth client, remote Google setting, Flutter runtime, Laravel verifier, API, schema, migration, secret, or deployment setting was changed by this evidence correction. Preserve all prior transcriptions as history; this addendum records the verified correction.


## Owner confirmation — Android OAuth package correction saved — 24 December 2026

The owner explicitly confirms that the Android OAuth Client record in Google Auth Platform has now been saved with the exact package name:

`com.m5ham3ds.raven23`

This addendum supersedes the preceding **OWNER ACTION PENDING** status for the Console package field. The Android client identity values now recorded as owner-confirmed are:
- Android OAuth Client ID: `1021333219041-u4n31iqa28upngeffq8goc8r12p6i9rd.apps.googleusercontent.com`.
- Android package name saved in Console: `com.m5ham3ds.raven23` (owner-confirmed).
- Android SHA-1: `5F:59:10:D2:4C:03:28:B2:AE:71:AB:4E:C4:C2:43:40:FD:96:16:10` (matches both the CI signing key and actual APK signer in run `51360891899`).
- Web OAuth client/server audience: `1021333219041-pvcdfbbia4qm8auut13usj6sf329ebb3.apps.googleusercontent.com` (matches app source and Laravel verifier configuration).

The Console record itself has not been independently queried through a Google API; this state is based on the owner's direct confirmation. The external package correction is therefore recorded as **OWNER-CONFIRMED COMPLETE**.

This does **not** close Google physical-device E2E. The most recent reported phone result remains Credential Manager `[16] Account reauth failed`. A non-empty Google ID token, `POST /api/v1/auth/google`, and a valid Laravel session have not yet been evidenced. Keep Phase66G / Backend Phase16 physical-device acceptance **OPEN** and do not open Phase67 until that end-to-end acceptance succeeds. No app or Backend OAuth code change is required merely because the Console package field was corrected.
