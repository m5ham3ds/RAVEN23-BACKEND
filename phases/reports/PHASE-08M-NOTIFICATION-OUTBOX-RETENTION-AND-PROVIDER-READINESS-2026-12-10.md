# Phase 08M — Notification Outbox Retention and Provider Readiness Audit

**Date:** 10 December 2026  
**Repository:** `m5ham3ds/RAVEN23-BACKEND`  
**Audited main baseline:** `099367ad85711b8990a842a943fc645b215c111c`  
**Status:** STATIC AUDIT COMPLETE — retention, fan-out limits, kill-switch semantics and real-provider delivery remain OPEN / WAITING_POLICY / WAITING_EXTERNAL.

## 1. Scope and non-goals

Reviewed the notification and runtime API path:

- `config/notifications.php`, `config/services.php`, `config/mail.php`, `config/queue.php`, `.env.example`
- `routes/console.php`, `routes/api.php`, `docker/queue-worker.sh`
- `NotificationOutboxService`, `DeliverNotificationOutboxJob`, `DispatchPendingNotificationOutbox`, `NotificationOutboxStatus`
- `LaravelNotificationOutboxTransport`, `DisabledPushNotificationTransport`, push transport contracts and the `AppServiceProvider` bindings
- `AuthController::authMailReady()`, verification and forgot-password paths
- `UserPushSubscription`, its migration, `notification_outbox` migration
- Feature and PostgreSQL integration tests, plus prior Phase08 reports and the owner decisions D-050/D-051.

This is a static readiness audit. No notification controller, endpoint, schema, migration, credential, provider setting, real sender, application repository, production database or live message was changed or used. Push and external mail remain disabled.

## 2. Controls already present and confirmed

### Outbox, retry and idempotency

- Outbox JSON payloads are encrypted with Laravel Crypt; the idempotency key is an HMAC-SHA-256 derived from the business event and `APP_KEY`, stored under a unique constraint.
- Email verification token persistence and the corresponding outbox entry share a transaction; queue publication uses `DB::afterCommit`. Password reset notifications also use the outbox path.
- `DeliverNotificationOutboxJob` implements `ShouldBeEncrypted`, claims the row under a database lock, uses a 60-second lease, a 30-second job timeout, bounded attempts/backoff and terminal failure handling.
- The relay is scheduled every minute with `withoutOverlapping(5)`. Its default batch is 100 and the command rejects values above 500. It re-dispatches stale pending work and recovers expired claims while preserving active claims.
- Queue worker defaults are database queue, `mail,push,default`, timeout 45 seconds, database retry-after 90 seconds. The shell guard rejects sync/null workers, requires timeout below retry-after, and requires the push queue when push is enabled.
- The status command reports aggregate type/status counts, pending age and expired claims without user IDs, emails, tokens or message payloads.
- Feature tests cover encrypted tokens, duplicate event replay, stable idempotency key after simulated provider acceptance/worker crash, lost queue dispatch, expired-claim recovery, active-claim exclusion, retry/dead-letter behavior and sanitized status output. PostgreSQL integration tests cover encrypted/idempotent events, after-commit dispatch, relay recovery and aggregate status.

### Push subscription protection and fail-closed defaults

- Subscription tokens use Laravel encrypted casts; token lookup uses provider-scoped HMAC hashes. Registration is idempotent and authenticated; delete is owner-scoped.
- A queued push is bound to the selected provider and subscription ID. Delivery rechecks that the subscription still exists under the same owner and provider, so a revoked subscription is not sent a later queued push.
- `RAVEN23_PUSH_ENABLED=false` and `RAVEN23_PUSH_PROVIDER=none` are the sample defaults.
- `AppServiceProvider` binds `PushNotificationTransport` to `DisabledPushNotificationTransport`; no active FCM or OneSignal sender adapter is registered. The default transport throws rather than attempting an unapproved external send.
- The outbox relay does not create new push jobs while the global switch is off.

### Mail safeguards

