# PHASE14A — Runtime configuration contract reconciliation

Date: 29 December 2026  
Repositories reviewed:
- `m5ham3ds/RAVEN23` at `3cadeac2757f9be48cd84e63cf58270b984a931c`
- `m5ham3ds/RAVEN23-BACKEND` at `7a3abf63c222a64d2ddda96a53ea44ac37093229`
- `m5ham3ds/RAVEN23-ADMIN` at `80e4b9a1fa5a9f69f83af1365bfb8d83e5c38887`

## Disposition

**PARTIALLY UNBLOCKED — contract audit completed; full configuration store and publication workflow remain unimplemented.** Backend Phase20 created a real public `GET /api/v1/config/bootstrap` endpoint for published release policy and maintenance messaging. It did not implement the full app-wide configuration document described by the Flutter DTO or the operator workflow needed to publish that document.

This supersedes the older statement that the route itself does not exist. It does not close Backend Phase14 or Flutter Phase65A.

## 1. Flutter consumer contract

The app's `BootstrapConfig` DTO and bootstrap fixture define these top-level sections:

| Section | Fields and semantics |
|---|---|
| `config_source` | The selected configuration authority; Laravel is the intended final authority. |
| `features` | `enable_stream`, `enable_download`, `enable_live_tv`, legacy `enable_ott`. Safe defaults are enabled to avoid disabling core viewing when offline. |
| `branding` | `app_logo_url`, legacy `cinemax_logo`. |
| `updates` | Forced/latest version/build, minimum build, download URL and changelog. The current backend owns this subset through ReleasePolicy. |
| `network` | `flixquest_api_instances`, `flixquest_api_url_v2`, `tmdb_api_key`, `tmdb_proxy`. API host selection remains independent and must not be provided by this document. |
| `ads` | Banner network/mode, Unity placement identifiers and test-mode policy. The legacy runtime has additional network-specific banner, playback popup and VAST configuration. |
| `banners` | Placement-specific enabled flags, placements, shape and dimensions. |
| `occasional_theme` | Schema-versioned catalog, active/default theme, selectable/effects policy and seasonal theme descriptors. |
| `runtime_settings` | Additional app runtime settings. The current backend only supplies maintenance mode/message. |

The legacy `AppRemoteConfig` mapper contains additional flat keys for Adsterra, Clickadu, ExoClick, Monetag, Unity and VAST banner/playback configuration, popup triggers/frequency, Telegram prompt, ad-block gate and related settings. The DTO also deliberately preserves unknown flat values in `runtimeSettings`; that compatibility behavior is not permission for the server to return arbitrary keys.

## 2. What Backend implements now

The reviewed `ConfigBootstrapController`:
- returns `config_source=laravel`;
- obtains Android or Android TV update fields from `ReleasePolicy`, which reads only the latest published stable release for that platform;
- returns `runtime_settings.maintenance_mode` and `maintenance_message` when the runtime-settings table exists;
- computes a deterministic SHA-256 ETag from the effective payload and supports matching/weak/ wildcard `If-None-Match` validators;
- applies public `Cache-Control: no-cache, must-revalidate` and route throttling.

The ADMIN side has a separate `admin_releases` workflow for draft/edit/publish/block/restore and Android/Android TV grace-period policy. `AdminRuntimeSettingsController` currently accepts only `maintenance_mode` and `maintenance_message` (message maximum 500 characters), records an audit event, and does not provide a generic configuration editor or a full snapshot publication operation.

## 3. Coverage matrix

| Contract area | Backend now | Disposition |
|---|---|---|
| Public route / success envelope | Implemented | Accepted by Phase20 CI |
| ETag / conditional 304 | Implemented | Accepted by Phase20 CI |
| Android / Android TV update policy | Implemented through published releases | Accepted by Phase20/ADMIN Phase28–30 CI |
| Maintenance mode/message | Implemented through ADMIN runtime settings | Accepted by current CI; live deployment not proven |
| Feature flags | Not published | Missing |
| Branding / logos | Not published | Missing |
| Scraper API instances / public network config | Not published | Missing |
| TMDB key/proxy policy | Not published | Security classification required; not exposed |
| Ad-network, banner and playback catalogs | Not published | Missing; ads remain off by safe default |
| Seasonal theme catalog | Not published | Missing |
| Full snapshot validation/versioning and operator publish/revert | Not implemented | Missing |

## 4. Client cutover risk

The Flutter `ConfigSourceController` treats an explicit `config_source=laravel` as a source selection and applies the returned `BootstrapConfig`. A cached full snapshot can be merged with sparse server values during transition. A fresh installation, however, has no old full snapshot to merge; absent sections resolve to DTO defaults. Therefore the current sparse release/maintenance response is not sufficient to declare all Firebase Remote Config behavior replaced on a fresh phone or TV installation.

Keep `MigrationFlags.config` disabled in the normal build until the complete, reviewed public snapshot and fresh-install behavior are accepted. Do not use Firebase as an implicit fallback after a completed Laravel-only cutover.

