# RAVEN23 Backend — Provider Portability and Independent Replacement Architecture

**Date:** 3 December 2026  
**Repository:** `m5ham3ds/RAVEN23-BACKEND` — **Branch:** `main` only  
**Status:** Owner-approved architectural requirement under D-057; current candidate services are recorded separately under D-056.  
**Scope:** Backend architecture and its external runtime dependencies. This document does not authorize infrastructure changes, paid upgrades, credentials, deployment, data migration, or production cutover.

## 1. Binding architectural requirement

RAVEN23 Backend must not be permanently coupled to Render, Neon, Cloudflare, AWS, or any other external provider.

Each externally hosted capability must be replaceable **independently**:
- replace only the API hosting/runtime provider while retaining the same database and object storage;
- replace only the PostgreSQL provider while retaining the same API host and object storage;
- replace only the object-storage provider while retaining the same API host and database;
- replace any other external integration independently; or
- replace all providers together.

D-056 names Render + Neon + Cloudflare R2 as the current economic candidate for evaluation. It is not a bundled platform commitment and does not make one service dependent on another. D-057 makes independent replaceability a permanent acceptance requirement.

“Replaceable at any time” means the architecture must preserve a documented, testable exit path at all times. It does **not** promise a zero-downtime migration, free migration, or permission to change production without backup, validation, owner approval, and a controlled cutover.

## 2. Provider-neutral boundaries

| Capability | Stable Backend contract / boundary | Provider-specific detail stays outside |
|---|---|---|
| API hosting and compute | OCI/Docker image, Laravel runtime, health/readiness semantics, environment configuration | Render service, AWS compute, container host, load balancer, region and scaling settings |
| Relational database | PostgreSQL, Laravel database connection, migrations, transactions, explicit app/migration roles | Neon project/branch/endpoint, RDS or another PostgreSQL host, pooler URL and vendor console |
| Private object storage | `PrivateObjectStorage`, stable object keys, private ownership checks, byte length and SHA-256 | R2/S3/another object store endpoint, credentials, SDK adapter, ACL/policy differences |
| Cache, sessions and queues | Laravel cache/session/queue contracts, database-backed baseline, idempotent jobs and outbox semantics | Managed Redis, queue services, database service sizing and provider-specific queue APIs |
| Email and Push | Internal notification intent, `Mail`/transport boundaries, `PushNotificationTransport`, retry/idempotency rules | SMTP or email delivery service, Firebase Cloud Messaging or OneSignal transport settings and provider-native delivery options |
| Payments and entitlements | Internal subscription events, entitlement rules and immutable ledger contracts | Payment gateway, webhook signing, billing portal and provider IDs |
| Authentication and identity | Canonical Laravel user identity, issuer-specific verifier interfaces, explicit identity mapping | Google/Firebase or other identity issuer, signing-key endpoints and provider-specific admin APIs |
| Secrets and encryption | Runtime secret injection, key-version metadata, rotation and re-encryption procedures | Render/Cloudflare/AWS secret stores, KMS and deployment secret bindings |
| Logs, metrics and alerting | Structured logs, redaction, health checks, SLI/SLO definitions and exportable telemetry | Cloud monitoring products, collectors, dashboards and alert destinations |
| Container registry and delivery | OCI image digest, reproducible build, signed provenance and deployment contract | GHCR/ECR/other registry, host-specific deployment mechanism |
| DNS and edge | Stable API hostname and documented routing/TLS requirements | DNS provider, CDN, WAF, edge rules and certificates |
| Infrastructure as Code | Provider-neutral logical contracts and reproducible configuration | Isolated provider modules, provider state and resource identifiers |

## 3. Rules that prevent provider lock-in

1. Domain services, application use-cases, database migrations and public API contracts must not call provider SDKs or depend on provider resource identifiers.
2. Provider-specific SDKs and configuration belong in isolated adapters, deployment configuration or infrastructure modules. An adapter may implement a stable interface but must not leak its types into the domain.
3. The API remains the only public application entry point. Mobile clients must not receive database passwords, object-store credentials or privileged provider tokens.
4. Database access uses PostgreSQL-compatible SQL and Laravel migrations. Application credentials stay least-privileged; `DB_URL` and `DB_MIGRATION_URL` remain separate. A provider pooler is an optional connection configuration, not a domain dependency.
5. Object visibility is enforced by private storage and authorization policy, not by assuming every S3-compatible provider implements AWS ACL. File metadata and object bytes remain independently verifiable.
6. File content is validated using stored byte length and SHA-256; provider ETags are not treated as a universal SHA-256 checksum.
7. Queue, outbox, retry and idempotency behavior must be owned by Backend contracts, not by a vendor's best-effort delivery semantics.
8. Vendor-specific features may be used only behind an adapter and only when an equivalent exit/export strategy is documented and tested. A provider-only feature must never become a hidden prerequisite for core account or media behavior.
9. Provider changes must not require a mobile-app API rewrite merely because hosting, database, storage, mail, Push, payment, monitoring or DNS changes.