- `RAVEN23_AUTH_MAIL_ENABLED=false` and `MAIL_MAILER=log` are sample defaults.
- `AuthController::authMailReady()` requires the explicit mail flag and a syntactically acceptable HTTPS or `raven23://` action URL; production refuses `log` and `array` mailers.
- Verification requests and forgot-password return 503 while mail is not ready. The test suite uses fake queues and a local array mailer, not external SMTP/provider delivery.
- The outbox worker calls `Notification::sendNow`, avoiding a second hidden queue layer. The `X-RAVEN23-Idempotency-Key` header is a correlation/idempotency hint; generic SMTP is not required to deduplicate it.

## 3. Findings requiring policy or provider decisions

### E08M-01 — No notification-outbox payload retention or cleanup policy

The migration stores `encrypted_payload` as a non-null long-text field. The job moves records to `sent` or `failed` but does not redact the payload. The repository has a dispatch relay and an aggregate status command, but no notification-outbox retention/cleanup command or schedule. The only scheduled console tasks observed are the one-minute dispatch relay and optional private-media orphan cleanup.

This means encrypted verification/reset tokens and push message bodies can remain in outbox rows after delivery or terminal failure until the user account is deleted or a separate manual database action occurs. The payload is encrypted, not plaintext, but indefinite retention is still unnecessary exposure and creates unbounded table/index growth.

**Required decision:** define separate retention for sent, failed and pending records, including whether failed records may be manually replayed. Preserve the idempotency key/status audit trail while securely redacting payloads after the approved window. Do not invent a number of days before the owner defines the operational and privacy requirement.

**Acceptance after approval:** tests for expiry boundary, sent/failed redaction, pending protection, manual replay cutoff, account deletion cascade and bounded cleanup batches on SQLite/PostgreSQL.

### E08M-02 — Push fan-out is unbounded per user

`NotificationOutboxService::queuePush()` loads every subscription for the owner/provider with an unbounded `get(['id'])`, then creates an outbox record and queue job per selected subscription. The subscription table has provider/token uniqueness and a user/provider lookup index, but no maximum active subscriptions per user/provider. Registration is rate-limited; it does not impose a lifetime or account-level cap. `last_seen_at` exists, but no stale-subscription expiry/cleanup rule was found.

A user with many accumulated subscriptions can therefore cause one business event to fan out into a large number of outbox records/jobs and an in-memory collection. The audit did not measure production load or establish an exploit; this is an unbounded resource-use path.

**Required decision:** set a maximum active subscription count per owner/provider, define stale-device expiry using `last_seen_at`, and bound fan-out/query batches. Confirm whether registration of a new subscription should retire the oldest inactive subscription or reject at the limit.

**Acceptance after approval:** boundary tests at limit and limit+1, concurrent registration tests, bounded fan-out tests, stale-subscription expiry tests and SQLite/PostgreSQL parity.

### E08M-03 — Push kill-switch semantics for already queued jobs are not proven

The relay pauses new push dispatch while `RAVEN23_PUSH_ENABLED=false`, and the transport throws when a push job runs while the switch is off. The job catches that exception, returns the outbox row to pending with backoff and rethrows; terminal queue failure can then move the row to `failed`. Existing tests verify one execution leaves the row pending and separately verify that the relay does not re-dispatch while disabled. They do not run an already-enqueued job through all retry/dead-letter attempts while the switch remains off or is toggled back on.

The code therefore fails closed (it does not send while disabled), but it does not yet prove that a temporary kill switch pauses already queued work instead of eventually dead-lettering it.

**Required decision:** clarify whether the global switch is (a) a permanent cancel/terminal-fail control or (b) a pause that preserves queued work without consuming retry attempts. If pause is intended, implement a distinct non-retryable release/defer outcome and test off → queue → off → worker → on → successful delivery with the same idempotency key.

### E08M-04 — Provider flags do not establish a usable Push sender

The only default `PushNotificationTransport` binding is the disabled implementation. Setting `RAVEN23_PUSH_ENABLED=true` and choosing `fcm` or `onesignal` is therefore not sufficient to deliver a message; without an approved and registered adapter, the job fails closed and can ultimately dead-letter. The feature tests use fakes and synthetic tokens; they do not prove provider acceptance or delivery to Android/TV.

