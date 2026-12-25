# Account-state snapshot API for search, manga and app preferences

Date: 25 December 2026  
Repository: `m5ham3ds/RAVEN23-BACKEND`  
Branch: `main`

## API

`POST /api/v1/sync/account-state` is authenticated with Sanctum and stores one bounded JSON document per user and collection: `search_history`, `manga_state`, or `account_preferences`. Each document has a monotonic revision and each write has an idempotency receipt. A write succeeds only when `base_revision` matches the current server revision. A stale device receives `conflict=true` and the current snapshot so it can merge and retry. Documents are limited to 1 MiB.

The server rejects unknown fields, credentials, signed URL query parameters, device identifiers, numeric local source IDs, and local file paths. This protects source credentials and device-only state from accidental upload.

## Export and ownership

The account export format is v4 and includes account-state documents. Both new tables cascade when the owner account is deleted.

## Important status

This commit provides the backend contract only. It does not claim Flutter integration or cross-device restore is complete. The next app phase must partition local state by authenticated owner, import existing guest/local data safely, add timestamp-aware merges, schedule upload/pull, and test two devices plus account switching before claiming completion.


## Account preference allowlist synchronization addendum

The allowlist and Feature regression now explicitly accept and round-trip `app_color_index` and `video_resolution`. These fields are safe UI preference values, not device identifiers or source credentials. The API continues to reject all unknown and sensitive fields. The matching Flutter exporter/importer stores both values in each owner's preference namespace.