## 4. Independent replacement procedures

### 4.1 Replace API hosting only

Build and sign the same OCI image; provision the replacement host separately; inject the same logical environment contract; verify health/readiness, TLS, authentication, API compatibility, worker behavior, logs and resource limits. Keep the database and object-store endpoints unchanged. Change traffic only after smoke tests and an approved rollback plan.

### 4.2 Replace PostgreSQL provider only

Inventory the source schema, migration ledger, extensions, roles, sequences, constraints, indexes, row counts and relevant ledgers. Produce an encrypted, consistent backup; restore to an isolated PostgreSQL target; compare schema and data manifests; verify ownership, sequence high-water marks, application-role permissions, TLS and connection-pool behavior. Preserve the original source until the target passes acceptance and rollback is proven.

### 4.3 Replace object storage only

Inventory object keys and metadata; copy objects without changing ownership semantics; compare exact byte length and SHA-256; verify private visibility and unauthorized-access rejection; test upload, download, listing, deletion, signed URL expiry and orphan reconciliation. Keep the source objects until target integrity and application behavior are accepted.

### 4.4 Replace multiple or all providers

Run the independent procedures as separately verifiable workstreams. A combined change must not make a failed database restore, object transfer or runtime deployment impossible to isolate. Use a staged sequence, explicit dependency map, consistent snapshots/deltas, owner-scoped acceptance, a preserved rollback source and a signed go/no-go record. Do not combine a provider replacement with unrelated API contract changes.

## 5. Required portability evidence

The following evidence is required before claiming a provider integration or exit path is accepted:

- **Adapter contract tests:** identical behavior for the same contract across local fakes, S3Mock/compatible test services and any approved real provider.
- **Runtime portability:** same OCI image digest starts on more than one compatible host with configuration-only changes.
- **Database portability:** clean migrations on disposable PostgreSQL, encrypted dump/restore, migration-ledger equality, schema/constraint/index/sequence checks and representative domain invariants.
- **Object portability:** synthetic upload/copy/restore with byte-length and SHA-256 equality, private access and owner-scope tests.
- **Credential portability:** role separation, least privilege, secret rotation and proof that no provider secret is embedded in source, image, artifacts or logs.
- **Provider-exit rehearsal:** at least one complete independent replacement drill, plus a combined exit rehearsal before claiming full portability readiness.
- **Rollback evidence:** preserved source, explicit rollback owner and successful rehearsal; no source deletion before acceptance.
- **Public API stability:** API manifest and compatibility tests pass without provider-specific client behavior.

Mocks and CI prove the contract boundary only; they do not prove a real provider's permissions, quotas, network behavior, billing, availability or performance.

## 6. Current candidate stack and known constraints

D-056 currently names:
- Render for the Laravel API runtime;
- Neon for PostgreSQL;
- Cloudflare R2 for private object storage.

These are three separate replaceable choices, not a single dependency chain. For example, replacing Neon must not require replacing Render or R2, and replacing R2 must not require changing the database or hosting provider.

Known evaluation constraints remain:
- Render Free is suitable for testing, not accepted as production hosting.
- Neon Free has usage limits and automatic branch archiving; access and schema compatibility must be verified rather than assumed.
- The current S3/Flysystem visibility path uses ACL semantics that are incompatible with R2's documented S3 API subset. A provider-specific private-storage strategy is required before R2 acceptance.
- The current media download path buffers file contents in Laravel. Streaming or short-lived authorized delivery must be tested before concurrency claims.
- No evidence currently proves 1,000 concurrent users. Define and test a workload profile in isolated staging before making capacity claims.

## 7. Prohibited shortcuts

- Do not place database or object-storage credentials in the mobile client.
- Do not make a database public or remove authentication/TLS/IP controls merely to make it “available”.
- Do not run production migrations, change environment variables, create buckets, issue tokens, upgrade plans, deploy, transfer real data or cut over traffic under this architecture document alone.
- Do not assume an archived serverless database branch is deleted; verify its state and provider lifecycle behavior.
- Do not call a service permanently available where the selected plan can suspend, archive, exhaust quota or expire.
- Do not describe the Backend as portable based only on S3Mock, fake disks, synthetic DB restore or a successful build.

## 8. Related decisions and evidence

- D-056: current candidate stack for evaluation — `phases/DECISIONS.md`.
- D-057: independently replaceable providers — `phases/DECISIONS.md`.
- Stack evaluation: `phases/reports/PROVIDER-STACK-REVIEW-RENDER-NEON-R2-2026-12-02.md`.
- Neon read-only branch/schema inspection: `phases/reports/NEON-PRODUCTION-BRANCH-AND-SCHEMA-READINESS-2026-12-03.md`.
- Provider-neutral implementation and exit controls: `phases/PROVIDER-INDEPENDENT-AWS-FREE-TRIAL-EXECUTION-PLAN.md` (historical D-055 plan; its AWS-first sequence is paused by D-056).

