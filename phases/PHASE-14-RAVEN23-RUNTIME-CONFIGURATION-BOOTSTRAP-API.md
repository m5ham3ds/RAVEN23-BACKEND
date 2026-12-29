# PHASE 14 — RAVEN23 Runtime Configuration Bootstrap API

**Status:** PROPOSED / ENTRY BLOCKED — design and contract specification only; no runtime implementation is present.  
**Audit date:** 2026-12-06  
**Backend baseline:** `main` @ `8c7e32bc2cfd727c3f0b03565271300538d10f56`  
**Flutter consumer:** `m5ham3ds/RAVEN23` — `ConfigRepository`, `BootstrapViewModel`, and Phase65A.

## 1. Why this phase is required

The Flutter application already contains a Laravel-side configuration client:
- `lib/data/repositories/config_repository.dart` requests `GET config/bootstrap`, persists the response and ETag, and restores a cached snapshot offline.
- `lib/data/models/bootstrap_config.dart` defines the app's current DTO sections.
- `lib/presentation/config/bootstrap_view_model.dart` maps a received snapshot into the shared phone/TV `AppDependencyProvider`.

This client code does **not** establish that the Backend endpoint exists. A fresh read-only inspection of this Backend baseline confirms:
- `routes/api.php` does not register `GET /api/v1/config/bootstrap`.
- There is no ConfigController, runtime-configuration model, migration, persisted configuration repository, or configuration management surface in the inspected tree.
- `phases/API_CONTRACT_INVENTORY.md` lists `GET config/bootstrap` with ETag as not implemented.
- `phases/FEATURE_MATRIX.md` marks configuration bootstrap as client-only / Backend missing.
- `composer.json` does not include Filament or another admin-panel package. No management UI may be assumed.

This is the concrete blocker for RAVEN23 Flutter PHASE65A. Rewiring the Flutter startup to call the current Laravel API would issue a request to a nonexistent route and silently fall back to local preferences. Treating that as a successful Firebase removal would leave the app without its remote configuration capability.

## 2. Owner direction and architectural constraints

The application owner's current direction is:
- Laravel is the only application runtime-configuration source.
- Firebase Remote Config is not a supported fallback or alternative source.
- The app's Laravel API base URL remains independently provisioned through `LARAVEL_API_URL`; the bootstrap response must not be used to discover or replace the host serving that response.
- The API and stored settings must be provider-neutral. No hosting, database, cache, queue, storage, analytics, messaging, or payment provider is selected by this phase.
- Existing mobile and Android TV behavior must remain equivalent.
- Public bootstrap values are public by definition and must never contain private credentials or server secrets.

This phase does not authorize enabling FCM/OneSignal, adding ads/announcement delivery APIs, enabling purchases/top-ups, changing subscriptions, or performing any production deployment or database migration.

## 3. Proposed public contract

**Proposed route:** `GET /api/v1/config/bootstrap`  
**Authentication:** public read-only; no bearer token required.  
**Response envelope:** the existing client contract, `success: true` and `data: {...}`.  
**Validation:** support `If-None-Match` and return `304 Not Modified` when the current ETag matches.

The response schema must be mapped exactly against the Flutter DTO and its existing fixture before a route is added:

| Section | Required contents |
|---|---|
| `config_source` | Always `laravel` while this endpoint exists; no Firebase-vs-Laravel selector. The client may retain the optional field during compatibility cleanup. |
| `features` | Streaming, download, Live TV and related user-visible feature switches. |
| `branding` | App logo and approved legacy branding aliases. |
| `updates` | Latest version/build, minimum build, forced-update flag, ABI download URLs and changelog. |
| `network` | Scraper/source catalog instances and URLs, public TMDB key/proxy values, and other explicitly public networking configuration. This must not contain `LARAVEL_API_URL`. |
| `ads` | Public ad-network choice, placement configuration and safe display settings already understood by the Flutter mapper. This is configuration only; it does not implement the separate ads catalog/impression/click API. |
| `banners` | Validated banner descriptors and placement metadata. |
| `occasional_theme` | The existing schema-versioned seasonal theme catalog and effects. |
| `runtime_settings` | Only the whitelisted, public scalar/JSON values consumed by the current app mapper. |

The exact key inventory is taken from `m5ham3ds/RAVEN23/lib/services/app_remote_config.dart`, `docs/firebase_remote_config.md`, `lib/data/models/bootstrap_config.dart`, `test/support/fixtures/bootstrap_config.json`, and the existing CI contract tests. Unknown keys, malformed JSON, unbounded arrays, invalid URLs, or invalid theme descriptors must not be reflected as trusted runtime values.

