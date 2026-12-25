# Phase19 production ADMIN activation — 25 December 2026

## Production deployment and schema

- Render service: `RAVEN23-BACKEND`.
- Migration deploy: `dep-dcncsemc6qcc73d0fn4g`; finished `succeeded` at 2026-12-25 20:13:23 UTC.
- Render app log: `Running the explicitly enabled one-off Laravel release migrations.`, followed by `Release migrations completed successfully.`
- Neon project: `old-forest-30208548`; production branch: `br-lively-sound-ak7ixm0b`.
- Migration `2026_12_25_000028_create_admin_access_tables` recorded in batch 7.
- Tables confirmed present: `admin_memberships`, `admin_owner_registry`, `admin_login_challenges`, `admin_sessions`, `admin_audit_logs`.

## Owner bootstrap

- Existing user: `msalah564s@gmail.com`, user ID 249.
- Eligibility verified before grant: email verified, non-guest, existing canonical RAVEN23 user, Google identity already linked.
- Membership ID: 1; role: `owner`; status: `active`.
- Owner registry row `id=1` points to user 249.
- Active owner count after grant: exactly 1.
- Audit event: `admin.owner.bootstrapped`, subject membership 1, created 2026-12-25 20:16:39 UTC.
- No new user/password was created and no existing account password or Google link was changed.
- MFA is not yet enrolled: `mfa_enabled=false`, `mfa_secret=NULL`. First successful ADMIN credential proof will return the TOTP setup key; no admin session exists before code verification.

The owner was assigned through a guarded transactional production bootstrap using the same existing-account, email-verification, non-guest and unique-owner checks. The documented CLI command remains available for subsequent controlled environments.

## Migration credential cleanup

After migration, Render environment values `DB_MIGRATION_URL` and `RAVEN23_RUN_MIGRATIONS_ON_START` were set empty. Cleanup deployment `dep-dcnctgl6e07s73fj35r0` finished `live` at 2026-12-25 20:15:39 UTC. No production migration rerun is configured.

## ADMIN client repair handoff

- ADMIN CI now embeds the real Render API root rather than the old `.invalid` placeholder.
- Verified ADMIN artifact: <https://github.com/m5ham3ds/RAVEN23-ADMIN/actions/runs/51844860323/artifacts/17871716321>.
- Package: `com.m5ham3ds.raven23admin`; ABI: `arm64-v8a` only.
- Verified signer SHA-1: `3c9edb8672aaddff3d3dcb653803580fc3ba2d6a`.
- Google Cloud still requires an Android OAuth client for this exact package/SHA-1 pair. The existing Web client ID remains the backend ID-token audience.
- The primary RAVEN23 app repository was not modified.