**Disposition:** keep the flag false and provider `none`. D-050/D-051 defer provider selection and credentials. Only after provider approval should an adapter, provider-native idempotency, retry classification, invalid-token handling and staged device-delivery tests be added.

### E08M-05 — Mail readiness is configuration-level, not provider-health verification

The readiness method validates the explicit feature flag, action URL scheme/host syntax and rejects production log/array mailers. It does not prove SMTP credentials, DNS/domain verification, provider reachability, sender reputation or acceptance by a real provider. The test suite proves local rendering and array-mailer delivery only.

A syntactically valid action URL can still point to an unintended domain if deployment configuration is wrong; current checks do not establish domain ownership or an approved host allowlist.

**Disposition:** keep external mail disabled until an owner-approved provider and action-link domain are configured and verified in isolated staging. Add an approved-host/domain policy and a provider health/delivery probe before enabling verification/reset flows. No credentials or live email were used in this audit.

### E08M-06 — Exactly-once external delivery is not established

The crash/replay tests prove the same idempotency key is retained across retries. The transport adds an `X-RAVEN23-Idempotency-Key` header to mail; generic SMTP does not guarantee deduplication from that header. Thus the backend queue/outbox is retry-safe and provider-neutral, but external delivery remains at-least-once unless a selected provider's native idempotency primitive is used and verified.

### E08M-07 — Operational status is available, but alerting is not evidenced

`notifications:outbox-status` is a safe aggregate command. No alert/monitoring rule was found for oldest due-pending age, expired claims, failed count, queue lag or sustained dispatch failures. A periodic operator command is not equivalent to an alerting/SLI path.

**Disposition:** add provider-neutral metrics and alert thresholds in the operations phase; actual telemetry destination remains subject to D-050/D-051.

## 4. Phase08M disposition

| Area | Result |
|---|---|
| Encrypted transactional outbox, idempotency and retry/dead-letter | Existing code/tests confirmed; no change required by this audit |
| Push registration owner checks and encrypted tokens | Existing code/tests confirmed |
| Push sender/provider readiness | WAITING_EXTERNAL / DEFERRED_BY_OWNER |
| Mail provider readiness and native idempotency | WAITING_EXTERNAL / DEFERRED_BY_OWNER |
| Outbox retention and replay policy | WAITING_POLICY |
| Push subscription cap, stale expiry and fan-out bound | WAITING_POLICY |
| Already-queued push kill-switch semantics | WAITING_POLICY |
| Queue health alerting | Deferred to Section G operations |

**Phase08M static readiness audit: COMPLETE. Phase08 remains IN_PROGRESS.** No API, route, controller, migration, schema, sender adapter, secret or production setting was changed. Continue backend-neutral work only; do not enable mail or push before explicit approval. Bootstrap/Announcements endpoints remain outside this audit until their API/source-of-truth contracts are approved.


## 5. E2 implementation disposition — 15 December 2026

The policy decisions and provider-neutral implementation now supersede the E1 “WAITING_POLICY” rows:

- Sent payload redaction: 7 days; failed payload redaction: 30 days; audit metadata/idempotency are retained; pending/processing work is not pruned.
- Manual replay: failed + not redacted + within 30 days only.
- Push cap: 10 active subscriptions per account/provider; stale after 90 days; null last_seen_at legacy rows are preserved conservatively.
- Push global switch means pause for queued/processing work, preserving attempts and idempotency across re-enable.
- Implementation, SQLite Feature and PostgreSQL Integration tests were accepted on `d6b8a466803631e84e024062326fdf3214188448`; Docker #841 / Security #587 / Authentication #463 / Pint #585 all SUCCESS on that SHA.
- External FCM/OneSignal and Mail senders, provider-native idempotency, real-device/provider staging, credentials and monitoring destinations remain WAITING_EXTERNAL / DEFERRED_BY_OWNER. Flags remain disabled; no external delivery occurred.