## 4. Configuration storage and operator publication are unresolved design inputs

The Backend currently has no persistent app-runtime-settings subsystem and no admin panel. The phase must explicitly decide how an authorized operator publishes a new public configuration snapshot.

Candidate approaches to evaluate (not yet selected):
1. **Versioned database document + controlled operator command/workflow.** A JSON document stored under a stable schema/revision, exposed only through a read-only public API. An authenticated server-side command or protected release workflow publishes a validated replacement.
2. **GitOps/config-as-code.** A reviewed, versioned JSON artifact in the repository is validated in CI and published with the application release. This is simple and auditable, but changes are deployment-coupled rather than independently editable at runtime.
3. **Dedicated administration UI.** Requires an explicit admin identity/authorization model and a maintained admin framework. No Filament dependency or admin roles exist in this Backend today; do not silently add a third-party panel or expose a public write endpoint.

No candidate is authorized merely by being listed. The owner must select the publication workflow before storage migrations or write surfaces are implemented. The public read contract should be independent of that choice.

## 5. Security and consistency requirements

- The public response is an allowlist, not a dump of Laravel `config()`, `.env`, database rows, secrets, or provider credentials.
- Never expose signing keys, private TMDB tokens, OneSignal REST credentials, FCM credentials, OAuth client secrets, database credentials, or server-only provider keys.
- Treat banner target URLs, image URLs, theme URLs and download URLs as untrusted operator input; require the scheme/host rules already enforced by the Flutter client and any stronger server policy.
- Normalize the payload deterministically before hashing; the ETag must change whenever any effective public setting changes and remain stable when the semantic payload is unchanged.
- A 304 response must preserve the exact previously validated payload; do not update the ETag independently from the payload it identifies.
- Publish complete snapshots atomically. Never serve a partially edited theme catalog or mixture of two revisions.
- Ship safe defaults that preserve core playback/download/Live TV behavior. Remote ads must remain off unless valid public placement configuration is explicitly published.
- Config fetch failures must not clear the last known good client cache; malformed payloads must not overwrite it.
- Apply reasonable public endpoint throttling and response-size limits. No user identity or bearer scope is needed for this public app-wide configuration.

## 6. Required implementation slices

| Slice | Work | Exit criteria |
|---|---|---|
| 14A — Contract and owner decision | Map every consumed config key to the Flutter DTO; identify public vs private values; select an operator publication mechanism; freeze versioning and default policy. | Reviewed key matrix, chosen publishing mechanism, API contract and redaction policy. |
| 14B — Provider-neutral configuration storage | Implement validation and an atomic snapshot/revision store behind a Laravel-owned interface. Do not leak database-specific details into the domain API. | SQLite and PostgreSQL tests cover create/read/replace, malformed input, atomic publish and rollback. |
| 14C — Public bootstrap + ETag | Implement `GET /api/v1/config/bootstrap`, response envelope, deterministic ETag, conditional 304 and public-cache policy. Add the route and `contracts/api-v1.json` entry together. | API contract test, feature tests, 200/304 tests, unauthenticated behavior, no-secret response assertions. |
| 14D — Operator publish workflow and Flutter contract | Implement the selected, protected publication workflow; validate its output against the Flutter DTO fixture and exercise offline client cache behavior. | Publication authorization tests, schema compatibility tests and Flutter integration contract pass. |

Do not close Phase14 until the Flutter Android/TV configuration consumer has been switched to Laravel-only and verified with the same accepted payload, including cold offline boot and subsequent ETag revalidation.

## 7. Explicit non-goals and dependencies

- The separate `GET ads`, impression/click, active announcement and push-message APIs remain separately tracked missing capabilities; this phase must not mark those endpoints implemented.
- Billing plans, entitlements and wallet read routes have their own existing coverage; client top-up/payment expectations are not part of this contract.
- FCM and OneSignal sender/provider activation remain disabled/deferred under existing Backend decisions.
- No Firebase connection, Firebase project access, remote secret reads, production DB access, production migration, deploy, DNS change, external provider integration or cutover is part of Phase14.
- The Flutter owner-rekey/Firebase exchange work remains under Phase12A and is not solved by runtime config.

## 8. Current disposition