## 5. Security boundary

The bootstrap is public and must remain an explicit allowlist:
- Never serialize `.env`, Laravel configuration, admin credentials/tokens, OAuth client secrets, storage credentials or any provider-server secret.
- Keep `LARAVEL_API_URL` out of the response; it is the independently provisioned address used to fetch the bootstrap.
- Treat `tmdb_api_key` as **unclassified pending owner/security review**. Do not publish a server credential merely because the old mobile configuration had a similarly named key. Prefer a public client identifier or a server-side proxy where appropriate.
- Ads script/HTML/URL descriptors need field-specific validation, HTTPS/host rules, size bounds and safe disabled defaults. A public configuration write must not be capable of arbitrary script injection.
- Validate theme schema, palette, dates, URLs, counts and effect bounds before atomic publication.
- Preserve last-known-good snapshots on the app if a new response is invalid.

## 6. Recommended implementation approach (proposal, not yet applied)

Use the existing Laravel database and the existing MFA-protected ADMIN identity; do not add a third-party configuration provider or admin framework.

Proposed slices:
1. Versioned JSON configuration document with explicit `schema_version`, monotonic revision, immutable publish history and one atomic active revision.
2. Dedicated server permissions for configuration read/manage/publish (not ordinary user permissions); every publish/rollback is audited.
3. ADMIN editor that validates structured sections and displays a preview before publish. No public write route.
4. Public bootstrap composes the active app-config snapshot with the independently managed platform release policy and safe maintenance fields; one ETag covers the complete effective response.
5. SQLite/PostgreSQL tests for defaults, schema validation, permissions, atomic publish, rollback, ETag change/stability, no-secret serialization and concurrent read/publish.
6. Flutter phone/TV tests for fresh install, cached offline startup, 200/304 revalidation, invalid response preservation and exact parity.

This approach reuses the existing Laravel database, ADMIN membership/TOTP and audit log. It introduces no hosting, queue, storage or paid third-party dependency.

## 7. Owner decision gate

Before creating a migration or configuration write surface, the owner must approve the publication model and the public/private classification for network and ad settings. The recommended model above is presented for approval; no configuration schema, secret, production resource, release row or live setting was changed during this audit.

## 8. Evidence

- Backend: `phases/PHASE-14-RAVEN23-RUNTIME-CONFIGURATION-BOOTSTRAP-API.md`, `app/Http/Controllers/Api/ConfigBootstrapController.php`, `AdminRuntimeSettingsController.php`, `AdminReleasesController.php`, `ReleasePolicy.php`.
- Flutter: `lib/data/models/bootstrap_config.dart`, `lib/data/repositories/config_repository.dart`, `lib/presentation/config/config_source_controller.dart`, `bootstrap_view_model.dart`, `lib/services/app_remote_config.dart`, `test/support/fixtures/bootstrap_config.json`, `docs/firebase_remote_config.md`.
- ADMIN: existing release draft/publish screens and maintenance settings surface; no full app configuration editor was found in the reviewed main tree.


## 9. Owner approval and delivery boundary — 29 December 2026

The owner approved the database-backed revision store and ADMIN publishing/rollback workflow with a separate `config.publish` permission. The implementation is submitted in the Phase14B/14D source change; acceptance remains conditional on current-main CI.

The revision store keeps editable drafts separate from published immutable snapshots. Publication updates a singleton active-revision pointer in one database transaction. Restore copies a historical published payload into a new published revision and records the source revision; previous published rows are not modified. Every create/update/publish/restore operation is recorded in the existing ADMIN audit log.

The public bootstrap validator accepts only:
- `features`: stream/download/live TV/OTT booleans.
- `branding`: public HTTPS logo URL and a bounded logo identifier.
- `network`: public HTTPS scraper/API instance URLs and optional HTTPS TMDB proxy URL only.
- `ads`: bounded supported ad-network/mode and public Unity placement identifiers.
- `banners`: a bounded list of display metadata, placements and dimensions.
- `occasional_theme`: schema-v2 catalog with bounded themes/effects/colors/dates.

It rejects unknown fields, `tmdb_api_key`, `laravel_api_url`, secret/provider credentials, non-HTTPS URLs, malformed themes and unbounded dimensions. The bootstrap recomputes the ETag over the complete effective payload and keeps the existing maintenance/release sections.

The existing app reads `TMDB_API_KEY` in direct client-side TMDB requests. This is still unclassified as a public client key versus private provider secret. The new schema deliberately rejects the field; do not add a private key to the public snapshot. A separate proxy-only migration or an explicit owner-approved public-key decision is required before that field can be considered.

The main RAVEN23 Flutter consumer has not been switched to the full Laravel snapshot. Keep its migration flag disabled until cold/offline boot, cache retention, 200/304 validation and Android/Android TV contract parity are tested. No production database or live deployment has been changed.