**Phase14 is proposed and entry-blocked at 14A.** The route absence is a verified repository finding, not a CI failure. Do not implement a guessed settings schema, add Filament, or publish a static placeholder merely to satisfy the Flutter client's URL. First settle the operator publication mechanism and the exact public key inventory; then implement the contract and its tests.


## Reconciliation after Backend Phase20 — 29 December 2026

The older baseline findings above recorded a missing route at the time of that audit. Backend Phase20 has since implemented public `GET /api/v1/config/bootstrap`, deterministic ETag/304, published Android/Android TV release policy and the maintenance-mode/message allowlist. This is a **partial implementation**, not full Phase14 acceptance: features, branding, scraper/network values, ads, banners, seasonal themes, a versioned complete snapshot and a general operator publication workflow remain absent. See [PHASE14A contract reconciliation](reports/PHASE14A-CONFIGURATION-CONTRACT-RECONCILIATION-2026-12-29.md).

**Current disposition:** 14C is partially implemented for release/maintenance only. Full 14A/14B/14D and Flutter 65A remain open. The proposed low-cost path is a database-backed versioned snapshot managed through existing MFA-protected ADMIN permissions, but this is a proposal pending owner approval. Do not enable full Laravel-only config selection or expose additional network/ad values until the public-field classification and publication model are approved.


## Owner approval and implementation update — 29 December 2026

The owner approved the existing-database, versioned-snapshot design, an MFA-protected ADMIN publication workflow, immutable published history, atomic activation/restore and a dedicated `config.publish` permission separate from maintenance `config.write`.

The implementation now adds the provider-neutral revision store, schema validator, ADMIN draft/publish/restore endpoints, a strict public allowlist and bootstrap composition. Published revisions are immutable; restore creates a new revision rather than rewriting history. SQLite and PostgreSQL CI plus ADMIN client CI are required before acceptance.

Public sections are limited to features, branding, public scraper/network URLs, constrained ad display settings, banner display metadata and validated seasonal themes. `tmdb_api_key`, `laravel_api_url`, provider credentials and unknown keys remain rejected. In particular, the existing app uses its TMDB key for direct client requests; no private TMDB server credential is published by this phase.

The Flutter migration flag remains disabled until the mobile/TV consumer has passed fresh-install, cache/offline, 200/304 and schema-parity tests. No production database migration, Render deploy, active config publication or production setting change is part of this source/CI phase.

## CI acceptance — 30 December 2026

**Backend phase accepted on source and disposable-CI evidence.** Final validated main commit: `895e1f593bcc6b1230eb9edbb1a1bcbe2e302991`.

- Pint: success, run [52622719891](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/52622719891).
- Authentication regression: success, run [52622719892](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/52622719892).
- Security scans: success, run [52622719876](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/52622719876).
- Docker validation and trusted evidence signing: success, run [52622719819](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/52622719819).
- Production image SQLite suite: 304 passed, 3,175 assertions. S3Mock integration: 2 passed, 13 assertions. Restricted-role PostgreSQL suite: 45 passed, 773 assertions; two optional integration cases were skipped.
- PostgreSQL 18 Neon-shaped synthetic legacy rehearsal: 40 current migrations applied (32 pending against the synthetic historical ledger), one historical orphan ledger row preserved; app-config revision/state tables verified and the second migrate pass remained idempotent.
- Encrypted backup/restore and full disposable-schema/data restore both passed. The full restore matched migration ledger, table inventory, definitions, sequence state, row counts and table content fingerprints.
- Runtime smoke test passed as non-root; liveness remained independent of database availability; restricted app-role privileges were confirmed.
- Isolated rollback rehearsal passed: candidate and rollback liveness passed and traffic switched to the prior known-good image. Trusted SLSA provenance and CycloneDX SBOM signing completed successfully.

CI artifacts for this commit: release bundle `18186859410` (569,585,841 bytes), release inputs `18186604019` (566,069,507 bytes), synthetic restore evidence `18188915895` (1,915 bytes).

**Acceptance boundary:** this accepts the Backend source, schema migration rehearsal, API contract tests and release evidence only. ADMIN publisher source is separately green in ADMIN run [52619835823](https://github.com/m5ham3ds/RAVEN23-ADMIN/actions/runs/52619835823). The RAVEN23 Android APK and focused ABI/offline suite are still running; do not accept the end-to-end mobile rollout or enable the app's Laravel-config migration flag until those pass. No Render deployment, production database migration, active config publication or production setting change was performed.
