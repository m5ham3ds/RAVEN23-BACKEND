# الحالة التنفيذية الموحدة — RAVEN23 Backend

**آخر تحديث:** 1 يناير 2027

## Current-main reconciliation — ADMIN Billing & Finance Phase36 (accepted)

**Current Backend main:** `1a34742360bb04821ff103e2a3a027a8553867a8`.

Phase36 adds authenticated, read-only administrative finance endpoints consumed by RAVEN23-ADMIN:

- Five `GET /api/v1/admin/billing/*` endpoints: overview, wallets, wallet transactions, Plus entitlements and append-only subscription-event history.
- Every route requires the dedicated `billing.read` capability. `dashboard.read` alone is denied; ordinary user Sanctum tokens do not authenticate as ADMIN.
- Financial amounts remain integer cents and are aggregated by currency, never summed across currencies. Lists are bounded and paginated; responses set `Cache-Control: no-store`.
- Idempotency keys, payload hashes and event hashes are not projected to the ADMIN client.
- Purchases remain disabled under Phase09/D-050/D-051. Top-ups, payment settlement, coupons and automatic renewal are explicitly reported unavailable. No balance-write, refund, settlement, webhook or ledger-delete route was added.

### Phase36 CI acceptance on the same Backend SHA

- [Docker Validation #1114](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/53169182009) — SUCCESS. SQLite suite: 188 passed / 2,070 assertions; PostgreSQL: 45 passed / 773 assertions (2 optional skips). All four `AdminBillingOperationsTest` cases passed. PostgreSQL 18 migration rehearsal, encrypted/full-schema synthetic restore, non-root readiness/PHP asset block, isolated rollback traffic switch, SHA-bound provenance/SBOM and trusted-main signed release manifest all passed.
- [Authentication Regression #736](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/53169182016) — SUCCESS.
- [Pint #858](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/53169182057) — SUCCESS.
- [Security Scan #860](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/53169182048) — SUCCESS.

### Root causes fixed during Phase36 CI

- Quoted the reserved SQL alias `transaction` inside raw aggregate/reference expressions, resolving the SQLite/PostgreSQL HTTP 500s.
- Corrected the test's entitlement revision from 4 to 5 because applying the subscription-ledger event advances the materialized projection revision.
- Earlier Pint/Security/Docker failures were on intermediate commits; final four workflows passed on the exact accepted SHA.

This is source/CI acceptance only. No Render deployment, production Neon migration, live balance operation, secret update or production resource mutation was performed.

Specification and evidence: `phases/PHASE-36-ADMIN-BILLING-READ-API-2027-01-01.md` and `phases/reports/PHASE-36-ADMIN-BILLING-READ-API-ACCEPTANCE-2027-01-01.md`.

---

## Current-main reconciliation — Phase37 Playback Diagnostics (IN_PROGRESS — audit/design only)

**Backend documentation head at Phase37 opening:** `65af0bf54a1ffcac7039362c3c154bcd5cd9871c`.  
**Phase36 accepted implementation SHA:** `1a34742360bb04821ff103e2a3a027a8553867a8`.

The player currently emits sampled `stream_playback_report` and survey events to Mixpanel. The Backend does not currently ingest them; there is no player-diagnostics data model, authenticated ingest route, retention/purge policy, or aggregate ADMIN read endpoint. Existing queue-worker telemetry is not player telemetry.

The Backend must not mirror legacy Mixpanel records. Phase37 starts by defining a new, opt-in, allow-listed first-party contract. The proposed consent preference is explicit, separate from Mixpanel, OFF by default and revocable. The proposed Admin permission is `support.playback.read`; it is not implemented yet. Admin responses must contain aggregates only, with small cohorts suppressed. No raw stream/subtitle URLs, content/channel IDs, account/device IDs, session tokens, credentials, stack traces or free-form feedback text.

Phase36 remains accepted on its implementation SHA. The documentation-only current-main CI revalidation for Phase36 was running at Phase37 opening; it does not change the accepted implementation tuple:
- Docker #1114 / Auth #736 / Pint #858 / Security #860 — all SUCCESS on `1a347423`.
- Documentation-head Docker #1115 and Security #861 — pending at this report snapshot.

See `PHASE-37-PLAYBACK-DIAGNOSTICS-INGEST-AND-ADMIN-AGGREGATES-2027-01-01.md` and `reports/PHASE-37-PLAYBACK-DIAGNOSTICS-BACKEND-INITIAL-AUDIT-2027-01-01.md`.

---

## Historical current-main reconciliation — ADMIN System Health Phase35

**Current Backend main:** `496a00f62105bfe18784602584495f402b7b3ea7`

This current-main addendum supersedes earlier dated status statements below when those statements describe an older source head or older CI state. The older phase decisions, deployment boundaries and production snapshots remain historical evidence.

- Added protected `GET /api/v1/admin/system-health` under the separate `system.health.read` capability.
- Current measured checks: admin API request, database readiness, required schema, temporary cache write/read probe, queue depth/stale pending/failed-job counts where supported, notification outbox status counts, and FCM configuration readiness.
- Queue worker, scheduler and external third-party service health are explicitly `unmeasured` until a heartbeat or bounded server-side probe contract exists. The synchronous queue driver reports a separate worker `not_applicable` state.
- Push reports `disabled` when the safe server setting is disabled, `healthy` only when enabled and configuration-ready, and `degraded` when enabled but incomplete. Secret values, tokens and private-key material are not returned.
- Overall status precedence is `critical`, then `degraded`, then `unmeasured`, then `healthy`; the dashboard therefore does not call the complete system healthy while operational areas remain unmeasured.
- Dedicated feature tests verify the reported check states and prove `dashboard.read` alone is denied while `system.health.read` succeeds.
- Permission delegation now includes `system.health.read` and the accepted permission-count limit is updated accordingly.

### Phase35 CI acceptance on the same Backend SHA

- [Docker Validation #1108](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/53164362353) — SUCCESS; includes SQLite feature tests, PostgreSQL integration tests, Neon PostgreSQL 18 migration rehearsal, backup/restore, rollback rehearsal, release-image provenance/SBOM and trusted release-evidence signing.
- [Authentication Regression #730](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/53164362369) — SUCCESS.
- [Pint #852](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/53164362370) — SUCCESS.
- [Security Scan #854](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/53164362325) — SUCCESS.

This is source and automated-CI acceptance. It does not claim the updated Backend is deployed to Render, a live production database was changed, or external services/workers/scheduler have verified heartbeats. No production resource, record, secret or deployment setting was modified in Phase35.

**Phase 20 (ADMIN release → RAVEN23 bootstrap and server update enforcement):** source implementation committed on `main`; CI and live deployment validation pending. Added a public, ETag-backed bootstrap route consuming the latest published stable Android/Android TV release; configurable 0–2160-hour grace period; delayed mandatory-update calculation; and HTTP 426 enforcement for stale builds on non-bootstrap app API routes. The bootstrap route remains reachable so an old client can learn its update URL. This source change does not by itself deploy to Render.
**الفرع الدائم الوحيد:** `main`
**Latest account-actions source SHA:** `071a68a70bd8ccd7b98c79ba79fa489ace88c84d`. The Render production service remains live on `cb916bffc16e830eb2f4ab279ed9c3c6f0b98ef8` (deploy `dep-dcmlmep42hec73f11m7g`, 24 December); the new fail-closed email-change guard is not deployed. Render Auto Deploy remains intentionally disabled.
**Production auth repair:** Neon ledger 31 rows (30/30 current migrations plus one preserved historical row); 42 public tables. Accounts 96, Sanctum tokens 18, sessions 112; profiles and preferences backfilled 96/96. Owner confirmed email/password login succeeds on the physical Android device on 22 December. Google Android OAuth remains WAITING_EXTERNAL; the request did not reach `POST /api/v1/auth/google` in the inspected window. See `phases/reports/PRODUCTION-AUTH-MIGRATION-AND-DEPLOY-2026-12-22.md`.
**Latest release evidence:** Render Docker build and live deploy succeeded on `6ea80bd`; Laravel ran all 22 pending migrations successfully before FrankenPHP startup. Docker #904, Security #650, Authentication #526 and Pint #648 all SUCCESS on `9c1cec8`. The earlier Docker #900 rollback-context test failure was fixed by overlaying the current entrypoint, then isolated rollback passed in #904.
**Account-action regression on `071a68a`:** Authentication Regression #51640721050 SUCCESS — SQLite 33 passed/306 assertions; PostgreSQL 5 passed/140 assertions. The new password-change test confirms current-password validation, token revocation for every device and re-login with the new password. The new email-change test proves the operation fails closed with 503 and preserves the old address/recovery token while mail is disabled. Pint #51640721108, Security #51640721048 and Docker #51640721085 all SUCCESS; Docker included 188 Feature tests/2,070 assertions and an isolated non-root rollback rehearsal with traffic switched to the rollback target. **Security:** Gitleaks passed and Trivy reported zero vulnerabilities in the Debian 13.8, FrankenPHP Go binary and Composer vendor targets. **Pint:** workflow succeeded; the final head commit changed no PHP files, so its changed-file Pint step correctly reported no files to validate.
**Latest build security correction:** FrankenPHP was rebuilt with `golang.org/x/net v0.65.0`; Docker verified the resulting Go build metadata. The build also validates Go metadata whitespace and removes capabilities only when present.
**Account recovery regression:** the query-preserving, plus-address-safe action-link test passed on Docker #876, including `source=mobile`, retained base query parameters and `queue+recovery@example.test`. This proves link construction/encoding and local tests, not external email delivery.
**Latest API contract SHA:** `63de2a07e94c907905bb7e341884f6bca6170876` — additive RecentlyWatched v2 bounded-pull contract, materialized snapshot/checkpoint migration, signed cursor continuation, final-page ACK gate and bounded snapshot cleanup. At 17 Dec this snapshot predated the owner's 21 Dec D-061 reopening of the Android application repository; see Phase16 and D-061.
**نطاق CI:** `main` فقط؛ Phase10B branch protection/required checks ما زالت مفتوحة كحوكمة مستقبلية. الترحيل والنشر الإنتاجيان الموثقان هنا نُفذا بتفويض مباشر من المالك، مع فصل دور التطبيق عن دور الترحيل.


**نطاق CI:** `main` فقط؛ GitHub branch listing يعيد main وحده، ولا توجد PRs مفتوحة. Phase10B branch protection/required checks مؤجلة بقرار المالك لما بعد خطة Backend.

## خطة الإغلاق الحالية — 9 ديسمبر 2026

- الخطة التفصيلية: `phases/PRELAUNCH-REMEDIATION-PLAN.md`.
- تقرير التدقيق وتصنيف العوائق: `phases/reports/PRELAUNCH-BACKEND-READINESS-AND-PRIORITY-PLAN-2026-12-09.md`.
- الأقسام A–H تفصل P0/P1/P2 وبوابات النشر. التنفيذ يبدأ بالقسم A للملفات الخاصة والـstreaming.
- تحديث تاريخي لخطة 9 ديسمبر: شرط عدم إجراء migration إنتاجية تم تجاوزه بتفويض المالك في 22 ديسمبر؛ التنفيذ ونتائجه موثقان في تقرير الإنتاج بتاريخ 22 ديسمبر.

## 1. ملخص المراحل

| المرحلة | الحالة | ما يثبتها / ما بقي |
|---|---|---|
| 00 — جرد خط الأساس | COMPLETE | جرد المصدر والعقود والتقارير محفوظ. |
| 01 — مشروع Laravel قابل لإعادة البناء | COMPLETE | Laravel 13 وComposer lock وبناء Docker قابل للتكرار. |
| 02 — runtime محمول | COMPLETE | FrankenPHP/Caddy وnon-root وliveness/readiness وPHP asset blocking. |
| 03 — الأمن والرصد | COMPLETE على مستوى الكود وCI | Gitleaks/Trivy وlog redaction وTLS guard وleast-privilege؛ إعدادات المزود والنسخ الاحتياطي قبل الإنتاج. |
| 04 — المصادقة والحسابات والأجهزة | PARTIAL — account-action code/CI hardening accepted; external mail remains WAITING_EXTERNAL | على SHA `071a68a`: Authentication #51640721050 وPint #51640721108 وSecurity #51640721048 وDocker #51640721085 جميعها SUCCESS. تغيير كلمة المرور مغطى باختبار SQLite، والتحقق من تغيير البريد أصبح fail-closed/transactional عند تعذر تهيئة البريد. استعادة كلمة المرور والـemail verification الفعليان لا يرسلان في Render لأن mail provider/action URL/worker/scheduler غير مهيأة؛ تبقى Firebase exchange وGoogle Android الحقيقي والبريد الخارجي مؤجلة وفق D-050/D-051. لا Deploy جديد ولا تفعيل مزود. |
| 05 — أساس بيانات المستخدم | COMPLETE | profile/preferences/devices وAPI/export واختبارات SQLite/PostgreSQL. |
| 06 — المكتبة وسجل المشاهدة والقوائم | COMPLETE | Docker #397: 81 Feature/824 assertions و9 PostgreSQL/219 assertions؛ Auth #19: 20 SQLite/151 assertions و4 PostgreSQL/99 assertions؛ Security #143 ناجح. |
| 07 — المزامنة بين الأجهزة والعمل دون اتصال | COMPLETE | Flutter Android CI على `d9418ea`: 496 Flutter tests و25 Android ABI/offline tests؛ Backend Docker على `1d354f7`: 8 عمال PostgreSQL مستقلين، timestamp=5000 هو الفائز، daily aggregate متسق، وقياسات request/response/latency/conflict موثقة في تقرير الإغلاق. جميع بوابات Backend الأربع وAndroid CI ناجحة. |
| 08 — التخزين والإشعارات والمهام | IN_PROGRESS — E2 notification retention, Push cap/stale expiry and pause/replay semantics are implemented and CI-accepted on `d6b8a466`. | real S3/mail/Push provider staging، provider-native idempotency، Bootstrap/Announcements and external delivery remain deferred; mail/Push stay disabled by default. |
| 09 — الاشتراكات والصلاحيات | IN_PROGRESS (09A–09F COMPLETE برمجيًا وCI) | قرارات الخطط/الأسعار/الشروط ومزود الدفع مؤجلة إلى ما بعد تطوير Backend؛ لا مشتريات مفعلة. |
| 10 — الجودة والإصدارات | IN_PROGRESS (10A/10C/10D/10E/10F/10G COMPLETE؛ 10B DEFERRED_BY_OWNER) | تم تأجيل إعداد حماية `main` وrequired checks يدوياً إلى ما بعد اكتمال خطة تطوير Backend؛ لا يوقف التأجيل تطوير الميزات، لكنه يبقى شرطاً قبل Phase11B2 والنشر. |
| 11 — البنية التحتية المحمولة والنشر | IN_PROGRESS / PAUSED عند بوابات الموارد والتكامل الخارجي. D-056 يجعل Render + Neon + Cloudflare R2 التصميم الاقتصادي المرشح الحالي؛ D-057 يفرض قابلية استبدال كل مزود منفرداً أو جميعها معاً. أدلة Stage1/Stage2 المحايدة تبقى صالحة كاختبارات أساس، أما AWS-first Stage3–Stage9 فمتوقفة كمسار حالي ولا تبدأ دون إعادة تحديد نطاق وموافقة. | لا provisioning أو أسرار أو upgrade أو deploy أو cutover. لا يزال 10B مطلوباً قبل أي staging؛ 11B2 و11D–11F تبقى gated. Phase11 لا تُعلن COMPLETE قبل قبول adapters الحقيقية واختبارات الخروج. |
| 12 — نقل البيانات والتحويل الإنتاجي | IN_PROGRESS — D1 معتمد؛ D2 cursor guards وD3 retention/ACK tests وD4 RecentlyWatched bounded-pull أصبحت CI-ACCEPTED. D4 قُبل على `63de2a07e94c907905bb7e341884f6bca6170876` مع PostgreSQL 18 rehearsal وrollback/signing. | Phase12A ما زالت مفتوحة: D5 global device barrier/aggregate manifest/delta وclient owner re-key/Firebase exchange acceptance محجوبة بقرار D-054 أو قرارات الهوية؛ 12B/12C و13B WAITING_EXTERNAL/OWNER_APPROVAL. لا live migration أو deployment. |
| 13 — تشغيل الإنتاج والتعافي | IN_PROGRESS — 13A baseline; G1–G5 provider-neutral queue telemetry accepted, including P50/P95/P99 G3 metrics on `1767f10`; G4 static readiness audit and workload-profile template/schema are prepared. | G4 actual capacity test remains WAITING_WORKLOAD_PROFILE_AND_OWNER_APPROVAL: queue rates/mix, workers, job shape, run duration, acceptance bounds, resource ceilings and budget are not approved. Alerts/live monitoring/real DR remain open; 13B WAITING_DEPENDENCY. |
| 14 — إعدادات تشغيل التطبيق وBootstrap | PROPOSED / ENTRY BLOCKED — 14A contract and operator-publication decision only. The Flutter client expects `config/bootstrap`, but Backend has no route, controller, runtime-config storage or admin/publication surface. | Select the operator publication mechanism and approve the public settings allowlist/schema, safe defaults and ETag policy. Flutter PHASE65A remains blocked until 14B–14D and Backend CI accept the contract. |
| 15 — الإعلانات العامة وقراءة الرسائل | PROPOSED / ENTRY BLOCKED — 15A contract/source-of-truth/operator-publishing decision only. App PHASE65B needs `GET messages/active` and `GET push/messages/{id}`; neither route nor an announcement catalog exists. | Approve source-of-truth/publication workflow, public/private DTO, ID format, owner checks, URL policy and ETag/no-store. No sender/provider is selected; D-050/D-051 keep Push disabled. |

## 2. Phase06 — التنفيذ والاختبارات

- Bookmarks: جدول `user_bookmarks`، owner-scoped، unique per user/media، وإضافة/حذف idempotent.
- Recently watched: `user_recent_media` و`user_sync_revisions`؛ revisions، LWW، tombstones، UTC milliseconds، clock-skew، upload acknowledgements.
- Playlists: `user_playlists`, `user_playlist_items`, `user_playlist_operations`, `user_playlist_changes`؛ ست عمليات، idempotency، base-version conflicts، pagination ثابتة، tombstones.
- Export: `format_version=3` ويضم account/profile/preferences/devices/bookmarks/recently_watched/playlists ويستبعد credentials/tokens/secrets.
- اختبارات Feature وIntegration كلها الآن داخل `tests/` على main؛ أضيف `tests/README.md` لتوضيح SQLite/PostgreSQL المؤقتة.

### أدلة CI النهائية على main SHA `608c94fe057816ee582af7d3e578e14a2bfb3a37`

- Docker [45111592814](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45111592814): SUCCESS — 81 Feature/824 assertions، 9 PostgreSQL/219 assertions، runtime/readiness/non-root/least-privilege PASS.
- Auth [45111592724](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45111592724): SUCCESS — 20 SQLite/151 assertions، 4 PostgreSQL/99 assertions.
- Security [45111592767](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45111592767): SUCCESS — Gitleaks/Trivy/image scan.
- Pint [45111592764](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45111592764): SUCCESS؛ changed-PHP Pint steps skipped لعدم وجود PHP files متغيرة، بينما Docker strict Pint check نجح.

### قرار Phase06
جميع بوابات الاختبار المطلوبة على main نجحت، لذا Phase06 COMPLETE. Phase07 هي المرحلة التالية المسموح ببدئها.

## 3. سياسة الفروع

- `main` هو الفرع الدائم الوحيد المعتمد، ويحمل التطبيق والمigrations والاختبارات والوثائق وCI.
- `RAVEN23-BACKEND-TEST` و`RAVEN23-BACKEND-USERS` حُذفا بواسطة المستخدم؛ branch listing بعد الحذف يعيد `main` فقط.
- جميع الاختبارات الوظيفية تبقى في `main`؛ حذف refs لم يحذف ملفات الاختبار أو يعيد كتابة التاريخ.
- آخر فحص سابق لم يظهر PRs مفتوحة.

## 4. ما يلزم بعد ذلك

1. متابعة Phase07: إثبات تقارب جهازين/ثلاثة أجهزة، offline retries، account switching/token revocation، cursor loss/full resync، وإصلاح daily-summary conflict.
2. Phase08: storage/mail/push/queue adapters.
3. Phase09: entitlement/subscription model بعد قرارات المنتج ومزود الدفع.
4. Phase10: release engineering/contract/load/rollback gates بعد إكمال نطاقات 01–09.
5. Phase11–13: AWS, cutover, production operations بعد الموافقات والاعتماديات.

## 5. حماية البيانات وحدود التنفيذ

- لم يتم الاتصال بقاعدة Neon/Render الإنتاجية أو قراءة بيانات المستخدمين.
- لم تُقرأ قيم GitHub Secrets أو `.env` أو مفاتيح التطبيق.
- لم تُنفذ migrations إنتاجية أو deploy أو DNS cutover.
- لم ينشأ حساب أو مورد AWS من خلال هذه الأعمال، ولا يوجد في المستودع دليل على AWS deployment/OIDC.
- تم التحقق من وجود `main` فقط؛ refs TEST/USERS غير موجودة.

## 6. تحديث Phase07 — 23 نوفمبر 2026

- أضيف `POST /api/v1/sync/wellness` مع migration والجداول واختبارات SQLite/PostgreSQL.
- جميع بوابات CI الأربع ناجحة على `ef3db49dea53c33622a716f8f46aa1dadccd5109`; التفاصيل في `phases/reports/PHASE-07-PROGRESS-REPORT-2026-11-23.md`.
- Phase07 ما زالت IN_PROGRESS: endpoint وowner isolation وrevisions وtombstones وstable pagination مختبرة، لكن multi-device convergence وoffline recovery وaccount switching وdaily-summary conflict لم تغلق بعد.
- لم يتم الاتصال بقاعدة الإنتاج أو قراءة الأسرار أو تنفيذ migration إنتاجية أو deploy.


## 7. تحديث التنفيذ — 23 نوفمبر 2026، Phase07/08

- آخر SHA اجتاز بوابات CI الأربع: `dd861fa9afd6f876ff300f65aae58a35b16f3112`.
- Docker: 92 Feature / 1,046 assertions على SQLite، و12 PostgreSQL Integration / 265 assertions؛ جميع خطوات runtime وleast-privilege وqueue-worker guards نجحت.
- Authentication Regression: 20 SQLite / 151 assertions، و4 PostgreSQL / 99 assertions.
- Pint وSecurity كلاهما SUCCESS؛ Security image scan لم يسجل findings في صورة الإنتاج ضمن تقرير Trivy.
- Phase07 ما زالت IN_PROGRESS مع تغطية إضافية للـretry/full-resync/device-revoke/daily aggregation؛ تبقى اختبارات 3 أجهزة والتزامن المتداخل وdevice-ID rotation وقياس sync latency/retry.
- Phase08 بدأت بشريحة mail queue فقط؛ لا يوجد مزود بريد فعلي ولا تخزين S3 أو push adapter مكتمل.
- البريد ما زال معطلاً في الإعدادات النموذجية: `RAVEN23_AUTH_MAIL_ENABLED=false` و`MAIL_MAILER=log`.
- لا production DB/secrets/deploy/DNS/AWS resources.


## 8. تحقق لاحق وإصلاح حوكمة CI — 23 نوفمبر 2026

- رأس main الذي خضعت عليه هذه المراجعة: `729163a909679cf50cd0cd1275dcd9ab8f7061f6`؛ آخر SHA برمجي اختُبر بالكامل قبل تعديلات حوكمة CI: `dd861fa9afd6f876ff300f65aae58a35b16f3112`.
- تم فحص تشغيلات CI الأربعة على 729163a: Docker #45205731260 SUCCESS، Security #45205731207 SUCCESS، Authentication #45205731245 SUCCESS، Pint #45205731265 SUCCESS. Pint تخطى فقط خطوات فحص/تنسيق الملفات المتغيرة لعدم وجود PHP changes؛ Docker strict Pint على Wellness controller نجح.
- تمت مراجعة مواصفات Phase07 وPhase08 وتقاريرهما؛ المرحلتان تبقيان IN_PROGRESS ولا يوجد أساس لبدء Phase09.
- حُذفت سبعة workflows تستهدف Render production مباشرة: ستة workflows لإنشاء/تسجيل دخول/حذف حسابات إنتاج اصطناعية، وworkflow route probe يرسل POST إلى production. السبب منع CI من كتابة بيانات على الإنتاج عند تعديل ملفات workflow نفسها.
- لم يتم تشغيل هذه workflows أو إرسال طلب إلى Render، ولم تُقرأ GitHub Secrets ولم يتم لمس قاعدة الإنتاج أو تنفيذ deploy.


## 9. تحديث Phase08 والتحقق من رأس main — 24 نوفمبر 2026

- رأس `main` المرصود: `d0aa6d4a0e467fe6d72619858b13ef30a466722e`، والالتزام الأب `958a8d5f369d10b4b2a4830fde4fd3882b90e897`.
- التحقق من وجود فرع `main` وحده؛ لا توجد فروع أخرى أو PRs مفتوحة.
- CI على SHA نفسه: Docker #45289473199 SUCCESS؛ Authentication #45289472959 SUCCESS؛ Pint #45289473303 SUCCESS؛ Security #45289472973 SUCCESS.
- Docker: نجحت خطوات SQLite feature وPostgreSQL integration، وPint الصارم، وqueue-worker safety guards، وفحوص runtime وPostgreSQL least-privilege.
- اختبار `test_database_worker_executes_private_media_cleanup_and_job_is_idempotent` يشغّل database queue worker مرة واحدة، ويتحقق من حذف object وعدم وجود jobs أو failed_jobs متبقية، ثم يثبت أن تكرار DeletePrivateObjectJob بعد اختفاء object عملية no-op ناجحة.
- فشل تاريخي على SHA `dfdc82f`: Security وPint وDocker. أُصلحت صياغة الاختبار في `f4a6440`، ونجحت البوابات الأربع على `f4a64407`، ثم أضيف اختبار worker التنفيذي واجتازت البوابات الأربع مجدداً على `d0aa6d4`.
- Phase08 تبقى IN_PROGRESS. 08A–08D منفذة ومختبرة؛ S3-compatible integration، external mail provider/staging، push adapter/Flutter contract، outbox/provider idempotency، وretention/capacity/cost policy لم تثبت بعد.
- لا يوجد دليل على تشغيل cleanup الفعلي على تخزين مستخدمين؛ الاختبار يستخدم filesystem fake. dry-run هو الافتراضي، والتنظيف المجدول معطل ما لم يفعّل صراحة.
- لا AWS credentials أو موارد مدفوعة أو SMTP/FCM خارجي أو قاعدة إنتاج أو deploy تم استخدامها.
- Phase07 تبقى IN_PROGRESS ببنودها الأربعة غير المغلقة؛ Phase09 تنتظر قرارات الخطط والاستحقاقات والدفع.


## 11. تحديث Phase08 Outbox/S3 — 24 نوفمبر 2026

- آخر SHA برمجي مرصود واجتاز بوابات CI الأربع: `8f34a0b0b725eb6704149154e2558eed81bc497f`.
- Docker #45296772477 SUCCESS: SQLite Feature 113/1,232؛ PostgreSQL Integration 18/311؛ اختبار S3Mock منفصل 1/8.
- Authentication #45296772381 SUCCESS: SQLite 20/172؛ PostgreSQL 4/99. Pint #45296772496 SUCCESS؛ Security #45296772309 SUCCESS.
- اختبارات PostgreSQL الجديدة لـOutbox تثبت HMAC uniqueness، التراجع دون dispatch، واستعادة claim منتهية مع عدم إعادة دفع claim نشطة.
- أضيف Outbox مشفر transactional لرسائل التحقق وإعادة تعيين كلمة المرور، مع DB::afterCommit، worker lease/retry، وrelay مجدول كل دقيقة. يوجد header idempotency ثابت لكن لا توجد ضمانة SMTP dedupe من دون دعم المزود.
- S3Mock اختبر put/get/private/list/delete عبر Flysystem adapter؛ لا يوجد real bucket/provider staging أو AWS credentials.
- Phase08 تبقى IN_PROGRESS: external mail provider/native idempotency، Flutter push adapter، real S3 staging، retention/capacity/cost policy ما زالت مفتوحة.
- Phase07 تبقى IN_PROGRESS؛ Phase09 تنتظر قرارات الخطط والاستحقاقات والدفع. لا production DB/secrets/deploy أو موارد مدفوعة مستخدمة.

## 12. تحديث Phase07/08 — 24 نوفمبر 2026

- آخر تنفيذ برمجي اجتاز بوابات CI الأربع على SHA df390286cbe2170d4b18a96dad06835379091019.
- Docker [45320144852](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45320144852): SUCCESS — SQLite Feature 118/1,332 assertions؛ PostgreSQL Integration 21 passed/394 assertions مع اختبار واحد skipped؛ S3Mock منفصل 1/8.
- Authentication [45320144671](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45320144671): SUCCESS. Pint [45320144645](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45320144645): SUCCESS.
- Security [45320144702](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45320144702): SUCCESS؛ Gitleaks وTrivy وصورة الإنتاج وبوابة fixable HIGH/CRITICAL ناجحة.
- Phase07: أضيف تقارب ثلاثة أجهزة مع تحديثات قديمة وحذف tombstone ثم استئناف أحدث؛ الأجهزة الثلاثة تسحب النتيجة النهائية نفسها على SQLite وPostgreSQL. أضيف PostgreSQL stable pagination مع كتابة جديدة committed بين الصفحات، واختبار cursor تالف ثم full resync. هذه اختبارات interleaving وليست إثباتًا لتشغيل معاملات متوازية فعليًا.
- Phase07 تبقى IN_PROGRESS: اختبار race بمعاملات متوازية، دورة device-ID rotation/account-switch كاملة من Flutter إلى Backend، وتوثيق retry/backoff وقياسات latency/volume/conflict تحت حمل اصطناعي.
- Phase08: اكتملت شريحة 08F لتسجيل FCM وOneSignal subscriptions وفق عقد Flutter؛ token يخزن مشفرًا ويُفهرس عبر HMAC hash، والتسجيل idempotent وowner-scoped، مع نقل ارتباط token للحساب الذي يسجل الدخول حالياً. اختبارات SQLite وPostgreSQL تؤكد التشفير والتكرار وتبديل المالك وحصر الإلغاء.
- Phase08 تبقى IN_PROGRESS؛ التسجيل لا يعني إرسال Push أو وصول إشعار. لا provider adapter أو credentials أو إرسال خارجي مفعل. S3 الحقيقي وmail provider وprovider-native idempotency وretention/cost ما زالت مفتوحة.
- Phase09 تبقى WAITING_EXTERNAL لقرارات الخطط والأسعار والاستحقاقات ومزود الدفع.
- branch listing ظل main وحده ولا توجد PRs مفتوحة. لا إنتاج DB أو secrets أو deploy أو DNS cutover أو موارد AWS مدفوعة استُخدمت.


## 13. تحديث Phase07 وتحقق Flutter — 24 نوفمبر 2026

- رأس Backend main الذي اجتاز بوابات CI الأربع: `f0b9823c2ab5dba2ddcc9b92600abe6ac1476c19`. الفرع الوحيد في المستودع هو main، ولا توجد PRs مفتوحة.
- أضيف `tests/Fixtures/ConcurrentWellnessSyncWorker.php` لتشغيل Laravel في ثلاث عمليات PHP مستقلة. كل عملية تجهز اتصال PostgreSQL منفصلاً وتنتظر حاجزاً مشتركاً ثم ترسل تحديثاً متعارضاً إلى `/api/v1/sync/wellness`.
- اختبار `test_postgresql_parallel_device_uploads_converge_to_the_newest_session_version` نجح: فازت النسخة ذات timestamp 5000، بقي سجل جلسة واحد، والملخص اليومي النهائي 60,000 ms وجلسة واحدة.
- فشل المحاولة الأولى كان في bootstrap عامل الاختبار: استُدعيت خدمة db قبل تمهيد Laravel. أضيف طلب داخلي إلى /up قبل إنشاء اتصال PostgreSQL، وأضيفت رسائل تشخيص للعامل.
- Flutter commit `027f51a3a0fb3f0301e83eb3c71a19c045984447`: retry حتى 3 محاولات للأخطاء العابرة فقط، backoff أُسّي 1/2/4s (حد 8s)، Retry-After محدود لخطأ 429، وعدم retry لأخطاء المصادقة/التحقق/التعارض. Owner-generation يوقف النتيجة القديمة عند تبديل الحساب.
- مقاييس العميل الحالية داخل الذاكرة: عدد محاولات آخر دورة، مدة آخر دورة بالميلي ثانية، وعدد دورات الفشل المتتالية. لم تُضف بعد إلى telemetry خادمية أو تخزين دائم، ولم ينفذ اختبار حمل لإنتاج percentiles أو conflict rate.

### CI proof — Backend SHA `f0b9823c2ab5dba2ddcc9b92600abe6ac1476c19` (24 November 2026)

| Gate | Run | Result |
|---|---:|---|
| Docker Validation | [45326348001](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45326348001) | SUCCESS — SQLite Feature 118 / 1,332 assertions; PostgreSQL Integration 22 passed / 417 assertions, 1 skipped; S3Mock 1 / 8; runtime and least-privilege checks PASS |
| Authentication Regression | [45326348002](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45326348002) | SUCCESS — SQLite 20 / 172 assertions; PostgreSQL 4 / 99 assertions |
| Pint Format | [45326347992](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45326347992) | SUCCESS |
| Security Scans | [45326348012](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45326348012) | SUCCESS — Gitleaks, filesystem/image scans and fixable HIGH/CRITICAL gate PASS |

الاختبار الوحيد skipped في PostgreSQL suite العامة هو اختبار S3 الاختياري؛ Docker يشغل S3Mock منفصلاً وقد نجح 1/8.

### Flutter evidence — SHA `027f51a3a0fb3f0301e83eb3c71a19c045984447`

- [Android CI / APK Build #45324044184](https://github.com/m5ham3ds/RAVEN23/actions/runs/45324044184): SUCCESS. flutter analyze و487 اختبار Flutter مركّز و25 اختبار Android ABI/offline-download كلها اجتازت.
- Release APK بحجم 47,853,410 bytes (45.64 MiB)، ABI واحد `arm64-v8a`. استخدم البناء `RAVEN23_AUTH_ONLY=true`، لذلك لا يثبت جاهزية كل ميزات التطبيق للإنتاج.

### المتبقي قبل إغلاق Phase07

1. دورة device-ID rotation/account switch كاملة من العميل إلى Backend، تشمل إعادة تهيئة checkpoints والتحقق من عدم إرسال طلب/بيانات متأخرة تخص المالك السابق.
2. حمل اصطناعي قابل للقياس وتسجيل latency/volume/conflict rate؛ المقاييس المحلية الحالية وحدها لا تكفي.

**الحالة: IN_PROGRESS.**


## 14. إغلاق Phase07 والتحقق من Phase08G–08I — 24 نوفمبر 2026

### الحالة المعتمدة

- Phase07: **COMPLETE**. هذا التحديث هو المرجع الأحدث ويلغي حالات IN_PROGRESS الواردة في تقارير المتابعة التاريخية السابقة.
- Phase08: **IN_PROGRESS** بعد تنفيذ 08A–08I. لا يُدّعى إرسال Push حقيقي أو mail خارجي أو اتصال S3 بمزود فعلي.
- Branch listing: `main` فقط؛ لا توجد PRs مفتوحة.

### إغلاق Phase07

- App `m5ham3ds/RAVEN23` SHA `d9418ea5d83658ee82a9bc04062f97a6c9452f65`: Android CI [45328849434](https://github.com/m5ham3ds/RAVEN23/actions/runs/45328849434) SUCCESS؛ 496 Flutter tests و25 Android ABI/offline tests؛ APK واحد `arm64-v8a` بحجم 47,853,410 bytes (45.64 MiB).
- Backend concurrent sync evidence — Docker [45411252479](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45411252479) على SHA `1d354f7`: ثمانية PHP worker processes واتصالات PostgreSQL مستقلة؛ request bytes=4,191، response bytes=546، متوسط latency=166.538 ms، الحد الأقصى=209.686 ms، stale conflicts=5/8 (62.5%)، winning timestamp=5000؛ السجل النهائي والملخص اليومي متسقان.
- اختبارات Flutter تغطي ثبات install `device_id` عبر sign-out/account switch، وتمريره من Auth Injector، رفض payload للمالك السابق، منع إحياء بيانات الحساب السابق، وإيقاف retry/backoff عند owner-generation change.
- حدود القياس: concurrency workload صناعي صغير داخل CI، وليس benchmark إنتاجيًا أو SLO.

### Phase08G–08I CI proof على Backend SHA `1d354f7`

| Gate | Run | Result |
|---|---:|---|
| Docker Validation | [45411252479](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45411252479) | SUCCESS — SQLite Feature 125 / 1,382 assertions؛ PostgreSQL Integration 24 passed / 493 assertions، 1 optional skipped؛ S3Mock 1 / 8 |
| Authentication Regression | [45411252843](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45411252843) | SUCCESS |
| Pint Format | [45411252483](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45411252483) | SUCCESS |
| Security Scans | [45411252485](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45411252485) | SUCCESS |

- Docker أكمل strict Pint، worker guards، PostgreSQL least-privilege، migration role منفصل، liveness/readiness دون DB، non-root HTTP runtime وPHP asset blocking.
- فشل Docker السابق على commit وسيط `acea8d1` كان اختلاف Pint فقط في Relay؛ أُصلح بتطبيق صيغة Pint والتحقق من تطابق الملف، ثم اجتازت SHAهات لاحقة strict Pint.
- Authentication Regression وPint وSecurity وDocker على SHA النهائي أعلاه كلّها SUCCESS.

### ما بقي خارجيًا في Phase08

1. اختيار مزود S3-compatible/حساب staging واختبار الاتصال بمفاتيح اختبار معتمدة؛ لا bucket أو AWS credentials أو مورد مدفوع أُنشئ.
2. اختيار mail provider وإعداد action/deep-link والتحقق من staging، ثم اعتماد provider-native idempotency قبل ادعاء exactly-once.
3. اختيار FCM أو OneSignal، وتركيب adapter فعلي واختبار وصول على Android/TV؛ Push ما زال disabled-by-default ولا توجد credentials.
4. موافقة سياسة retention، quota/capacity، cost وoutbox audit retention.

**Phase08 تظل IN_PROGRESS، ولا يجوز الانتقال إلى Phase09 قبل قرار المنتج/الاشتراكات والدفع، أو تخطي اعتمادياتها.**


## 20. Phase09F وبدء Phase10A — 24 نوفمبر 2026

- آخر SHA اجتاز البوابات الأربع: 009d2f1a9e8bf1a0f7ee82cc7f4939719eda8060.
- Docker [45450292965](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45450292965): SUCCESS — SQLite 144/1,508؛ PostgreSQL 31/541 مع S3 skip اختياري؛ S3Mock 1/8؛ runtime/least-privilege/worker checks PASS.
- Authentication [45450293025](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45450293025): SUCCESS — SQLite 20/172؛ PostgreSQL 4/99.
- Pint [45450293004](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45450293004): SUCCESS.
- Security [45450292826](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45450292826): SUCCESS.
- 09F COMPLETE. Phase09 overall remains IN_PROGRESS بسبب القرارات التجارية والدفع غير المعتمدة.
- 10A started: remove obsolete S3 lock bootstrap; audit actual workflow inventory and repository protection.
- main is the only branch but protected=false and rulesets are empty. This remains open for 10B; no production DB/secrets/deploy/AWS changes.



## 21. Phase10A closeout / Phase10B governance / Phase10C start — 24 نوفمبر 2026

- 10A COMPLETE على SHA 8889f4f8da2acaedad2ed7420d30e6a35d8f2f63: Docker #45455970338 SUCCESS (SQLite 144/1,508؛ PostgreSQL 31/541 مع optional skip واحد؛ S3Mock 1/8)، Auth #45455970334 SUCCESS (SQLite 20/172؛ PostgreSQL 4/99)، Pint #45455970270 SUCCESS، Security #45455970393 SUCCESS.
- لم يكن هناك فشل في هذه الدفعة ولا تعديل runtime/API/schema.
- 10B IN_PROGRESS: branch API يؤكد main فقط وprotected=false؛ rulesets فارغة. تفعيل required checks يحتاج Admin settings write غير متاح هنا. تم توثيق check contexts والتداخل دون إعادة تشكيل workflows قبل قرار enforcement.
- Pint standalone workflow ليس gate تنسيق صارمًا؛ strict Pint داخل Docker هو gate. Auth Regression متداخل جزئيًا لكنه محفوظ مؤقتًا كفحص متخصص.
- 10C IN_PROGRESS: أضيف DatabaseMigrationRehearsalTest.php لتغطية empty schema وsynthetic legacy snapshot (account/token/cache/job preservation + data backfill)؛ pending CI.
- لا production DB أو secrets أو migrations إنتاجية أو deploy أو AWS resources.


## 22. معالجة فشل 10C الأول — 24 نوفمبر 2026

- أول Docker run على SHA fda51c0 فشل في Feature suite: 1 failed، 145 passed، 1,537 assertions.
- السبب المحدد من PHPUnit line 104: المتوقع username `legacy_migration_user` لكن ترحيل `Raven23AuthSchema::generatedUsername()` أعاد `legacy_migration_user_16` باستخدام base-36 id للحساب 42. هذا خطأ في توقع الاختبار وليس فشل ترحيل بيانات.
- Pint run على SHA ذاته توقف أثناء بناء image التطويرية لأن البناء شغّل Feature suite نفسها؛ خطوة Pint لم تُنفذ. Authentication على SHA نفسه نجح؛ Security بقيت أثناء بناء الصورة.
- أصلحنا assertion username إلى `legacy_migration_user_16`، وأكدنا email assertion ليطابق `legacy_migration_user@example.test`. CI الجديد مطلوب لإغلاق 10C.


## 23. Phase10C closeout and Phase10D start — 24 November 2026

- 10C COMPLETE على Backend SHA b8c0bb91cea76db003501e81ec30dce09e3bf858.
- Docker [45495207983](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45495207983): SUCCESS — SQLite Feature 146/1,548؛ PostgreSQL 31/541 مع optional skip واحد؛ S3Mock 1/8. اختبارا migration empty schema وlegacy snapshot كلاهما PASS.
- Authentication [45495207832](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45495207832): SUCCESS — SQLite 20/172؛ PostgreSQL 4/99.
- Pint [45495207864](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45495207864): SUCCESS. Security [45495208148](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45495208148): SUCCESS.
- 10D started on main: 39-route API v1 manifest, human-readable contract, and ApiV1ContractTest added. CI pending on the contract-test SHA.
- 10B remains IN_PROGRESS: main is unprotected and rulesets empty; GitHub settings write is unavailable in this connection.
- No production database, secret, production migration, deployment or AWS resources touched.


## 25 نوفمبر 2026 — Phase10D closeout / Phase10E start

- Latest fully CI-verified Backend SHA: `44ed546c9881bc2d7ca16d6c97024c6ae77ba047`.
- Phase10D COMPLETE: Docker [45503594954](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45503594954) SUCCESS — SQLite Feature 150/1,704؛ PostgreSQL Integration 31/541 مع optional skip واحد؛ S3Mock 1/8؛ HTTP runtime guards PASS.
- Authentication [45503594980](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45503594980)، Pint [45503594941](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45503594941)، Security [45503594952](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45503594952): جميعها SUCCESS. Trivy image summary Clean وبوابة fixable HIGH/CRITICAL PASS.
- API contract manifest يغطي 39 route؛ اختبارات ApiV1ContractTest الثلاثة نجحت. لم يتغير controller أو route أو migration أو runtime behavior.
- فشل 10D الأول كان assertion بصيغة token غير مطابقة لمخرجات Sanctum؛ صُحح regex في 44ed546 واجتازت الاختبارات بعد ذلك.
- 10E IN_PROGRESS: توسيع اختبار PostgreSQL المتوازي ليقيس P50/P95 وwall-clock duration وthroughput، إلى جانب request/response bytes وconflict rate.
- 10B remains IN_PROGRESS: main unprotected وrequired-check settings تحتاج صلاحية repository Admin.
- لا production DB أو secrets أو deployment أو AWS resources تم استخدامها.


## 25 نوفمبر 2026 — Phase10E closeout / Phase10F start

- Latest fully CI-verified Backend SHA: `f912dd2479a5f86471e1e8999b2d36c7611d41cb`.
- Phase10E COMPLETE: Docker [45504724906](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45504724906)، Authentication [45504724789](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45504724789)، Pint [45504724822](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45504724822)، Security [45504724860](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45504724860): جميعها SUCCESS على SHA نفسه.
- PostgreSQL synthetic run: 8/8 successful workers؛ 188.248ms wall-clock؛ 42.497 req/s؛ 4,191 request bytes؛ 546 response bytes؛ P50 143.150ms؛ P95 177.715ms؛ average 143.856ms؛ max 177.715ms؛ 5/8 stale conflicts (62.5%)؛ winning timestamp=5000.
- PostgreSQL Integration: 31 passed / 546 assertions مع optional skip واحد؛ SQLite Feature 150/1,704؛ S3Mock 1/8.
- 10F IN_PROGRESS: Docker workflow now creates a SHA-bound local image tag, records image config digest and Docker archive SHA-256, generates CycloneDX SBOM from the tested image, prepares build materials provenance, and requests signed GitHub artifact provenance/SBOM attestations. CI is pending.
- No registry push, packages:write, production DB, production secrets, deployment or AWS resource.
- Phase10B remains OPEN: main protection/required checks require repository Admin access.


## 24. Phase10F closeout / Phase10G start — 25 November 2026

### Phase10F COMPLETE — verified on SHA \`c01a4bad1e4007dd8c9cb46bb56d5344f188f06c\`

| Gate | Run | Result |
|---|---:|---|
| Docker Validation | [45513822710](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45513822710) | SUCCESS — SQLite Feature 150/1,704؛ PostgreSQL Integration 31/546 مع optional skip واحد؛ S3Mock 1/8؛ runtime/least-privilege PASS؛ release image evidence generated and uploaded |
| Authentication Regression | [45513822753](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45513822753) | SUCCESS — SQLite 20/172؛ PostgreSQL 4/99 |
| Pint Format | [45513822755](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45513822755) | SUCCESS |
| Security Scans | [45513822742](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45513822742) | SUCCESS — Gitleaks/source scan PASS؛ Trivy production image Clean؛ fixable HIGH/CRITICAL gate PASS |

- Image archive was generated from the exact tested local image, CycloneDX SBOM generated by Trivy, SHA-256 checks verified, and both signed GitHub artifact attestations succeeded.
- Provenance attestation: [71890026](https://github.com/m5ham3ds/RAVEN23-BACKEND/attestations/71890026). SBOM attestation: [71890037](https://github.com/m5ham3ds/RAVEN23-BACKEND/attestations/71890037).
- Immutable artifact: [14975768921](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45513822710/artifacts/14975768921), 276,676,355 bytes, digest \`sha256:f50b53dd43a3c9f261d5da512adf9a005a5e45553870a9447533ecc931b193ed\`, 30-day retention.
- First 10F Docker attempt failed because \`sha256sum --check\` ran from repository root while filenames were relative to \`release-evidence/\`; corrected in the workflow to run the check within that directory. The new SHA passed all gates and uploaded the evidence.

### Phase10G implementation started

- Pin the last fully CI-verified previous release: \`f912dd2479a5f86471e1e8999b2d36c7611d41cb\` (Docker/Auth/Pint/Security runs #45504724906/#45504724789/#45504724822/#45504724860).
- Rebuild that source commit from its own Git tree, run current and rollback images in disposable non-root containers, and route loopback HTTP traffic through a local proxy.
- Simulate candidate failure by stopping the current container; expect proxy 502; atomically switch the route to the previous image and require HTTP 200 from the rollback backend.
- Save both release archives, CycloneDX SBOMs, per-image provenance/SBOM attestations, signed release manifest, rehearsal report and SHA256SUMS in a single 30-day CI artifact.
- 10G remains IN_PROGRESS until all four gates and the full artifact/rollback proof succeed. 10B remains OPEN because branch protection/rulesets require repository Admin write access.
- No production database, production secrets, registry push, deployment or AWS resources used.


## 25. Phase10G — معالجة فشل SBOM في rollback — 25 نوفمبر 2026

- CI على SHA \`018edc6b7e5a17d2146982b536743152a6ae440f\`: Authentication #45516843920 SUCCESS؛ Pint #45516844066 SUCCESS؛ Security #45516843974 SUCCESS مع Trivy production image Clean.
- Docker #45516843876 FAILED داخل خطوة \`Rebuild previous known-good release and rehearse isolated traffic rollback\`.
- السجل يثبت نجاح build لصورة \`f912dd2479a5f86471e1e8999b2d36c7611d41cb\` وكتابة Docker archive؛ الفشل وقع عند أمر Trivy 0.76.2 لتوليد rollback CycloneDX SBOM، بعد رسائل تعرف OS Debian 13.8 وملفي حزم لغوية، ثم خرجت الوظيفة 1 دون تشخيص إضافي. لم تبدأ حاويات HTTP أو اختبار 200→502→200.
- التعديل: توليد SBOM rollback بواسطة Anchore Syft v1.57.1 من Docker archive نفسه \`docker-archive:\` لتجنب فشل أداة SBOM السابقة، والتحقق باستخدام jq من \`bomFormat=CycloneDX\` ووجود قائمة components غير فارغة. provenance والـrelease manifest يحفظان اسم المولد وعدد components.
- فحص Trivy vulnerabilities/misconfig/secret على صورة الإنتاج يظل دون تغيير؛ Security run السابق نجح وملخص Trivy كان Clean.
- ينتظر SHA التصحيح إعادة Docker/Auth/Pint/Security وإثبات rollback rehearsal وattestations وrelease bundle. 10G لا تزال IN_PROGRESS. لم تمس قاعدة إنتاج أو secrets أو نشر خارجي.


## 26. Phase10G closeout / Phase11A provider-neutral design start — 25 November 2026

### Phase10G — COMPLETE on main SHA `a86fb3abd747a4110caa42b105dbb290b89f9e23`

| Gate | Run | Result |
|---|---:|---|
| Docker Validation | [45625075036](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45625075036) | SUCCESS |
| Authentication Regression | [45625075096](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45625075096) | SUCCESS |
| Pint Format | [45625075137](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45625075137) | SUCCESS |
| Security Scans | [45625075229](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45625075229) | SUCCESS |

- Rollback proof: current route 200; stopped candidate 502; rollback route 200. Previous target: `f912dd2479a5f86471e1e8999b2d36c7611d41cb`.
- Rollback Syft v1.57.1 CycloneDX SBOM: 5,720 components; SHA-256 `3fab41bb3f765e11b23c8b13037ca50b2212e5cc64281c03b79aed52988d16e3`.
- Current/rollback image provenance and SBOM attestations plus release-manifest signature: [72175380](https://github.com/m5ham3ds/RAVEN23-BACKEND/attestations/72175380), [72175401](https://github.com/m5ham3ds/RAVEN23-BACKEND/attestations/72175401), [72175434](https://github.com/m5ham3ds/RAVEN23-BACKEND/attestations/72175434), [72175458](https://github.com/m5ham3ds/RAVEN23-BACKEND/attestations/72175458), [72175490](https://github.com/m5ham3ds/RAVEN23-BACKEND/attestations/72175490).
- Release artifact [15026689226](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45625075036/artifacts/15026689226): 562,608,814 bytes, digest `sha256:8b0a10585fc6f7542660e1cedb8ecb362b4b86f625a09ef7a73aed7213f9162c`, retention 30 days.
- All release evidence checksums passed. No shell command-substitution errors remained after the printf correction.
- 10B remains OPEN: branch API reports `protected=false`; Repository Admin permission is required.

### Phase11 — design-only start

- 11A is IN_PROGRESS as a provider-neutral architecture and option-comparison track.
- Candidate A: integrated AWS architecture; candidate B: multi-provider portable architecture. Neither is selected.
- Render and Neon remain recorded as transitional/current references, not permanent architectural decisions.
- No cloud account, paid resource, network, database, object bucket, registry push, OIDC deployment role, secret, DNS change or production deployment was created.
- Phase08 and Phase09 remain IN_PROGRESS for their external staging/product decisions. Phase04 real Google/mail integration remains PARTIAL. These remain relevant gates when their capabilities are used in staging or production.
- Phase11 provisioning/deployment remains WAITING_EXTERNAL pending provider/region/recurring-cost approval and required branch-protection/deployment controls.



## 27. Phase11A — portable object-storage configuration verified — 25 November 2026

- Main SHA: `3659843cb7bfbfebba6497d73be1a0dbf9d55440`.
- أضيفت متغيرات تخزين محايدة `RAVEN23_OBJECT_STORAGE_*` لإعداد S3-compatible disk: access key ID، secret access key، region، bucket، URL، endpoint، وpath-style endpoint.
- هذه المتغيرات هي الأولوية؛ أسماء `AWS_*` القديمة تبقى fallback للتوافق مع أي runtime قائم. الافتراضي ما زال `private_media` المحلي، ولا يحدث اتصال خارجي تلقائياً.
- اختبار S3PrivateObjectStorageTest لم يعد يعيد بناء إعداد القرص داخل الاختبار؛ يختبر `config/filesystems.php` الفعلي باستخدام القيم المحايدة التي يمررها CI إلى S3Mock.
- أزيل تعليق Google client ID الذي كان يذكر Render باعتباره مصدراً خاصاً؛ بقي السلوك كما هو.

| Gate | Run | Result |
|---|---:|---|
| Docker Validation | [45629239131](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45629239131) | SUCCESS؛ 150 tests / 1,704 assertions، S3Mock، PostgreSQL roles/migrations، runtime وrollback |
| Authentication Regression | [45629244185](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45629244185) | SUCCESS |
| Pint Format | [45629238792](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45629238792) | SUCCESS |
| Security Scans | [45629238837](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45629238837) | SUCCESS |

- أثبت Docker workflow rollback sequence `200 → 502 → 200`؛ rollback SBOM Syft v1.57.1 يحتوي 5,720 مكوناً.
- توقيعات الأدلة: [current provenance 72188175](https://github.com/m5ham3ds/RAVEN23-BACKEND/attestations/72188175)، [current SBOM 72188186](https://github.com/m5ham3ds/RAVEN23-BACKEND/attestations/72188186)، [rollback provenance 72188201](https://github.com/m5ham3ds/RAVEN23-BACKEND/attestations/72188201)، [rollback SBOM 72188212](https://github.com/m5ham3ds/RAVEN23-BACKEND/attestations/72188212)، [manifest signature 72188225](https://github.com/m5ham3ds/RAVEN23-BACKEND/attestations/72188225).
- Release artifact [15030387429](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45629239131/artifacts/15030387429): 562,609,588 bytes; digest `sha256:3d05ead631a50234a99b4745695c60eb44eb064ca4de34c937f812c42428a1b2`; expires 2026-12-25.

### حدود ما تم إثباته

- S3Mock يثبت توافق API في الاختبار فقط؛ لا يثبت تكافؤ كل مزود في ACL/lifecycle/versioning/retention/metadata أو تكلفة النقل.
- لا يوجد provider أو region مختار، ولا إنشاء bucket أو حساب أو سر أو نشر أو registry push.
- Phase11A تبقى IN_PROGRESS حتى إكمال portability/cost scorecard، وتحديد متطلبات نقل الملفات والنسخ والـegress، ومراجعة الخيارات المتاحة وقت اتخاذ القرار.

## 28. Phase11A scorecard / Phase11B1 trust design — 25 November 2026

- Last fully verified SHA before this docs/CI-trust design change: `634e68b9eddb41b556f1005b37bffe769a9d8b32`.
- Docker [45630955379](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45630955379), Authentication [45630955656](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45630955656), Pint [45630955397](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45630955397), Security [45630955411](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45630955411): SUCCESS on the same SHA.
- Prepared a cost comparison template for AWS integrated and multi-provider architectures. Values and weights remain blank because region, workload, data growth, egress, retention, HA/RPO/RTO and budget are not approved.
- Added data exit and portability requirements for PostgreSQL, private objects, queues/outbox, cache/session, secrets, DNS/TLS, artifacts/registry and backup/restore.
- Began 11B1 design-only trust model. Docker workflow `id-token: write` is for Sigstore attestations via `actions/attest@v4`, not cloud deployment identity.
- Required-check candidates are Docker, Authentication and Security jobs; Pint report is not an independent blocking gate.
- Removed unused `NEON_DB_URL` environment alias from Authentication CI; application uses the generic `DB_URL` contract.
- 10B remains OPEN; main remains `protected=false`. No cloud deployment role, registry push, secret, environment, IaC apply or resource was created.

## 29. Phase11A scorecard / 11B1 trust design — CI verified on 84b87d9 — 25 November 2026

| Gate | Run | Conclusion |
|---|---:|---|
| Docker Validation | [45636103294](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45636103294) | SUCCESS |
| Authentication Regression | [45636103168](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45636103168) | SUCCESS |
| Pint Format | [45636103292](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45636103292) | SUCCESS |
| Security Scans | [45636103186](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45636103186) | SUCCESS |

- Docker Feature suite: 150 passed / 1,704 assertions.
- S3Mock: `S3PrivateObjectStorageTest` passed 1 / 8 assertions using `RAVEN23_OBJECT_STORAGE_*` and the actual Laravel filesystem configuration.
- PostgreSQL restricted app role/migration role, one-off migration, non-root runtime, liveness/readiness and rollback all passed.
- Rollback evidence: current route HTTP 200; candidate stop yields expected HTTP 502; route switches successfully to previous image. Syft v1.57.1 rollback SBOM: 5,720 components; SHA-256 `7c6339f66e78625ea61f513926922487cd5562a0fbdd074da78fe986a4a82b8e`.
- Sigstore attestations: [current provenance 72207357](https://github.com/m5ham3ds/RAVEN23-BACKEND/attestations/72207357)، [current SBOM 72207371](https://github.com/m5ham3ds/RAVEN23-BACKEND/attestations/72207371)، [rollback provenance 72207380](https://github.com/m5ham3ds/RAVEN23-BACKEND/attestations/72207380)، [rollback SBOM 72207401](https://github.com/m5ham3ds/RAVEN23-BACKEND/attestations/72207401)، [manifest signature 72207415](https://github.com/m5ham3ds/RAVEN23-BACKEND/attestations/72207415).
- Release artifact [15033437028](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45636103294/artifacts/15033437028): 562,609,467 bytes; digest `sha256:06a0618604531d035efb6c9a551d9042ab78f163c5fd4d24f615aee2a8ecd9a3`; expiry 2026-12-25.
- All SHA256SUMS entries passed, including release/rollback archives, SBOMs, provenance bundles, manifest, manifest signature and rehearsal report. No shell command errors.
- This is disposable CI/loopback evidence, not real S3 provider staging, cloud load-balancer test or production deployment.
- main remains `protected=false`; Phase10B is still OPEN. Phase11B1 remains design-only; cost scorecard waits for region/workload/retention/budget inputs. No provider, region or paid resources selected or created.


## 30. Phase11B1 trust design closeout — 25 November 2026

تم التحقق من main SHA `1b57b1da178dfd993c5f9bc1e2a19136af797f21`؛ بوابات CI الأربع كلها SUCCESS على SHA نفسه:

| Gate | Run | Result |
|---|---:|---|
| Docker Validation | [45638169465](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45638169465) | SUCCESS |
| Authentication Regression | [45638169413](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45638169413) | SUCCESS |
| Security Scans | [45638169229](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45638169229) | SUCCESS |
| Pint Format | [45638169219](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45638169219) | SUCCESS |

- هذا SHA كان تحديثًا وثائقيًا فوق application/runtime baseline `84b87d9`؛ لم يتغير كود التطبيق في `1b57b1d`.
- أُغلقت 11B1 على مستوى التصميم فقط: trust flow، claim matrix، فصل CI/attestation/registry/deploy/migration/runtime identities، ومتطلبات digest verification.
- التدقيق وجد أن `.github/workflows/docker-build.yml` يضع `id-token: write` و`attestations: write` و`artifact-metadata: write` على مستوى workflow يعمل على push وpull_request، وأن خطوات attest غير مقيدة بشرط event/ref صريح. هذه فجوة least-privilege موثقة للإصلاح قبل enforcement.
- Gitleaks حاجز فشل؛ Trivy filesystem وimage reports غير blocking بسبب `--exit-code 0`، والعتبة blocking منفصلة للـfixable HIGH/CRITICAL image vulnerabilities فقط. لا يعني SUCCESS أن جميع تقارير Trivy فارغة.
- `main.protected=false`؛ 10B ما زالت OPEN. لم تنشأ Environments أو OIDC cloud roles أو secrets أو registry push أو IaC resources أو نشر.
- 11A cost scorecard ما زالت WAITING_INPUT. 11B2 enforcement تنتظر إغلاق 10B وموافقة المزود والمنطقة والتكلفة.
- أي تغييرات وثائقية تضاف بعد هذا baseline يجب أن تجتاز CI على SHA الجديد قبل وصفها بأنها verified.


## 31. Phase11B1 least-privilege remediation — verified on c17fc84ac0f6acbe4a6d300913871441fb4e7ebe — 26 November 2026

اكتملت معالجة فجوة صلاحيات Docker/attestation التي كشفها تدقيق 11B1. هذا تحديث تنفيذي لحدود الثقة، وليس فتحًا لـ11B2 أو تفويضًا بالنشر.

| Gate | Run | Result |
|---|---:|---|
| Docker Validation | [45723087433](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45723087433) | SUCCESS — SQLite Feature 150/1,704 assertions؛ PostgreSQL Integration 31/546 assertions مع optional skip واحد؛ S3Mock 1/8؛ strict Pint/runtime/rollback guards PASS |
| Authentication Regression | [45723087469](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45723087469) | SUCCESS |
| Pint Format Report | [45723087423](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45723087423) | SUCCESS؛ changed-PHP steps skipped لعدم وجود PHP files متغيرة |
| Security Scans | [45723087484](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45723087484) | SUCCESS — Gitleaks وTrivy؛ ملخص صورة الإنتاج Clean، وfixable HIGH/CRITICAL gate PASS |

- Docker validation workflow/job يطلب contents: read فقط. صلاحيات id-token: write وattestations: write وartifact-metadata: write أصبحت داخل attest-release فقط، وشرطها main مع push أو workflow_dispatch، وتعتمد على نجاح docker-build. أحداث pull_request لا تحصل على صلاحيات OIDC/attestation.
- عُدّل actions/download-artifact إلى الإصدار المنشور v8.0.2. بذلك زال سبب فشل إعداد وظيفة التوقيع في المحاولة السابقة.
- وظيفة التوقيع تحققت من source/run metadata وrollback وhashes؛ أنشأت تواقيع provenance وSBOM للصورة الحالية وصورة التراجع، ووقّعت release manifest، وفحصت checksums النهائية.
- Attestation records: [image provenance 72416097](https://github.com/m5ham3ds/RAVEN23-BACKEND/attestations/72416097)، [image SBOM 72416109](https://github.com/m5ham3ds/RAVEN23-BACKEND/attestations/72416109)، [rollback provenance 72416119](https://github.com/m5ham3ds/RAVEN23-BACKEND/attestations/72416119)، [rollback SBOM 72416136](https://github.com/m5ham3ds/RAVEN23-BACKEND/attestations/72416136)، [release manifest signature 72416150](https://github.com/m5ham3ds/RAVEN23-BACKEND/attestations/72416150).
- Immutable release bundle: [artifact 15072603777](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45723087433/artifacts/15072603777)، size 564,117,614 bytes، digest sha256:a12ddc732dcd2d2cff30df5ba73b236b32f418c51523b5a7c796778d94acb3ad. Unsigned inputs artifact: 15073148534، digest sha256:169d89d5d0d4307f9dc61435173454d838316c96cce606590f721f6b8b94696e.
- لا يوجد OCI registry push أو staging/production deployment أو تغيير DB/secrets أو إنشاء موارد سحابية.
- Pint workflow نجح لكنه تخطى فقط بناء/تنسيق الملفات المتغيرة لعدم وجود ملفات PHP معدلة؛ strict Pint وفحص baseline داخل Docker نجحا.
- main ما زال protected=false وrulesets فارغة؛ 10B مفتوحة. 11A cost scorecard ما زال WAITING_INPUT لغياب region/workload/data-growth/retention/HA/RPO/RTO/budget المعتمدة. لذلك لا يبدأ 11B2 حتى إغلاق 10B واستيفاء موافقة المزود/المنطقة/التكلفة.


## 14. قرار تأجيل إعدادات حماية GitHub — 26 نوفمبر 2026

- بناءً على توجيه المستخدم، يُؤجل إعداد Branch protection وRequired status checks على `main` إلى ما بعد اكتمال خطة تطوير Backend بالكامل.
- هذا تأجيل إداري مقصود، وليس عيب CI أو فشلاً برمجياً؛ لا يمنع استكمال ميزات Backend والاختبارات وعمليات CI خلال مراحل التطوير.
- تبقى Phase10B بحالة `DEFERRED_BY_OWNER` ولا تسجل COMPLETE قبل التنفيذ والتحقق اليدوي.
- تبقى Phase11B2 وعمليات Staging/Production مشروطة بإغلاق Phase10B وباعتماد provider/region/cost وبقية الاعتماديات.
- تقرير خطوات الإعداد والفحوص المطلوبة: `phases/reports/POST-PLAN-MANUAL-BRANCH-PROTECTION-SETUP.md`.
- الحالة المرصودة عند القرار: `main.protected=false` ولا توجد Rulesets؛ لم يتم تغيير إعدادات GitHub.


## 15. Phase11C — provider-neutral IaC baseline بدأ — 26 نوفمبر 2026

- بدأ 11C على `main` بعد تحقق Docker Validation وSecurity Scans وAuthentication Regression وPint Format على commit السابق `9ad253a4a5ebbae229d44f615bcb6ce5fa901ec2`؛ الأربع كانت SUCCESS.
- ثُبّت OpenTofu CLI في `.opentofu-version`، وأضيف `infra/opentofu/` بعقد منطقي محايد للمزود. لا توجد provider/resource/data/backend blocks.
- أضيف workflow مستقل لـ`fmt`, `init -backend=false`, `validate`, و`plan` محلي بلا provider أو credentials أو apply، مع guardrail يمنع تجاوز حدود الموافقة.
- CI الخاص بهذا الالتزام قيد الانتظار عند إنشاء هذا السجل؛ لا تُعلن 11C مكتملة قبل نجاحه.
- لم يتم اختيار مزود أو region أو budget، ولم يتم إنشاء resources أو state backend أو environment أو secrets أو registry أو deployment.
- 10B ما زالت `DEFERRED_BY_OWNER` حسب توجيه المستخدم؛ لا يُفعّل branch protection في هذه الشريحة.


## 16. Phase11C — تحقق CI للـprovider-neutral IaC — 26 نوفمبر 2026

- رأس `main`: `c709ba7a73aa9ab6d05aa1b6971e44b6912d97dc`. الفرع الوحيد المستخدم هو `main`.
- بوابات Docker [45756158476](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45756158476)، Security [45756158468](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45756158468)، Authentication [45756158528](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45756158528)، وPint [45756158555](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45756158555) جميعها SUCCESS على SHA نفسه.
- Docker: SQLite Feature 150/1,704 assertions؛ PostgreSQL Integration 31 passed/546 assertions مع optional skip واحد؛ S3Mock contract test 1/8؛ strict Pint، PostgreSQL restricted roles/migrations، non-root HTTP/liveness/readiness، وrollback rehearsal نجحت. وظيفة attest-release المنفصلة نجحت أيضاً.
- Authentication: SQLite 20/172 assertions وPostgreSQL 4/99 assertions — SUCCESS.
- Security: Gitleaks وComposer audit وفحص filesystem/image اكتملت؛ ملخص صورة الإنتاج Clean وبوابة fixable HIGH/CRITICAL نجحت. لا يعني ذلك أن تقارير Trivy الاستشارية خارج هذه البوابة غير موجودة أو أن كل أصناف المخاطر عولجت.
- Pint report: workflow SUCCESS، لكن خطوات Pint المعتمدة على PHP files المتغيرة كانت SKIPPED لعدم تغيير ملفات PHP؛ Docker strict Pint check نجح.
- IaC [45754424342](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45754424342) SUCCESS على `f95e361dc8ec2db4d605806ad54659085c38624a`: OpenTofu 1.13.10، guardrail، 18/18 regression cases، HCL format، init بلا remote backend، validate، وprovider-free plan. لا apply.
- مقارنة `f95e361...c709ba7` أعادت ahead_by=2، والملف الوحيد المتغير هو مواصفة Phase11 نفسها؛ لذلك لم تتغير ملفات `infra/opentofu/` أو workflow `iac-validation.yml` بعد تشغيل IaC المذكور، وتظل نتيجته صالحة لهذه الملفات على رأس main الحالي.
- لا يوجد فشل حالي في هذه البوابات يحتاج إصلاحاً. كانت هناك إخفاقات تاريخية في guard regression وتم علاجها؛ الاختبارات الحالية تشمل الحالات التي منعتها، وكل الحالات الـ18 نجحت.
- **الحكم:** نجاح فحوص الشريحة provider-neutral مثبت، لكن Phase11C لا تُغلق بعد؛ مواصفة المرحلة تشترط اعتماد provider/region/workload/cost قبل إنشاء واختبار adapter modules. Phase11D provisioning لم تبدأ ولا يجوز بدؤها دون موافقة صريحة. 10B ما زالت DEFERRED_BY_OWNER و`main.protected=false`؛ لذلك لا يبدأ 11B2.
- لم ينفذ OpenTofu apply، ولم يُنشأ remote state أو cloud resource أو account أو secret أو registry publication أو staging/production deployment. لم تُمَس قاعدة الإنتاج أو بيانات المستخدمين.
- الاستمرار من هذه النقطة: لا تعِد IaC scaffold أو guard tests؛ انتظر مدخلات provider/region/workload/retention/HA/RPO/RTO والميزانية، ثم نفّذ adapter modules مع versions مقفلة وخطة محلية قابلة للمراجعة، مع إبقاء موافقة apply منفصلة.

## تحديث الاستئناف — Phase08K وتصحيح الاعتماديات الأمنية — 26 نوفمبر 2026

- استؤنف العمل من `abe1b8a` دون إعادة المراحل السابقة؛ أضيف اختبار worker فعلي عبر database queue يتحقق من فشل transport المتكرر، retries، وثلاث استثناءات حتى dead-letter.
- أُصلح PSR-4 escaping في fixture قبل اعتماد الاختبارات، ثم عولجت 5 Composer advisories بترقية Symfony packages المتأثرة إلى `v8.1.12`.
- `composer audit` نجح بلا advisories؛ focused outbox suite: 16 tests / 119 assertions؛ full Docker SQLite Feature: 151 / 1,719؛ PostgreSQL: 31 / 546 مع optional skip واحد؛ S3Mock: 1 / 8.
- Docker/Auth/Pint/Security جميعها SUCCESS على `1e79bb3`. كان Docker baseline dispatch يتجاوز rollback والتوقيع مؤقتًا فقط لإعادة تأسيس هدف تراجع غير متأثر بالثغرات؛ هذا التغيير يعيد المسار الكامل ويحدد `1e79bb3` هدفًا سابقًا صالحًا ليُعاد بناؤه واختبار التحويل إليه على commit الحالي.
- Phase08 تبقى IN_PROGRESS لانتظار S3/mail/Push staging وسياسات retention/cost؛ لم يُفعّل مزود خارجي. Phase10B ما زالت DEFERRED_BY_OWNER كما هي.


## 23. Phase12 synthetic PostgreSQL backup/restore preflight — verified on main — 27 November 2026

- رأس `main` الذي اجتاز التحقق: `27cfcc9e577cca33c28e9845096a0c5564b02045`. لم ينشأ أي فرع جديد؛ GitHub refs أعاد `main` وحده.
- Docker Validation [45929855650](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45929855650): SUCCESS — وظيفة build/test 30/30 خطوة، ووظيفة trusted-main signing 17/17.
- Authentication Regression [45929855617](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45929855617): SUCCESS. Pint Format [45929855622](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45929855622): SUCCESS. Security [45929855730](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45929855730): SUCCESS — 12/12 خطوة.
- نجح PostgreSQL synthetic rehearsal: custom-format dump مشفر بـAES-256-CBC مع PBKDF2-HMAC-SHA256 (200,000 iteration)، وفك التشفير وتطابق SHA-256، والاستعادة إلى قاعدة اختبار منفصلة؛ تطابقت 3 accounts و4 media progress rows و2 sync events و10 constraints (بما فيها behavioral CHECK probes) والفهارس.
- تقرير الاستعادة الاصطناعية [artifact 15168436709](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45929855650/artifacts/15168436709) رُفع بنجاح (904 bytes؛ SHA-256 `2eb010768a7fbd2b89ca849babfc36fd5db546d8a556153e969c1f6edee0da7d`).
- Rollback rehearsal اجتاز liveness للصورة الحالية والقديمة، وأثبت HTTP 200 للمسار الحالي، وHTTP 502 بعد إيقاف candidate، ثم تحويل المرور بنجاح إلى rollback target. نجح التحقق من SHA-256 للصورة وملفات CycloneDX SBOM وrollback evidence قبل التوقيع.
- اكتملت 5 Sigstore attestations: [current provenance 72918520](https://github.com/m5ham3ds/RAVEN23-BACKEND/attestations/72918520)، [current SBOM 72918531](https://github.com/m5ham3ds/RAVEN23-BACKEND/attestations/72918531)، [rollback provenance 72918541](https://github.com/m5ham3ds/RAVEN23-BACKEND/attestations/72918541)، [rollback SBOM 72918554](https://github.com/m5ham3ds/RAVEN23-BACKEND/attestations/72918554)، [release manifest 72918567](https://github.com/m5ham3ds/RAVEN23-BACKEND/attestations/72918567).
- حزمة الإصدار [artifact 15168861287](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45929855650/artifacts/15168861287) رُفعت بنجاح (564,159,137 bytes؛ SHA-256 `e06ee520d6f31f2234cd6cf147117a41aad40823b8a0bad2f9608f13c39d647d`). لم تُنشر الصورة إلى registry؛ لا يعني artifact وجود deployment.
- **الحكم:** التحضير الاصطناعي 2.1 مكتمل ومثبت في CI فقط. تظل Phase12 `WAITING_DEPENDENCY` وتظل Phase13 مغلقة؛ يلزم إكمال 04–11، واعتماد المصدر والوجهة، ونسخة احتياطية فعلية واستعادة معزولة، وخطة الكتابات المتزامنة وموافقة cutover محددة. لا production DB/data/secrets، ولا migrations أو deploy أو DNS cutover أو cloud resources.

## 24. مزامنة شاملة مع رأس main وقرار تأجيل مزودي الخدمات — 27 نوفمبر 2026

- رأس `main` الحالي: `617ce7efd669b4d3af61c42f77b4cd1f986e3fae`؛ هو آخر commit اجتاز بوابات CI الأربع. المقارنة مع `27cfcc9` تبين أن commit الحالي توثيقي فقط، ولم يغير كود التطبيق أو IaC.
- Docker Validation [45936514582](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45936514582): SUCCESS؛ SQLite Feature 151/1,719، PostgreSQL 31/546 مع optional skip واحد، S3Mock 1/8، runtime/least-privilege/migration guards/backup-restore synthetic/rollback وevidence/signing نجحت؛ Build/test 30/30 والتوقيع 17/17.
- Authentication Regression [45936514610](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45936514610): SUCCESS؛ SQLite 20/172 وPostgreSQL 4/99.
- Security [45936514543](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45936514543): SUCCESS؛ Gitleaks/Composer/Trivy والبوابة القابلة للإصلاح HIGH/CRITICAL اجتازت.
- Pint [45936514597](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45936514597): SUCCESS؛ خطوات changed-PHP format skipped لعدم وجود ملفات PHP متغيرة؛ strict Pint ضمن Docker نجح.
- لقطة شجرة Git بعد إضافة تقرير المزامنة: 253 ملفًا و55 مجلدًا؛ `phases/` تضم 79 ملفًا (78 Markdown) بما فيها 45 تقريرًا؛ 23 migration؛ 42 ملف PHP للاختبارات؛ 6 workflows؛ branch listing يثبت `main` وحده.
- قرار المالك D-050/D-051: تأجيل جميع اختيارات مزودي الخدمات والمنصات والمناطق والتكاليف إلى ما بعد الانتهاء النهائي من خطة تطوير Backend بالكامل؛ لا تُفتح القرارات عند نهاية مرحلة منفردة. تستمر الأعمال المحايدة الآن وتبقى معايير القبول الخارجية مؤجلة. يشمل الاستضافة وقاعدة البيانات والتخزين والبريد وPush والدفع وregistry/secrets/identity/monitoring/DNS.
- تستمر الآن جميع أعمال code/API/schema/contracts/tests/CI والـprovider-neutral foundations والـsynthetic tests. لا provider SDK أو credentials أو موارد مدفوعة أو apply أو deployment قبل إعادة فتح القرار والموافقة المحددة.
- حالات المراحل لم تتغير إلى COMPLETE بسبب التأجيل: 04 PARTIAL؛ 08/09 IN_PROGRESS؛ 10B DEFERRED_BY_OWNER؛ 11C IN_PROGRESS على مستوى scaffold المحايد؛ 12 و13 WAITING_DEPENDENCY. راجع `MASTER_PLAN.md` و`DECISIONS.md` والقرار D-050.


## 25. Phase11 — التحقق الكامل من بوابات CI وتحديث حدّ الإغلاق — 27 نوفمبر 2026

- رأس main الذي اجتاز البوابات الخمس: 74f57a01c1475c66a32337dc6be549b187a23344. branch listing أعاد main وحده.
- Docker [46066319105](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/46066319105): SUCCESS؛ SQLite 151/1,719؛ PostgreSQL 31/546 مع optional S3 skip واحد داخل هذه المجموعة؛ S3Mock المنفصل PASS؛ runtime/non-root/health/TLS/queue-worker/PHP asset guards PASS؛ synthetic restore وloopback rollback PASS؛ trusted-main signing job SUCCESS.
- Authentication [46066319109](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/46066319109): SUCCESS — SQLite 20/172؛ PostgreSQL 4/99.
- Security [46066319068](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/46066319068): SUCCESS — Gitleaks/source scan/image scan وfixable HIGH/CRITICAL blocking gate؛ ملخص production image Clean.
- IaC [46066319030](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/46066319030): SUCCESS — 30/30 provider-neutral guardrails، fmt، init بلا backend، validate، provider-free plan.
- Pint [46066318988](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/46066318988): SUCCESS؛ changed-PHP steps skipped لعدم وجود PHP changes، وstrict Pint في Docker PASS.
- Attestations الحالية/التراجع/الـmanifest: [73274092](https://github.com/m5ham3ds/RAVEN23-BACKEND/attestations/73274092)، [73274098](https://github.com/m5ham3ds/RAVEN23-BACKEND/attestations/73274098)، [73274111](https://github.com/m5ham3ds/RAVEN23-BACKEND/attestations/73274111)، [73274117](https://github.com/m5ham3ds/RAVEN23-BACKEND/attestations/73274117)، [73274126](https://github.com/m5ham3ds/RAVEN23-BACKEND/attestations/73274126). Release bundle [15230897563](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/46066319105/artifacts/15230897563)؛ synthetic restore report [15230907253](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/46066319105/artifacts/15230907253).
- مقارنة 617ce7e...74f57a0: 80 commits ahead، لا تغييرات على app/routes/database/tests/config؛ التغييرات محصورة في inventories/docs/IaC guardrails/workflow path filters/.gitignore.
- تحديث الحالة: Phase11 لا تزال IN_PROGRESS؛ 11C provider-neutral slice PASS، لكن adapter modules و11B2 و11D–11F لا تغلق قبل قرارات D-050/D-051 و10B وموافقات staging/production. لا يتم اعتبار mock أو loopback rehearsal أو synthetic restore تكاملاً سحابياً حقيقياً.
- تقرير التفصيل: phases/reports/PHASE-11-CI-AND-PROVIDER-NEUTRAL-READINESS-2026-11-27.md.

## 27. Phase11 deferral and Phase12A entry — 28 November 2026

- استقر main على commit 46dd00bf9378436465bfec76fed4aaa1d8819ece، والفرع الوحيد في GitHub هو main.
- آخر baseline مكتمل التحقق قبل تغيير Phase12 هو dbd281c545f5a2da5a6816afccebd4d929a02b70، واجتازت عليه بوابات Docker/Auth/Security/IaC/Pint الخمس. لا تخلط هذه النتيجة مع commits Phase12 الأحدث التي تنتظر CI الخاص بها.
- Phase11 PAUSED/DEFERRED_BY_OWNER عند بوابات الاختيار الخارجي؛ لا تُحذف أعمالها، ولا تُحوّل إلى COMPLETE. كل خيارات hosting/database/storage/mail/Push/payment/registry/secrets/identity/monitoring/DNS/region/cost تظل مجمعة إلى نهاية خطة Backend.
- Phase12A بدأت بأعمال inventory والـsynthetic CI. أضيف scripts/postgres-full-schema-restore-rehearsal.sh وخطوة Docker workflow لإنشاء clone من قاعدة PostgreSQL المؤقتة بعد migrations، وأخذ custom-format encrypted dump ثم restore منفصل والتحقق من schema/data manifests.
- الاختبار الجديد على 46dd00b ينتظر نتائج CI؛ لا يُعد نجاحًا بمجرد إضافته. تقرير المرحلة يسجل نتيجة التشغيل بعد اكتمال البوابات.
- لا إنتاج: لا اتصال أو قراءة أو تعديل Neon/Render، لا production credentials، لا بيانات مستخدمين حقيقية، لا migration أو cutover أو routing/DNS change.
- Phase12B/12C تظل مؤجلة حتى إنهاء تطوير Backend المحايد، واعتماد الخدمات ومصدر/وجهة محددين، وbackup/restore حقيقي معزول وموافقة cutover مستقلة.


## 28. Phase12A — full-schema backup/restore PASS and data mapping — 28 November 2026

- **Current main:** \`72730281a6c96208979e4c8a1eaa46fbc723dcdd\`; branch listing يؤكد \`main\` فقط.
- **CI on current SHA:** Docker Validation #671 \`46077286759\` SUCCESS؛ Authentication Regression #293 \`46077286619\` SUCCESS؛ Security Scans #417 \`46077286662\` SUCCESS؛ Pint #415 \`46077286802\` SUCCESS.
- **IaC:** لم تتغير ملفات infra/OpenTofu بعد IaC Validation #31 \`46068443560\` على \`dbd281c545f5a2da5a6816afccebd4d929a02b70\`؛ 30/30 guardrails SUCCESS. لا يُنسب هذا الفحص إلى SHA مختلف.
- **Full-schema report:** artifact #15235408250، digest \`sha256:7cf5bf3ec6b5ce338e9c51e43a92fd7317e38339f41d4435e89b38a12cf91d05\`; GitHub artifact metadata is the authoritative exact digest. Run: https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/46077286759
- **Measured CI result:** 23 migration files = 23 migration ledger rows؛ 34 public tables؛ encrypted custom-format PostgreSQL dump round-trip checksum matched؛ restore target منفصل؛ table inventory/schema definitions/columns/constraints/indexes/sequence definitions/triggers/views/row counts/per-table content fingerprints كلها matched.
- **Evidence boundary:** source is disposable GitHub Actions CI database only. No production DB/secrets/data used or read؛ no cutover؛ source/target clone DBs dropped؛ artifact includes aggregate counts and hashes only, no row values.
- أضيفت \`phases/PHASE-12-DATA-MAPPING-AND-INTEGRITY.md\` لتوثيق mapping domains/invariants وحقول API export v3 والفجوات بين end-user export والـdatabase backup الكامل.
- Phase11 remains PAUSED/DEFERRED_BY_OWNER؛ Phase12 remains IN_PROGRESS in 12A only؛ 12B and 12C remain external/owner-approved gates.


## 29. Phase12A — مصدر التطبيق المرشح وفحص sequence-state — 28 نوفمبر 2026

- Flutter source evidence pinned to m5ham3ds/RAVEN23@387feafb4865d991223897088b82eacb7a42061a: legacy Firebase/Firestore collections، SQLite per-device files، LegacyFirebaseSession، وLaravel sync coordinator. لا يمثل هذا اتصالًا مباشرًا بخدمات Firebase أو إثبات source-of-truth.
- Firebase Authentication import remains a conditional blocker: the old PRD requires firebase_uid and Scrypt hash compatibility fields/parameters not defined in current Laravel migrations/auth support. لا تنفيذ حتى يعتمد Firebase مصدرًا.
- Docker #675 run 46078577654 full-schema restore step and evidence upload SUCCESS: report schemaVersion 2; 23 migration files/ledger rows; 34 public tables; 21 public sequences; sequence state last_value/is_called matched; schema/data/sequence manifests matched; production safety guards all true. Artifact #15236350311, SHA-256 907d099c910c463919fea0842a7b43f22723a356c9f756d304ec09ded778a0b6.
- Same SHA gates: Pint #419 46078577614 SUCCESS; Authentication #297 46078577591 SUCCESS; Security #421 46078577609 SUCCESS. Docker #675 remains IN_PROGRESS on previous-known-good image rollback/trusted-main signing at last poll. IaC #31 46068443560 SUCCESS on unchanged infra baseline dbd281c.
- Phase11 stays PAUSED/DEFERRED_BY_OWNER. Phase12 stays IN_PROGRESS at 12A; 12B/12C not authorized.


## 30. Docker #675 الإغلاق وإصلاح فشل sequence-state الوسيط — 28 نوفمبر 2026

- Docker Validation #675، run 46078577654، اكتمل SUCCESS على code SHA 6750eac566c513c4fc97951f1b80cb7f54cd0c0a، بما في ذلك job بناء/اختبار runtime وtrusted-main release evidence signing.
- Pint #419 run 46078577614 SUCCESS؛ Authentication Regression #297 run 46078577591 SUCCESS؛ Security #421 run 46078577609 SUCCESS.
- Docker #674 على SHA 2d57458141b554f94d2b9c3cc8d8e60c1122fb7a فشل في خطوة full-schema rehearsal تحديدًا. سجل الخطأ: scripts/postgres-full-schema-restore-rehearsal.sh: line 198: 2: parameter not set؛ كانت دالة sequence manifest تستخدم $2 دون أن يمرره caller، مع set -u.
- الإصلاح في 6750eac جعل اسم ملف SQL المؤقت مشتقًا من اسم قاعدة البيانات بدل الوسيط الغائب. Docker #675 أعاد الاختبار ونجح مع 21 sequence؛ sequence current values/is_called matched. لا يوجد فشل متبقٍ في بوابات #675.
- Artifact #15236350311، digest sha256:907d099c910c463919fea0842a7b43f22723a356c9f756d304ec09ded778a0b6. التقرير لا يحتوي row values؛ قواعد المصدر/الهدف المؤقتة حُذفت؛ لا production DB/data/secrets ولا cutover.
- IaC #31 لا تزال مرجع التحقق لطبقة infra التي لم تتغير منذ dbd281c؛ لا ندعي أنها أعيد تشغيلها على 6750eac.
- آخر تحديثات ما بعد runtime code SHA 6750eac وثائقية فقط على main؛ الفرع الوحيد هو main.


## 31. Phase12A — field mapping وplaylist/local queue gaps

- تمت مطابقة قواعد bookmark/recent/wellness/playlist المحلية مع API/controllers والجداول الحالية في خريطة البيانات.
- playlist local schema تحفظ source_provider/source_id/share_code/share_url؛ sync API الحالي لا يستقبلها ولا يعيدها. هذا contract gap مشروط بما إذا كانت حقولًا user-visible وليست local cache.
- queue المحلية من العمليات المعلقة مختلفة عن operation receipts/change logs في Backend. يجب حفظها وإعادة تشغيلها idempotently بعد اختيار وجهة معتمدة، وعدم إسقاطها عند الترحيل.
- owner_id المحلي للـwellness هو string namespaced؛ الخادم يحدد user_id من جلسة الحساب المصادق عليه. لا تنقل owner IDs عبر cast أو مطابقة اسمية.
- Phase12A تبقى IN_PROGRESS؛ لا يغير ذلك تأجيل 12B/12C.


## 32. Phase12A — تدقيق عقد Playlist import/sharing

- كود Flutter يحتوي حقول sourceProvider/sourceId/shareCode/shareUrl ويستدعي endpoints متوقعة لمشاركة القوائم والاستيراد.
- Backend الحالي لا يملك هذه routes ولا الأعمدة ولا response fields؛ \`POST /sync/playlists\` فقط. Client يوثق صراحةً أن import unavailable إن لم يقدم Backend endpoints.
- تم توسيع الفجوة إلى \`PLAYLIST_IMPORT_SHARING_BACKEND_CONTRACT_MISSING\`، وتتطلب مراجعة Phase06 قبل أي تنفيذ. هذا توثيق فقط، وليس تغييرا في API/schema.


## 33. Phase12A — retention and cursor portability rules

- Recently-watched tombstones: retention 90 days server/client; client full-pull cadence at least every 7 days. Offline devices beyond retention need reconciliation to avoid deleted-record resurrection.
- Wellness cursor is HMAC-SHA256 signed with APP_KEY and bound to user_id/since_revision/snapshot_revision/last_id; not portable across owner mapping or key change.
- Bookmark/playlist revisions, cursors, and local checkpoints must be re-established from target full snapshots; preserve pending operation IDs and server idempotency receipts rather than copying pagination state.
- لا توجد قياسات cohort للأجهزة غير المتصلة أو queue depth حاليًا؛ تبقى ضمن 12A acceptance design ولا تُختلق أرقامًا.


## 34. بدء Phase13A المحايدة بعد مراجعة CI — 28 نوفمبر 2026

- رأس main قبل تحديث هذا التوثيق: f46751768a4299aa08de221911343c2f2abb9520؛ الفرع الوحيد main.
- Docker #681 run 46080902419 SUCCESS؛ Security #427 run 46080902411 SUCCESS؛ Authentication #303 run 46080902380 SUCCESS؛ Pint #425 run 46080902461 SUCCESS.
- IaC workflow لم يعمل على هذا التحديث لأن مسارات infra/.opentofu-version/.gitignore/Workflow لم تتغير؛ آخر فحص صالح IaC #31 run 46068443560 SUCCESS مع 30/30. HTTP smoke workflow manual-only requires api_base_url، ولم يشغّل لعدم وجود URL staging معتمد.
- بدأ Phase13A design-only وفق D-053: runbooks وSLI/SLO/RPO/RTO/DR templates موثقة، دون numeric targets أو مزود أو خدمات خارجية. Phase12 تبقى IN_PROGRESS وPhase13B التشغيلية WAITING_DEPENDENCY.


## 35. Phase13A design baseline review — 28 November 2026

- راجعنا شجرة `phases/` كاملة على `main`: 86 entries تحت المجلد، منها 83 ملف Markdown و48 تقريرًا و18 مواصفة مرحلة؛ Git tree recursive غير مبتور.
- تم تدقيق مواصفات المراحل 00–13، والخطة الرئيسية والحالة والقرارات والجردات والسياسات وبروتوكول التنفيذ وقواعد المستخدم وجرد Workflows وتقارير Phase11/12/13 الأحدث. التقارير التاريخية بقيت كما هي.
- قورنت `6750eac566c513c4fc97951f1b80cb7f54cd0c0a` مع `4bf0535b587aeb6f8e7ca333224d3d8585716714`: سبعة commits، وجميع الملفات المتغيرة ضمن `phases/` فقط؛ لا تغييرات تطبيق أو routes أو migrations أو Docker أو workflows أو IaC في هذه الشريحة.
- تم التحقق من مراجع دليل Phase13A في المصدر: HealthController/routes، scheduler، Notification Outbox commands، private-media cleanup/config، queue-worker guards، وfull-schema PostgreSQL restore script.
- Docker #682 وSecurity #428 وAuthentication #304 وPint #426 على SHA واحد كلها SUCCESS. لا توجد إصلاحات CI مطلوبة.
- Phase13A design baseline موثق ومراجع؛ Phase13 العامة تبقى IN_PROGRESS. Phase12 تبقى IN_PROGRESS في 12A؛ 12B/12C وPhase13B لا تزال WAITING_DEPENDENCY/OWNER_APPROVAL. لا يُفتح تشغيل فعلي أو مزود خارجي بموجب هذا التقرير.
- التقرير التفصيلي: `phases/reports/PHASE-13A-DESIGN-BASELINE-CLOSEOUT-2026-11-28.md`.

## 36. Phase12A — مخازن الجهاز المحلية ودمج بيانات الضيف — 28 نوفمبر 2026

- تمت مراجعة RAVEN23 source على SHA `387feafb4865d991223897088b82eacb7a42061a`، ومقارنته مع main `51f12760cc4e06a5651f7e07dbd89f774bafece4`: commit واحد غيّر ملفي phases/README فقط؛ لا تغيير في كود SQLite أو sync.
- حُددت ستة ملفات SQLite: movies.db وtv.db وrecent_movies.db وrecent_episodes_v2.db وplaylists.db وraven23_wellness_v1.db. أول خمسة تستخدم owner-suffixed paths فقط عندما LibraryScope.enabled مفعّل؛ Wellness ملف واحد مشترك ومعزول بحقل owner_id.
- جرى جرد SharedPreferences namespace `flixquest.laravel.v1.` ومفاتيح bookmark known/deleted، وrecent/wellness cursors، وplaylist checkpoint، وguest claim/copy snapshots.
- **فجوة مفتوحة:** PlaylistStore.moveInto ينقل pending operations فقط ثم يمسح متجر الضيف. لا يثبت ذلك نقل confirmed lists/items أو source/share metadata. الاختبار الموجود يغطي queue-only transfer؛ ولا يوجد اختبار confirmed guest playlist state.
- **فجوة مشروطة:** bookmark known/deletion journals في SharedPreferences منفصلة عن جداول SQLite؛ لا تظهر خطوة صريحة لنقلها من guest إلى user scope. قد لا تؤثر في guest محلي بحت، لكن لا يمكن استبعادها قبل تحديد legacy/Firebase source.
- تم توثيق aggregate-only device preflight manifest المطلوب دون PII، مع إبقاء IDs/cursors/operation UUIDs داخل نسخ مصرح بها لاحقًا وليس في تقارير CI العامة.
- لا تغيير في RAVEN23 app repo أو Backend runtime/API/schema؛ لم يتم الوصول إلى ملفات أجهزة حقيقية أو بيانات مستخدمين أو قواعد production.
- التقرير: `phases/reports/PHASE-12A-DEVICE-LOCAL-STORES-AND-GUEST-MERGE-REVIEW-2026-11-28.md`.
## 37. Phase12A — owner-scope runtime وFirebase legacy re-key — 28 نوفمبر 2026

- الوضع الافتراضي غير المحلي يفعّل auth/ads/sync؛ buildInjector يفعّل LibraryScope عند تغيير owner. ملفات الحسابات تصبح owner-suffixed، بينما coordinator يسمح بالمزامنة فقط لـ user:<id>؛ guest يبقى local-only حتى تسجيل الدخول.
- FirebaseSessionBridge يستهدف تحويل user:<firebase uid> إلى user:<Laravel id>. callback الفعلي ينقل Wellness owner_id فقط، ولا يثبت نقل ملفات bookmark/recent/playlist أو مفاتيح المزامنة المرتبطة بالمالك القديم.
- اختبار Firebase bridge الحالي يستخدم fake callback ولا يختبر قواعد البيانات؛ كما أن POST /api/v1/auth/firebase/exchange غير موجود في Backend routes.
- هذا مانع قبول مشروط لlegacy Firebase accounts، وليس إثباتًا لفقد بيانات حقيقية. يجب إكمال عقد exchange/re-key واختبار نقل اصطناعي شامل قبل إغلاق 12A.

## تحديث Phase12A — مواصفة قبول دمج الجهاز ولقطة snapshot/delta — 28 نوفمبر 2026

- أضيفت `PHASE-12A-DEVICE-MERGE-AND-SNAPSHOT-ACCEPTANCE.md` بمصفوفة PL/BM/OWN/SNAP/DELTA لحالات guest confirmed playlists، bookmark journals، legacy Firebase owner re-key، tombstones، ACK/replay، وsnapshot consistency.
- هذه مواصفة تصميم فقط؛ لا توجد اختبارات جديدة ولا PASS لأي سيناريو فيها. Phase12A تبقى IN_PROGRESS.
- التغيير التالي الذي يتطلب كودًا هو في مستودع Flutter `m5ham3ds/RAVEN23`؛ لم يتم تعديله. Backend exchange route لا يزال غير موجود، وعقد playlist import/sharing يحتاج قرار Phase06.
- Phase12B/12C وPhase13B لا تزال محكومة بالاعتماديات/الموافقات السابقة.
- CI على رأس البداية `7070350`: Docker #685 وSecurity #431 وAuthentication #307 وPint #429 جميعها SUCCESS؛ التفاصيل في سجل GitHub Actions المرتبط بهذا SHA.

## Phase12A — legacy Firebase exchange contract review — 28 November 2026

- Added `PHASE-12A-FIREBASE-SESSION-EXCHANGE-CONTRACT.md` and its report. The design matches the Flutter call to `POST /api/v1/auth/firebase/exchange`, the expected session envelope, and terminal/retryable failure behavior.
- Confirmed Backend route and Firebase UID mapping are absent. The existing Google ID-token verifier is not suitable for Firebase Secure Token verification; `google_id` must not be repurposed.
- Identified an app-side retry gap if local owner re-key fails after the Laravel session is established. It requires a durable pending/completed migration state.
- Contract is design only. No route, migration, verifier, credential, Flutter change, or Firebase connection was added. Firebase source-of-truth and account-linking policy remain undecided.
- The full CI gates on baseline `be14f83` all passed: Docker #686, Security #432, Authentication #308 and Pint #430.

## Phase12A — Private media object integrity and migration contract — 28 November 2026

- تمت مراجعة جدول `user_media` وprivate object adapter وconfig وdelete/cleanup lifecycle واختبارات SQLite/PostgreSQL.
- أضيفت `PHASE-12A-PRIVATE-MEDIA-OBJECT-MIGRATION-AND-INTEGRITY.md` مع 16 حالة OBJ للتطابق بين metadata والـbytes، orphan/missing، checksum/size، idempotent copy، owner mapping، private access، delta/delete queue، وحماية الأدلة.
- المواصفة تصميم فقط: لم يُجر أي listing أو قراءة أو نسخ لملفات حقيقية، ولا يوجد إثبات لقرص/ bucket حي أو مزود نشط. لا يوجد manifest أو copy verifier للمهاجرات بعد.
- Phase12A تبقى IN_PROGRESS؛ Phase12B/12C تبقيان WAITING_EXTERNAL/OWNER_APPROVAL، وPhase13B تنتظر Phase12 COMPLETE.
- CI على baseline `72cebe7` نجحت بواباته الأربع: Docker #687، Security #433، Authentication #309، Pint #431.

## 39. Phase12A — initial private-media Backend synthetic acceptance — 29 November 2026

- Latest accepted SHA: `e17d2d0ee1735eed3ec86f8f3e465c1b534383d9` on `main`.
- All four gates succeeded on the exact SHA: Docker #705 (run `46202801788`), Pint #449 (`46202801735`), Authentication #327 (`46202801789`), and Security #451 (`46202801743`). No failure required a rerun or source fix in this final CI pass.
- Docker #705: Feature suite 178 passed/1,945 assertions; PostgreSQL Integration suite 33 passed/587 assertions, including both new `PostgresPrivateMediaMigrationJournalTest` cases. Two S3-specific tests were intentionally skipped in the PostgreSQL-only command and separately passed against the disposable S3Mock service (2/15 assertions).
- New PostgreSQL journal tests passed: ordered upload/delete event capture and delta replay with pending-delete queue detection; transactional rollback restored the journal high-water revision and event inventory.
- Synthetic PostgreSQL backup/restore passed with 3 accounts, 4 media records and 2 events; the encrypted custom archive round-trip checksum matched and a separate disposable target matched the source. Full-schema restore matched 24 migration ledger entries, 36 public tables and 22 sequence states, including `last_value/is_called`; row values were not included in evidence.
- Runtime smoke and isolated rollback passed. Rollback evidence recorded current route HTTP 200 → simulated failure HTTP 502 → previous known-good route HTTP 200. No registry push or deployment occurred.
- Trusted-main signing job succeeded: provenance and SBOM attestations for both tested and rollback images, signed immutable release manifest, final checksums, and upload of release artifact #15285884595. Synthetic restore evidence artifact #15286198407 is retained through 28 December 2026.
- Security scanning passed Gitleaks, source filesystem checks, production image vulnerability/misconfiguration scan, and the fixable HIGH/CRITICAL policy gate.
- Privacy boundary preserved: S3 testing used disposable S3Mock bucket `raven23-ci`; PostgreSQL backup/restore used disposable CI databases and synthetic rows only. No real bucket, current production disk, production database, production credential, live source/target inventory, data cutover, deployment, or source cleanup was accessed or performed.
- This closes the Backend/private-media synthetic acceptance slice only. Phase12A overall remains IN_PROGRESS: device merge/confirmed guest playlist, bookmark journals, cross-store owner re-key, and legacy Firebase owner re-key/exchange acceptance remain open. Next permitted work is to continue those provider-neutral Phase12A criteria in their owning Flutter/Backend scopes. Phase12B/12C remain WAITING_EXTERNAL/OWNER_APPROVAL; Phase13B remains blocked until Phase12 COMPLETE and the required separate approvals.

## 40. Phase12A — supplemental account-media deletion journal acceptance — 29 نوفمبر 2026

- **الالتزام:** `7676cf651891a40258bdcb83ce380b66ef6ddd91` على `main`.
- **نطاق التغيير:** اختبار واحد في `tests/Feature/UserMediaTest.php` يرفع ملفين اصطناعيين ثم يحذف الحساب؛ يثبت upsert/upsert/delete/delete revisions 1–4، وجود حدث حذف لكل UUID، حذف metadata، وجدولة مهمتي cleanup.
- **بوابات CI على SHA نفسه:** Docker #711 SUCCESS؛ SQLite Feature 178/1,957؛ PostgreSQL Integration 33/587 مع تخطي اختباري S3 في هذا التشغيل؛ S3Mock المنفصل 2/15. Authentication #333 وSecurity #457 وPint #455 كلها SUCCESS.
- **النطاق لم يتوسع:** لا route أو schema/API contract جديد، ولا تغيير لتفعيل Journal الافتراضي (ما زال false)، ولا وصول إلى production أو ملفات حقيقية.
- **تقرير التدقيق والمزامنة:** `phases/reports/PHASES-FULL-AUDIT-AND-REPORT-SYNC-2026-11-29.md`.
## 41. توثيق بوابات مزامنة phases — 29 نوفمبر 2026

- documentation commit: `429a69c4da6d46b0affd116662285a4aa3fdd8b4`.
- Docker #712: SUCCESS، 31/31 validation/signing steps across the build and trusted-main jobs؛ SQLite 178/1,957؛ PostgreSQL 33/587 (2 S3-specific tests skipped in PostgreSQL-only command)؛ S3Mock 2/15 منفصلة.
- Security #458: SUCCESS 12/12؛ Authentication #334: SUCCESS 12/12؛ Pint #456: SUCCESS. خطوات Pint الخاصة بتنسيق PHP skipped لأن commit توثيقي لا يغير PHP.
- Full-schema restore matched 24 migrations, 36 public tables, and 22 sequences. Artifacts: release bundle #15318945949 and synthetic restore #15318332534.
- تم تحديث فهرس الشجرة بعد إضافة تقرير المزامنة: 279 tracked files، 94 تحت phases، 55 تقريرًا.

## 42. Phase06 follow-up / Phase12A playlist-sharing progress — 29 November 2026

- **Implementation and contract SHA:** `00f809bbad92c6a0709e159802cd8db0bd0c05b5`.
- **Feature:** owner-only `PUT /api/v1/playlists/{playlist}/sharing`; public `GET /api/v1/shared-lists/{code}`; unique stable `fq-[A-Z0-9]{10}` code; public/private state; code retention on revocation; public URL base independent from the API server hostname; revision/change-stream update for cross-device sync.
- **Schema:** migration `2026_11_29_000021_add_public_sharing_to_user_playlists.php` adds `is_public=false` and nullable unique `share_code`; no production migration was run.
- **API:** manifest is now 41 routes. `contracts/api-v1.json`, `contracts/API-V1.md`, and `ApiV1ContractTest` were synchronized.
- **CI on the exact implementation/contract SHA:** Docker #716 SUCCESS (31/31 validation steps and trusted-main signing 17/17); SQLite Feature 181 passed/2,017 assertions; PostgreSQL Integration 34 passed/605 assertions with two S3-specific skips in that PostgreSQL-only invocation; separate S3Mock 2 passed/15 assertions. Security #462, Authentication #338, and Pint #460 SUCCESS.
- **Repair applied:** first feature attempt exposed a test-harness Authorization header persisting between requests, not an application authorization defect. The unauthenticated test now sends an explicitly invalid bearer token; the corrected SHA passed all four gates.
- **Boundaries:** playlist import remains unimplemented; Firebase exchange remains design-only; no Flutter files, provider credentials, production DB, real buckets, or production rows were accessed. Phase12A remains IN_PROGRESS; 12B/12C and 13B stay gated.


## 43. Phase12–13 Backend-only scope audit and repository boundary — 30 November 2026

- Baseline reviewed: `main` at `e061c24ae62979e1962bd2023a5aa9b8531c7b88`; GitHub branch refs returned `main` only.
- The latest head's parent comparison shows one documentation-only change to `phases/API_CONTRACT_INVENTORY.md`; no runtime/API/migration/test code changed in that commit.
- Exact-head CI: Docker #718, Security #464, Authentication #340, and Pint #462 all SUCCESS.
- Backend-owned provider-neutral Phase12 work accepted by existing evidence: private-media synthetic migration/integrity (including account-deletion journal regression) and public/private playlist sharing. Phase13A design baseline is reviewed; it is design-only and retains TBD operational values.
- Phase12A is not COMPLETE: guest/device merge, bookmark journals, and cross-store owner re-key require app-local acceptance; Firebase exchange awaits explicit identity/project/revocation decisions; playlist import awaits an approved API contract.
- Per owner decision D-054, do not open, inspect, search, read, fetch, modify, test, or otherwise interact with `m5ham3ds/RAVEN23` until the owner explicitly reopens it. This includes read-only review.
- Phase12B/12C and Phase13B retain their external/provider/owner-approval gates. No provider, account, credential, production source/target, real backup/restore, cutover, monitoring integration, or deployment was used.
- Full details and acceptance matrix: `phases/reports/PHASE-12-13-BACKEND-ONLY-SCOPE-AUDIT-2026-11-30.md`.


## 44. D-055 — اعتماد AWS Free Plan كأول هدف اختبار مؤقت — 1 ديسمبر 2026

- تم التحقق من خدمة Render القديمة عبر لوحة الخدمة: autoDeploy=no وautoDeployTrigger=off، والخدمة لا تزال not_suspended وعلى Free plan. لم يتم إيقافها أو حذفها أو تغيير إعداداتها الأخرى.
- فُحص GitHub قبل المزامنة: main هو الفرع الوحيد عند c66e00390e0ce6ddaa2a3f3580b85303ee6d0795؛ لم يتغير baseline أثناء التحقق.
- اعتماد الخطة لا يعني إنشاء AWS account أو أي مورد أو secret أو تشغيل apply/deploy. لا بيانات إنتاج في التجربة.
- D-055 يسمح بالتحضير/الاختبار المحدود لـAWS؛ لا يلغي D-050/D-051 للخدمات الأخرى. Oracle مستبعد، Render ليس هدفاً مستقبلياً، وD-054 يحظر أي تعامل مع مستودع التطبيق الأساسي.
- التالي: Stage1 coupling audit داخل Backend، ثم Stage2 portable adapter test harness. بعد ذلك فقط Stage3 eligibility preflight بقيادة المالك. Phase12 وPhase13 وحواجز 10B تبقى كما هي.

## 45. Stage1/Stage2 — تدقيق القابلية للنقل وقبول مجموعة الاختبارات — 1 ديسمبر 2026

- Stage1 PASS على commit `f836452cb52d54f7ea1f058519c5c1c4a26afc3d`: تمت مراجعة 54 ملفاً في `app/` وطبقات runtime/config/IaC/CI. لا يوجد coupling لمزود الاستضافة داخل Domain/API. المخلفات الاختيارية موثقة: AWS_* في تهيئات SQS/DynamoDB/SES، fallback توافق S3، وإجراء تمرير DB_MIGRATION_URL إلى DB_URL لمهمة migration المنفصلة.
- Stage2 PASS على مجموعة الاختبارات الحالية: local private storage وS3Mock، PostgreSQL app/migration roles، database queue/cache، array/log mail، Push fakes، OCI image provenance/rollback، وOpenTofu guardrails. لا يثبت ذلك AWS/S3/SES/Push/CloudWatch live.
- جميع بوابات SHA `f836452` ناجحة: Docker #723 (31/31 + 17/17 evidence/signing)، Authentication #345، Security #469، Pint #467.
- التالي Stage3: المالك يتحقق بنفسه من أهلية حساب AWS Free Plan والمنطقة والخدمات وIAM/OIDC. لا موارد في هذه المرحلة ولا معلومات دفع/OTP/أسرار في المحادثة.
- لم يتم إنشاء AWS account أو موارد، ولم يتم تشغيل `tofu apply` أو نشر/تغيير DNS. Render القديم ما زال عاملاً مع Auto-Deploy متوقف. D-054 نافذ، وmain هو الفرع الوحيد.


## 46. D-056/D-057 — توحيد المرشح الاقتصادي وقاعدة الاستبدال المستقل — 3 ديسمبر 2026

- D-056 هو اتجاه التقييم الحالي: Render لتشغيل API، Neon لـPostgreSQL، وCloudflare R2 لتخزين الكائنات الخاصة. لا يعني اعتمادها كوحدة مترابطة.
- أضاف D-057 شرطاً معمارياً دائماً: يمكن استبدال أي خدمة خارجية منفردة أو استبدال جميع المزودين دون إعادة كتابة منطق Domain أو تغيير عقود API بسبب هوية المزود.
- تم إنشاء `PROVIDER-PORTABILITY-AND-INDEPENDENT-SWAP-PLAN.md` لتوثيق حدود الخدمات وعقودها ومعايير portability/exit والاختبارات المطلوبة.
- Stage1/Stage2 السابقة تحفظ كأدلة portability محايدة؛ AWS-first Stage3–Stage9 ليست المسار النشط بعد D-056 ولا تنشئ أي حق في AWS provisioning.
- لا provisioning أو secrets أو paid upgrade أو deployment أو real data migration أو cutover. D-054 وmain-only باقيان نافذين.

## 47. Neon — إتاحة فرع production ومراجعة مخطط القراءة فقط — 3 ديسمبر 2026

- كان فرع Neon الافتراضي `production` بحالة `archived`. وثائق Neon تذكر أن الأرشفة تلقائية بعد عمر الفرع وعدم الوصول إليه، وأن أول وصول/استعلام يعيد إلغاء الأرشفة تلقائياً.
- بعد فحص catalog للقراءة فقط، أعاد فحص الفرع حالته `ready` وأظهر Compute للقراءة/الكتابة بحالة `active`. لم ينشأ فرع بديل.
- خطة المؤسسة Free؛ لا يمكن تعطيل الأرشفة التلقائية بالكامل على Free. حماية الفروع لمنع الأرشفة متاحة في الخطط المدفوعة وفق وثائق Neon. لم تتم ترقية الخطة أو تغيير حماية الفرع.
- مشروع `raven23-database` يستخدم PostgreSQL 18 في `aws-us-west-2`. ظهر 10 public tables و9 migration ledger rows؛ أحدثها `2026_11_21_000005_reconcile_guest_account_flag`.
- مستودع `main` يحتوي 25 ملف migration. من سجلات Neon التسعة، ثمانية فقط تطابق أسماء ملفات موجودة حالياً، وسجل قديم واحد (`2026_11_18_153036_create_personal_access_tokens_table`) لا يقابله ملف في `main`. توجد 17 migration حالية غير مسجلة. هذا schema drift blocker؛ لا تشغيل migrations أو ربط إنتاج قبل reconciliation.
- لم نقرأ بيانات المستخدمين أو قيم connection strings/secrets، ولم ننفذ DDL/DML أو migrations. لم يتم التحقق من أن Render يشير إلى هذا المشروع لأن قيمة السر لم تُقرأ.
- التفاصيل وحدود الفحص وخطوات reconciliation في `reports/NEON-PRODUCTION-BRANCH-AND-SCHEMA-READINESS-2026-12-03.md`.


## 48. تصحيح عدّ migrations وإضافة تمرين Neon legacy على PostgreSQL 18 — 3 ديسمبر 2026

- صحح التدقيق الحسابي لتعارض migrations: 25 ملفاً في `main`، منها 8 مسجلة في Neon، و17 غير مسجلة، مع سجل تاريخي واحد زائد في Neon باسم `2026_11_18_153036_create_personal_access_tokens_table` لا يقابله ملف حالي. المتوقع بعد تطبيق الـ17 مرة واحدة: 26 ledger rows مع الاحتفاظ بالسجل التاريخي.
- أكد الفحص الوصفي أن Neon يحتوي بالفعل على أعمدة users الحالية الأساسية، وعلى أعمدة Sanctum device metadata والفهارس؛ لا يزيل ذلك الحاجة إلى فحص row-level/backfill والقيود.
- أضيف `scripts/postgres-neon-legacy-migration-rehearsal.sh` وPostgreSQL 18 service معزول في Docker CI لإنشاء قاعدة مؤقتة تحاكي schema/ledger Neon باستخدام صفوف اصطناعية فقط، وتشغيل الـ17 migration والتحقق من backfills والحفاظ على token/session/cache/job والسجل التاريخي، ثم التأكد من أن تشغيل migrate ثانٍ لا يغير السجل.
- هذا تمرين CI محايد وليس اتصالاً بقاعدة Neon ولا نسخة من بيانات مستخدمين. قبول الاختبار معلق حتى انتهاء Docker CI على رأس التغيير الجديد. لا production migration أو snapshot أو role أو connection string أو secret أو deploy.
- لم نتمكن بعد من فحص Render connection metadata لأن MCP لا يملك workspace محدداً. قائمة مساحات العمل أعادت `My Workspace` فقط؛ يلزم تحديد المالك للمساحة قبل استدعاء أدوات Render المقيدة بها.


## 49. Neon PostgreSQL 18 rehearsal accepted; Render connection identity matched — 3 ديسمبر 2026

- أصلح الالتزام `c3c885dd6c1df526882aa6de735135df366070df` تمرير STDIN إلى `psql` في `postgres-neon-legacy-migration-rehearsal.sh` عبر `docker run -i`. كان فشل التشغيل السابق بسبب عدم تمرير here-document إلى عميل PostgreSQL، وليس بسبب migration.
- Docker #737 وSecurity #483 وAuthentication #359 وPint #481 على SHA نفسه: جميعها SUCCESS. Docker validation أكمل 32/32 خطوة، وtrusted release evidence أكمل 17/17، بما فيها SLSA provenance وSBOM والتوقيع والتحقق من manifest.
- تمرين Neon-shaped PostgreSQL 18 نجح: 17 migration حالية تطبقت على قاعدة CI مؤقتة، والسجل التاريخي الزائد بقي محفوظاً، ونجا الحساب/التوكن/الجلسة/cache/queue الاصطناعي، ثم نجح تشغيل migrate الثاني دون تغييرات إضافية.
- قدم المالك URI الخاص باتصال Render لأغراض مطابقة الهوية. مطابقة المضيف والـendpoint تؤكد مشروع `raven23-database` (`old-forest-30208548`) وendpoint `ep-ancient-tooth-akl75f7y` والفرع `br-lively-sound-ak7ixm0b` وقاعدة `neondb` في `aws-us-west-2`. لم يتم استخدام كلمة المرور أو إجراء live SQL/authentication.
- توجد نقطة تحقق pooler: metadata الخاصة بالـendpoint تعيد `pooler_enabled=false` مع أن hostname المقدم يستخدم `-pooler`؛ يلزم التأكد من وضع الاتصال في Neon Console قبل اعتماد هذا الجزء.
- اسم الدور الوارد هو `neondb_owner`; يجب ألا يكون دور تشغيل API طويل العمر. يلزم فصل `DB_URL` لدور تطبيق محدود الصلاحيات عن `DB_MIGRATION_URL` لدور migration مخصص. تم التنبيه إلى تدوير كلمة المرور المكشوفة وتحديث Render secret دون نشر القيمة في Git.
- خدمة Render `RAVEN23-BACKEND` موجودة في `My Workspace`، مرتبطة بالمستودع والفرع `main`. Auto-Deploy متوقف؛ لم يحدث deploy أو تغيير إعدادات أو متغيرات.
- لا إغلاق لـPhase12A ولا فتح migration حقيقي: ما تزال اختبارات client-local device/guest merge وbookmark journals وowner re-key/Firebase exchange خارج backend scope. 17 migrations غير مسجلة في Neon ما زالت تتطلب نسخة احتياطية مشفرة ومجربة واستعادة معزولة ومقارنة بيانات وموافقة صريحة قبل التنفيذ.


## 50. مراجعة CI النهائية وتحديد بوابة الانتقال التالية — 3 ديسمبر 2026

- تم التحقق من رأس `main` على `ac4d262e6652894e96cc6edb13085aabc8131e28`؛ branch listing يعيد `main` فقط، وGitHub PR listing لا يعيد PRs مفتوحة.
- Docker #738: job التحقق الأساسي SUCCESS، 32/32 خطوة؛ trusted-main release evidence SUCCESS، 16/16 خطوة. تمرين PostgreSQL 18 Neon-shaped، encrypted backup/restore، full-schema restore، restricted-role checks، isolated rollback، build provenance/SBOM والـmanifest الموقّع كلها PASS.
- Security #484: 12/12 SUCCESS؛ Authentication #360: 12/12 SUCCESS؛ Pint #482: SUCCESS (تخطي formatter steps الخاصة بالـPHP عند عدم وجود PHP files متغيرة؛ Docker strict Pint يبقى ضمن #738).
- الشجرة على SHA المراجع: 290 tracked blobs، 55 مجلداً، و101 ملفاً تحت phases منها 60 تقريراً، و25 migration، و6 workflows، و47 PHP test files؛ recursive tree أعاد `truncated=false`.
- لا توجد مرحلة Backend runtime جديدة يمكن فتحها بأمان اعتماداً على CI وحده: 12A تنتظر اعتماد client-local device/guest merge وowner re-key المحظور بموجب D-054، وقرارات Firebase وplaylist import. 12B/12C تنتظر source/target backup/restore والموافقة؛ 13A تصميم مكتمل و13B تنتظر Phase12 وقرارات الخدمات.
- الإجراء التالي المسموح هو استئناف العمل فور فتح المالك للعائق المعني أو اعتماد سياسات الهوية/الاستيراد/المصدر والوجهة. لا ينشأ فرع جديد، ولا يتم الوصول إلى مستودع التطبيق، ولا يتم تشغيل migration حقيقي أو تغيير secrets/deploy خلال هذا التحقق.


## 53. مزامنة شاملة للمصدر وملفات phases وتقييم الجاهزية — 8 ديسمبر 2026

- رأس `main` الذي تمت مراجعته: `3511b279a1f39a3adc4901e018fae5c819f8172d`؛ الفرع الوحيد `main`، ولا توجد PRs مفتوحة؛ Git recursive tree `truncated=false`.
- بوابات CI الأربع على SHA نفسه: Docker #745، Security #491، Authentication #367، Pint #489 — جميعها SUCCESS. Docker #745: SQLite Feature 181/2,017؛ PostgreSQL Integration 34/605 مع تخطي حالتي S3 ضمن مجموعة PostgreSQL؛ S3Mock منفصل 2/15؛ Neon-shaped PostgreSQL 18 rehearsal وsynthetic encrypted/full-schema backup/restore وnon-root runtime وisolated rollback PASS.
- جرد الشجرة قبل إضافة هذا التقرير: 292 blobs، 55 مجلداً، 103 ملفات تحت `phases/` منها 60 report، 25 migration، 6 workflows، 26 Feature و15 Integration و5 Fixtures.
- تم تحديث الفهارس العليا وFeature Matrix وWorkflow Inventory وAPI/Database inventories لتعكس SHA/CI الحالي، مع وسم مراجع Android بأنها تاريخية وعدم إعادة فحص مستودع التطبيق وفق D-054.
- تظل المراحل 00–03 و05–07 COMPLETE؛ Phase04 PARTIAL؛ Phase08/09/10/12/13 IN_PROGRESS؛ Phase11 PAUSED/DEFERRED؛ Phase14/15 PROPOSED / ENTRY BLOCKED. لا تتغير حالات المراحل بسبب هذه المزامنة التوثيقية.
- الحكم: Backend جاهز للتطوير والاختبارات المحلية/المعزولة، لكنه غير معتمد للاستخدام اليومي المستضاف أو الإطلاق العام قبل معالجة مخطط قاعدة الإنتاج والتخزين الدائم والمتوافق والبريد/المصادقة الحقيقية والنشر والتعافي والسعة.
- التقرير الكامل: `phases/reports/PHASES-FULL-PROJECT-AND-READINESS-SYNC-2026-12-08.md`.
- لم يُنفذ deploy أو production migration أو secret/DNS/provider change أو كتابة في قاعدة بيانات حقيقية.


## 54. قبول القسم A وبدء القسم B — 9 ديسمبر 2026

- تم اعتماد القسم A على SHA `740d21825a7918853908af63a479d64f9e14eeb7`: Docker #750، Security #496، Authentication #372، Pint #494 جميعها SUCCESS. وظيفة trusted-main release evidence داخل Docker نجحت أيضاً.
- تقرير إغلاق A: `reports/PRELAUNCH-SECTION-A-CLOSEOUT-2026-12-09.md`. بقيت Phase08 IN_PROGRESS لأن اختبار مزود التخزين الحقيقي والبريد/Push والاحتفاظ/التكلفة خارج CI.
- بدأ القسم B — Identity & Account Recovery بأعمال مستقلة عن provider approval: fail-closed action URL validation، retryable Google verifier dependency failures، واختبارات Google identity conflict/claim trust. كشف Authentication #373 تداخلاً بين fixture الجديد وسقف التسجيل، وتم عزل fixture إلى طلبين فقط مع فحص صيغ الروابط مباشرة دون تغيير rate-limit؛ إعادة CI مطلوبة على الالتزام الإصلاحي.
- Firebase exchange لا يُنفذ حتى اعتماد قرارات project/tenant، UID mapping، unknown-user/link policy، revocation/disabled-user check وruntime credentials وفق D-050/D-051 وملف Phase12A Firebase contract.
- لا provider credentials أو secrets أو production DB writes أو external mail/Google staging أو deploy. `main` هو الفرع الوحيد وD-054 مستمر.


## تصحيح Pint للقسم B — 9 ديسمبر 2026

- على الالتزام `5f3b2a8803ce889bdca110b8acd28599540916ce` نجحت Authentication #375 وSecurity #499، وفشلت Docker #753 وPint #497 عند فحص التنسيق فقط.
- اختبارات Docker الوظيفية قبل خطوة Pint نجحت: 188 Feature tests / 2062 assertions، وS3Mock 2 tests / 13 assertions.
- سبب الفشل في `AuthLifecycleTest.php`: style issue من `class_definition` وfully-qualified names في test helper الجديد. تم إصلاح صياغة anonymous class واستبدال الأسماء الكاملة بـimports.
- جميع البوابات الأربع ستعاد على الالتزام الإصلاحي؛ القسم B لم يُغلق بعد.

## 55. قبول القسمين B وC على Backend CI وبدء القسم D — 10 ديسمبر 2026

**رأس main المقبول:** 05f7af0f3f1254f488bca87fe95f4f3cc2a5cf4e (main فقط).

### بوابات CI على الالتزام الواحد
- [Docker #759](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/48420690219) — SUCCESS؛ جميع خطوات بناء الصورة والاختبارات والتمارين والـrollback وأدلة الإصدار ناجحة.
- [Security #505](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/48420690142) — SUCCESS؛ Gitleaks وsource scan وproduction-image scan وHIGH/CRITICAL gate ناجحة.
- [Authentication #381](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/48420690336) — SUCCESS؛ SQLite وPostgreSQL lifecycle ناجحان.
- [Pint #503](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/48420690349) — SUCCESS؛ changed PHP files اجتازت Laravel Pint.
- trusted-main signing job داخل Docker #759 اكتمل، بما فيه SLSA provenance وSBOM للصورة وصورة rollback وimmutable signed release manifest. هذه artifacts من CI، وليست registry publication أو deployment.

### نتيجة القسم B
- تم قبول شريحة Backend المحايدة: auth action URLs fail-closed، Google verifier dependency outage قابل لإعادة المحاولة (503/Retry-After)، identity conflict/claim trust، واختبارات regression لتسجيل الدخول المتكرر.
- Docker Feature suite: 188 passed / 2,070 assertions. Authentication #381 اختبر دورة البريد/Google/guest على SQLite وPostgreSQL. لا تغيير في rate limits.
- Firebase exchange وGoogle Android E2E والبريد الخارجي تبقى DEFERRED_BY_OWNER / WAITING_EXTERNAL؛ Phase04 العامة PARTIAL.

### نتيجة القسم C — synthetic database and migration integrity
- Neon-shaped PostgreSQL 18 rehearsal نجح: 25 migration file، و9 legacy ledger rows اصطناعية (8 current + historical row واحد)، 17 migration معلقة طُبقت؛ final ledger 26 rows، historical row بقي محفوظاً، وبيانات account/session/cache/queue/profile/preferences/device الاصطناعية بقيت سليمة. إعادة migrate ثانية قالت Nothing to migrate.
- encrypted backup/restore نجح: custom-format dump، AES-256-CBC مع PBKDF2-HMAC-SHA256/200,000 iterations، checksum round-trip؛ 3 accounts و4 media و2 events، و10 constraints تشمل behavioral CHECK probes، والفهارس والبصمات متطابقة بعد الاستعادة.
- full-schema restore نجح: تطابق migration ledger ومخزون الجداول وتعريفات المخطط وحالة sequences وعدد الصفوف وبصمات كل جدول.
- PostgreSQL integration suite: 34 passed / 605 assertions، مع تخطي اختباري S3-specific في هذا suite؛ اختبارات S3Mock المنفصلة نجحت 2/13 assertions. full-schema rehearsal suite: 181/2,017.
- artifact تقارير الاستعادة: [Phase12 synthetic restore evidence](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/48420690219/artifacts/16340894583). حزمة release evidence: [signed release bundle](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/48420690219/artifacts/16341158898).

**حد الإثبات:** هذه rehearsals داخل قواعد GitHub Actions المؤقتة وبيانات اصطناعية فقط. لا قراءة/كتابة/backup/restore أو migrations على Neon production؛ P0-02 يبقى HOLD حتى توثيق المصدر/الوجهة والتسوية الفعلية والموافقة المباشرة. Phase12A ككل لا تزال IN_PROGRESS بسبب device-level snapshot/ACK/conflict/cursor وFirebase/playlist gaps.

### الخطوة التالية
بدأ القسم D — Sync, Snapshot & Contracts ضمن Backend فقط: تدقيق ثبات snapshot وACK/replay وdelta ordering/idempotency/conflict/cursor invalidation في Controllers/Services/Integration tests. لا تغيير في مستودع RAVEN23 app بموجب D-054، ولا endpoints أو schema جديدة قبل إثبات gap وعقده.

## 56. بدء تدقيق القسم D — Sync, Snapshot & Contracts — 10 ديسمبر 2026

- تقرير التدقيق: `phases/reports/PRELAUNCH-SECTION-D-SYNC-SNAPSHOT-CONTRACT-AUDIT-2026-12-10.md`.
- تمت مراجعة Bookmark/Playlist/Preference/RecentlyWatched/Wellness sync controllers، migrations وFeature/PostgreSQL tests، إضافة إلى PrivateMediaMigrationSnapshotService/Journal.
- **المثبت:** per-domain owner revisions، replay receipts/operation hashes في عدة نطاقات، tombstones، high-water paging في playlists/bookmarks، وHMAC owner/snapshot-bound Wellness cursor.
- **الفجوات الموثقة:** لا global six-store snapshot epoch/write barrier أو device manifest/durable per-device ACK؛ Bookmarks/Playlists تستخدم cursors عددية غير موقعة؛ RecentlyWatched يعتمد على client full-pull cadence قبل tombstone purge 90 يوماً دون server retention floor؛ pull RecentlyWatched غير مقسم إلى صفحات؛ domain contracts غير موحدة.
- لا code/API/schema change في هذه الشريحة. أول إجراء تالي D1 هو تثبيت contract proposal مع التوافق قبل أي تنفيذ. D-054 يمنع تعديل Flutter؛ 12A تبقى IN_PROGRESS و12B/12C/13B gated.

## 57. D1 contract proposal draft — 10 ديسمبر 2026

- المسودة: phases/reports/PRELAUNCH-SECTION-D1-SYNC-CONTRACT-PROPOSAL-2026-12-10.md.
- تقترح v2 اختيارياً للـsigned owner/domain/snapshot cursor، per-device ACK، retention floor/full-resync، وbounded RecentlyWatched pull مع إبقاء v1 كما هو خلال الانتقال.
- المسودة NOT APPROVED FOR IMPLEMENTATION؛ تحتاج قرارات owner حول device identity، expiry/retention، ACK/full-resync semantics، وD-054 قبل أي تعديل runtime/schema/routes.


## 58. D2 — تدقيق سلامة مؤشرات Bookmarks وPlaylist — 10 ديسمبر 2026

- تقرير التدقيق: `reports/PRELAUNCH-SECTION-D2-CURSOR-SAFETY-READINESS-2026-12-10.md`.
- التحقق الساكن كشف أن cursor العددي في Bookmarks وPlaylist غير مربوط بالمالك/النطاق/نافذة revisions. استعلامات القراءة نفسها ما زالت owner-scoped، لذلك لم يُثبت تسريب بيانات؛ لكن إعادة استخدام cursor مرتفع من حساب آخر قد تتجاوز تغييرات المالك الحالي بصمت.
- الجداول تستخدم auto-increment IDs؛ Bookmark query يطبق owner + revision window + `id > cursor`. Playlist item query يطبق owner + item entity + revision window + `id > cursor`.
- اختبارات المالك والصفحات الحالية ناجحة، لكنها لا تغطي foreign/high/unknown/wrong-domain cursor. إعادة الإنتاج الاختبارية adversarial لم تُنفذ بعد.
- **لا تعديل runtime/API/schema أو app source.** D2 implementation تنتظر اعتماد D1 لرد invalid-cursor/full-resync وتوافق v1/v2. D-054 لا يزال يمنع مستودع التطبيق.
- CI baseline على SHA `cf7fdaf6f2ad2cfc7f00d8e17bdac5f0611166cc`: Docker #762 وSecurity #508 وAuthentication #384 وPint #506 — جميعها SUCCESS على SHA نفسه.
- Phase12A تبقى IN_PROGRESS؛ 12B/12C/13B gated. لا تغيير في Neon production hold أو قرارات الهوية والمزودين.


## 59. D3 — تدقيق احتفاظ RecentlyWatched بعلامات الحذف — 10 ديسمبر 2026

- تم التحقق من الالتزام `3e9da07427ba5309fc4834988c9c3c3bf9dd509a` على `main`؛ بوابات Docker #766 وSecurity #512 وAuthentication #388 وPint #510 جميعها SUCCESS على SHA نفسه.
- Docker #766 نجح في إعادة بناء هدف الرجوع المصحح `82efe5d`، واختبار التحويل المعزول 200 → 502 → 200، ثم توقيع أدلة الإصدار وSBOM وSLSA provenance للصورة الحالية وصورة الرجوع.
- تقرير D3: `reports/PRELAUNCH-SECTION-D3-TOMBSTONE-RETENTION-READINESS-2026-12-10.md`.
- التدقيق الساكن أثبت أن الخادم يحذف tombstones بعد 90 يوماً بعد دمج uploads وقبل pull، دون retention floor أو device ACK أو فحص checkpoint قديم؛ وبعد حذف العلامة قد يقبل طلب لاحق نسخة نشطة قديمة لأن صف الحذف لم يعد موجوداً. هذا مسار خطر مستنتج من الكود، وليس دليلاً على فقد بيانات حقيقية.
- الاختبارات الحالية تغطي فوز tombstone أثناء وجوده، ولا تغطي إعادة الرفع بعد purge أو حدود 90 يوماً أو expired-checkpoint recovery.
- **D3 audit COMPLETE؛ D3 implementation WAITING_DECISION.** لا controller/API/schema/migration change قبل اعتماد D1 لسياسة الأجهزة النشطة والمنقطعة، وACK/retention، واستجابة Full Resync، وقاعدة حفظ/replay للعمليات المعلقة.
- لم يتم الوصول إلى بيانات production، ولم يتم تعديل مستودع التطبيق. D-054 وmain-only وD-050/D-051 وHOLD الخاص بـNeon ما زالت نافذة.

## 60. D4 — تدقيق جاهزية تقسيم تنزيل RecentlyWatched — 10 ديسمبر 2026

- رأس المصدر البرمجي الذي تمت مراجعته: `60879d85a01fef4def14e4ec8080205f1f27346a`؛ التقرير أضيف لاحقاً إلى `main` دون تغيير runtime.
- فحص `RecentlyWatchedSyncController::pullRows()` أثبت أن upload محدود بـ450، لكن pull الكامل والتزايدي يستخدمان `get()` بلا `limit` أو cursor أو `has_more/next_cursor`؛ لذلك لا يوجد حد أعلى مفروض على عدد الصفوف في الاستجابة.
- جدول `user_recent_media` يحفظ صف الحالة الحالية لكل (مالك/نوع/معرّف) ويحدّث الصف في مكانه؛ لا يوجد immutable change journal أو نسخ تاريخية للصفوف.
- لذلك فإن إضافة `snapshot_revision` فقط لا تكفي لإثبات اكتمال snapshot متعدد الصفحات: تعديل صف بين الطلبات يستبدل النسخة القديمة ويغيّر revision، وقد يجعلها غير قابلة للاسترجاع ضمن الحد الأصلي. يلزم اختيار change journal immutable أو server-side materialized snapshot/session أو تصميم آخر يثبت حفظ نسخ الصفوف.
- الاختبارات الحالية تغطي full/incremental الصغير، stale progress، tombstones، owner isolation وrevision-ahead؛ لكنها لا تثبت response bounds أو page replay أو عدم وجود فجوات/تكرارات تحت التعديلات المتزامنة على SQLite وPostgreSQL.
- تقرير D4: `reports/PRELAUNCH-SECTION-D4-BOUNDED-PULL-READINESS-2026-12-10.md`.
- **D4 static audit COMPLETE؛ D4 implementation WAITING_DECISION.** لا تغيير route/response/schema/controller قبل اعتماد D1 للتوافق v1/v2، وسياسة الجهاز/ACK/full-resync، وآلية snapshot التي تحفظ الإصدارات القديمة.

## 61. إغلاق CI لاعتماديات Composer ومرجع rollback وتدقيق D4 — 10 ديسمبر 2026

- SHA المتحقق: `4981ade08ded1c607b88f2414d7ee9d91fe398c9`.
- اعتمادات Composer المقفلة: Laravel Framework `v13.46.0`، Guzzle `8.6.5)، Symfony HTTP Foundation/Kernel `v8.2.1)، Carbon `3.15.2`.
- الحدود المباشرة في `composer.json`: Laravel `^13.46` وGuzzle `^8.6.5`. استثناءات Composer مقصورة على معرفَي التنبيه `PKSA-4hy6-m98j-dz9f` و`PKSA-8qx3-n5y5-vvnd` مع أسبابها المحددة؛ لم يتم تعطيل `composer audit` أو توسيع الاستثناءات.
- Docker #778: [SUCCESS](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/48592379194).
- Security #524: [SUCCESS](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/48592379181).
- Authentication #400: [SUCCESS](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/48592379273).
- Pint #522: [SUCCESS](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/48592379253).
- جميع البوابات الأربع نجحت على SHA نفسه. Docker أكمل بناء FrankenPHP واختبارات SQLite وPostgreSQL وS3Mock، وتمرين PostgreSQL 18 الاصطناعي، والنسخ المشفر والاستعادة ومقارنة المخطط الكامل، ثم أعاد بناء مرجع rollback المحدّث وأثبت التحويل المعزول HTTP `200 → 502 → 200`.
- نجح trusted-main release-evidence job في توقيع SLSA provenance وSBOM للصورة الحالية وصورة rollback، وإنشاء والتحقق من release manifest الموقّع والحزمة غير القابلة للتغيير. لم يحدث نشر أو registry push أو استخدام قاعدة بيانات/أسرار إنتاج.
- سبب الفشل السابق في Docker #777 كان مرجع rollback الأقدم الذي يثبت Laravel دون الحد الأمني؛ عولج بتغيير المرجع إلى `e434dda051b139388fa6baf95cebf547a53b505b` ذي القفل المصحح. لم يُتجاوز Composer audit.
- D4 static audit مكتمل وموثق؛ لا تغيير في RecentlyWatched controller/API/schema. يبقى D1 غير معتمد، ولذلك D2/D3/D4 runtime gated. D5 محجوب بقرار D-054.

## 62. E1 — تدقيق جاهزية Outbox وسياسات الإشعارات — 10 ديسمبر 2026

- راجع تقرير `reports/PHASE-08M-NOTIFICATION-OUTBOX-RETENTION-AND-PROVIDER-READINESS-2026-12-10.md`.
- أكد التدقيق وجود outbox مشفر داخل transaction، HMAC idempotency، after-commit dispatch، relay دوري، worker lease/retry/dead-letter، تشفير queue jobs، وتقرير صحة aggregate لا يكشف بيانات المستخدم.
- Push يظل مغلقاً: `RAVEN23_PUSH_ENABLED=false)، provider=`none)، والـbinding الافتراضي `DisabledPushNotificationTransport`. لا FCM/OneSignal sender adapter أو إرسال جهاز حقيقي.
- Mail يظل مغلقاً: `RAVEN23_AUTH_MAIL_ENABLED=false)، والاختبارات تستخدم fake/array mailer فقط؛ فحص الجاهزية لا يثبت اتصال المزود أو domain verification.
- الفجوات الجديدة: لا سياسة أو cleanup لاحتفاظ `encrypted_payload` بعد sent/failed؛ fan-out Push يقرأ كل اشتراكات المستخدم بلا حد حسابي؛ لا سياسة stale-subscription expiry؛ اختبار kill-switch يثبت محاولة واحدة فقط ولا يثبت بقاء وظيفة queued بعد استنفاد retries؛ لا دليل alerts تشغيلية لـqueue lag/failed/oldest pending.
- أضيفت هذه الفجوات كقرارات WAITING_POLICY/WAITING_EXTERNAL، دون تغيير runtime/API/schema أو provider flags. لا نختار فترة retention أو حد اشتراكات من تلقاء أنفسنا.
- CI على رأس التدقيق `099367ad85711b8990a842a943fc645b215c111c`: Docker #780 وSecurity #526 وAuthentication #402 وPint #524 جميعها SUCCESS على SHA نفسه.
- **E1 / Phase08M static audit COMPLETE؛ Phase08 العامة IN_PROGRESS** حتى موافقة سياسات retention/fan-out/kill-switch، ومزود التخزين والبريد وPush وstaging/device tests. D-050/D-051 مستمران.


## 63. G1 — تحسين حالة Queue/Outbox التشغيلية — 10 ديسمبر 2026

- تقرير التنفيذ: `reports/PRELAUNCH-SECTION-G1-QUEUE-STATUS-IMPLEMENTATION-2026-12-10.md`.
- أضيف `worker_queues` إلى `config/notifications.php` ويُشتق من `QUEUE_WORKER_QUEUES` مع إزالة القيم الفارغة والتكرار؛ الافتراضي `mail,push,default`.
- يضيف `notifications:outbox-status --json` الحقلين `queue_connection` و`queue_depth_by_queue`، ويعرض كل عنصر `reported_size` الذي ترجعه واجهة Laravel Queue. هذا الحجم منفصل عن `pending_due_count` ومؤشرات Outbox الأخرى.
- في Laravel 13.46، تنفيذ database queue لـ`size()` يعدّ كل صفوف الطابور، بما فيها الصفوف المحجوزة؛ لذلك لا يُسمى الحقل `pending_count` ولا يُعامل بوصفه ready backlog موحداً بين جميع drivers. معنى `reported_size` يتبع driver المهيأ.
- اختبار Feature الاصطناعي يثبت mail=6 وpush=1 وdefault=0 ويحافظ على اختبارات عدم كشف البريد والمعرفات والرموز والـpayload.
- على SHA `92aeb491b47e0b7dcd53f30b0e38691e7523374e`: Docker #787 وSecurity #533 وAuthentication #409 وPint #531 جميعها SUCCESS.
- Docker: SQLite 188/2,072؛ PostgreSQL 34/605 (اختباران اختياريان S3 skipped)؛ S3Mock 2/13. Rollback rehearsal والتوقيع الموثوق لـSLSA/SBOM/manifest ناجحة.
- **G1 queue-depth metric IMPLEMENTED/CI ACCEPTED؛ Phase13A تستمر كتصميم/قياس محايد، وPhase13 الكلية IN_PROGRESS.** لا worker heartbeat أو oldest queued-job age أو queue latency أو thresholds/destinations أو monitoring provider. `/ready` يبقى فحص قاعدة البيانات والمخطط فقط.
- لا provider/monitoring resources أو deployment أو registry push أو production data/secret access. `main` هو الفرع الوحيد ولا توجد PRs مفتوحة.


## 64. G2 — تدقيق جاهزية نبض العامل وزمن الوظائف — 10 ديسمبر 2026

- التقرير: `reports/PRELAUNCH-SECTION-G2-WORKER-HEARTBEAT-LATENCY-READINESS-2026-12-10.md`.
- مراجعة Laravel 13.46 المثبت تؤكد أحداث `WorkerStarting` و`Looping` و`WorkerStopping` و`JobProcessing` و`JobAttempted` المناسبة لتصميم telemetry محايد للمزود.
- لا يمرر `docker/queue-worker.sh` خيار `--name`؛ اسم Laravel الافتراضي `default` ليس معرفاً فريداً للعمليات المتزامنة. يلزم UUID خاص بكل process.
- حدث `WorkerStopping` لا يضمن التنفيذ عند kill/OOM/crash. يجب إظهار عمر آخر heartbeat خام وعدم الادعاء بأن العامل healthy/online قبل اعتماد stale threshold.
- listener لـ`Looping` يجب أن يعيد `null`؛ إرجاع `false` قد يوقف حلقة العامل. ويلزم throttling وفشل telemetry مفتوحاً حتى لا تتعطل معالجة الوظائف عند فشل التخزين.
- `JobAttempted` يعطي مدة التنفيذ؛ أما `createdAt` في payload فهو enqueue-to-attempt age ويشمل scheduled delay/retry، وليس pure queue wait.
- قاعدة heartbeat SQL مخصصة هي المرشح المحايد، لأن default cache قد يكون database أو file/array وغيرها؛ لكن جدولاً لكل process يحتاج retention/cleanup policy معتمدة.
- **G2 static audit COMPLETE؛ runtime implementation WAITING_OWNER** لقرار cadence وretention وstale classification. لا migration أو runtime listener أو alert/provider change في هذه الشريحة.


## 65. D3 — توسيع اختبارات حد الاحتفاظ وتكافؤ PostgreSQL — 13 ديسمبر 2026

- قبل هذا التغيير، تأكدنا من أن رأس `main` هو `7eacf567fd736046e2d8c60c3443e504dd928c0c`، وأن Pint #543 وSecurity #545 وAuthentication #421 وDocker #799 جميعها SUCCESS على SHA نفسه. Docker أكمل أيضاً PostgreSQL 18 rehearsal وbackup/restore وrollback وtrusted-main signing.
- أضيف اختبار Feature يثبت أن tombstone لا تُحذف عند مرور 90 يوماً بالضبط، ثم تُضغط بعد تجاوز الحد بمقدار 1ms فقط عندما يكون ACK الجهاز النشط قد وصل إلى revision العلامة؛ ويتحقق من تقدم `minimum_retained_revision`.
- أضيف اختبار PostgreSQL integration يغطي الدورة الفعلية: tombstone القديمة تظهر في full snapshot، ثم ACK إلى revision 7، ثم compaction في الطلب اللاحق وحذف الصف وتقدم retained floor إلى 7.
- تحوّل مصدر الوقت في controller ومساعدات الاختبار من `microtime()` إلى Laravel/Carbon millisecond clock لتمكين `travelTo()` واختبار الحد الحرفي. لا تتغير وحدة الوقت أو مدة الاحتفاظ أو شرط المقارنة، ولا يتغير API/route/schema/migration.
- تقرير التغطية: `phases/reports/PRELAUNCH-SECTION-D3-RETENTION-REGRESSION-VERIFICATION-2026-12-13.md`.
- حالة CI على commit إضافة الاختبارات: **PENDING** حتى اكتمال التشغيلات؛ لا يُعلن PASS قبل نتائجها.
- هذا لا يعني اعتماد مسودة D1 ولا إغلاق جميع حالات D3. ما زالت تغطية الاحتفاظ/الـACK الحالية محكومة بقرار الجهاز والسياسة، وتبقى عمليات D2/D4 التي تغيّر العقد محجوبة حتى اعتماد D1. D4 static audit مكتمل أصلاً؛ لا يبدأ تنفيذه من هذه الشريحة.
- لا تغيير في مستودع `m5ham3ds/RAVEN23` أو في قواعد الإنتاج أو الأسرار أو مزودي الخدمات أو النشر. `main` هو الفرع الوحيد.


## 66. اعتماد D1 وتنفيذ حارس D2 لمؤشرات Bookmark/Playlist — 13 ديسمبر 2026

- وافق المالك صراحة على مسودة D1 كأساس للتنفيذ؛ تم تسجيل الاختيارات التشغيلية في phases/DECISIONS.md تحت D-058 وتحديث تقرير D1 من DRAFT إلى OWNER-APPROVED BASELINE.
- v2 يبقى opt-in، وv1 الصحيح يبقى متوافقاً. سياسة الجهاز النشط هي token Sanctum غير ملغى/منتهي مع last_used_at خلال 90 يوماً؛ الجهاز الأقدم من ذلك يعتبر منتهياً لأغراض ACK retention، وعند رجوعه بعد تقدم retained floor يلزمه full resync.
- حُدّث BookmarkSyncController لرفض cursor غير الصفري الذي لا يطابق صف change يخص المالك ونافذة revision المطلوبة.
- حُدّث PlaylistSyncController لرفض cursor ما لم يطابق أحدث item-change row للمالك في نافذة snapshot؛ صفوف playlist entity لا تصلح لمؤشر صفحة العناصر.
- الاستجابة الموحدة: HTTP 409 مع code=cursor_invalid وrequires_full_sync=true. لا يُعاد نجاح صفحة فارغة عند استخدام مؤشر غير صالح.
- أضيفت اختبارات adversarial في SQLite Feature وPostgreSQL Integration للحساب الآخر، والمؤشر المرتفع/المجهول، والكيان الخطأ، والمؤشر خارج نافذة revisions، مع إبقاء اختبارات الصفحة الصحيحة وuntil_revision.
- قيد موثق: integer v1 cursor لا يحمل توقيعاً ولا يمكنه إثبات مصدر الرقم إذا صادف أنه يطابق صفاً صالحاً آخر في نفس stream للمالك؛ لا ندعي أنه يعادل signed opaque v2. D4 bounded-pull وHMAC cursor v2 لم ينفذا في هذه الشريحة.
- CI على commit السابق 7c1f1b868a5122215e2ee9d9347d4b56a763a56b اجتاز البوابات الأربع: Pint run 49057497221, Security 49057497222, Authentication 49057497249, Docker 49057497207. Docker أكد 192 Feature tests/2,120 assertions، و36 PostgreSQL integration tests/628 assertions (اختباران اختياريان skipped)، بما فيها اختبارات D3 الجديدة.
- CI على commit حارس D2 الجديد يبقى PENDING حتى اكتمال التشغيلات الأربع؛ لا يُعلن D2 accepted قبل ذلك. لا production data, production DB, secrets, provider setup, deploy أو RAVEN23 app repository access.


## 67. D2 test-fixture correction — 13 ديسمبر 2026

- أول تشغيل Docker على commit حارس D2 كشف خللًا في fixture اختبار Playlist: تم استخدام UUID قائمة واحد للحسابين، مع تعارض operation_id لعملية create مع أول item. بسبب ذلك لم تُنشأ قائمة/عناصر الحساب الثاني، وكان عدد عناصر الصفحة الأولى صفرًا بدل 200.
- تم تصحيح الاختبارين SQLite وPostgreSQL باستخدام playlist UUID منفصل للحساب الثاني وoperation ID مستقل لعملية create، مع 201 operation IDs فريدة للعناصر.
- لا تغيير في كود الحماية أو عقد API؛ الإصلاح محصور في بيانات الاختبار والتوثيق. CI للـcommit المصحح هو معيار القبول الجديد.


## 68. إصلاح Pint لملف تكامل PostgreSQL الخاص بالقوائم — 13 ديسمبر 2026

- نجحت Feature suite على SHA `47e4cb9f3f6e22ee885b354ae20e72c1b6ea7f40`: 194 اختبارًا و2,162 assertion، بما فيها اختبارات Bookmark/Playlist adversarial الجديدة.
- اكتشف Pint أن `tests/Integration/PostgresPlaylistSyncTest.php` يحتوي على سطر فارغ زائد بين دالتين. كان هذا التنسيق سابقًا في الملف ولم يظهر في Pint حتى أصبح الملف ضمن قائمة الملفات المتغيرة في D2.
- أزيل السطر الفارغ الزائد فقط؛ لا تغيير في الاختبارات أو منطق التطبيق.
- CI للـcommit الذي يتضمن الإصلاح لم يكتمل بعد.


## 69. إصلاح استيراد Throwable لتمرير Pint — 13 ديسمبر 2026

- أثبت سجل Pint أن مخالفة `fully_qualified_strict_types` كانت بسبب استدعاء `\\Illuminate\\Support\\Str::uuid()` مباشرة في موضعين من الاختبار، لا بسبب `\\Throwable`.
- أضيف `use Illuminate\\Support\\Str;` واستُبدل المرجعان بـ`Str::uuid()`، وأُعيد استخدام `catch (\\Throwable)` بما يتوافق مع بقية اختبارات PostgreSQL. هذا تعديل تنسيق/استيراد فقط ولا يغير سلوك الاختبارات.
- أُزيل قبل ذلك السطر الفارغ المضاعف في الملف. CI للـcommit الحالي هو فحص القبول النهائي بعد معالجة المخالفتين.


## 70. تصحيح سبب Pint بدقة — 13 ديسمبر 2026

- بعد مراجعة السجل الكامل، كان سبب `fully_qualified_strict_types` استدعاء `\\Illuminate\\Support\\Str::uuid()` مباشرة في موضعين من `PostgresPlaylistSyncTest.php`.
- استورد الملف `Illuminate\\Support\\Str` واستعمل `Str::uuid()`. لم تكن `catch (\\Throwable)` هي سبب المخالفة؛ أعيدت كما في اختبارات PostgreSQL الأخرى.
- CI على هذا الإصلاح لا يزال قيد التنفيذ/البدء، ولا تُعد مخالفة Pint مغلقة حتى ظهور نتيجة ناجحة.


## 71. تأكيد قبول D2 وD3 على رأس main — 14 ديسمبر 2026

- تم التحقق من مرجع `refs/heads/main`: `690057a6b79c85bf89c450e8958e13c136d96ada`. لا فروع إضافية ولا PRs مفتوحة.
- اجتازت بوابات CI الأربع على SHA نفسه:
  - Docker #805 — [run 49060630836](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/49060630836): SUCCESS؛ بناء runtime واختبار SQLite/PostgreSQL وS3Mock وPostgreSQL 18 rehearsal وbackup/restore وfull-schema restore وrollback.
  - Pint — [run 49060630720](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/49060630720): SUCCESS.
  - Security — [run 49060630827](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/49060630827): SUCCESS.
  - Authentication — [run 49060630718](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/49060630718): SUCCESS.
- Docker logs: SQLite Feature 194 passed/2,162 assertions؛ PostgreSQL Integration 38 passed/668 assertions مع تخطي اختبارين اختياريين؛ S3Mock 2 passed/13 assertions. اختبارات المؤشرات adversarial وD3 retention boundary/ACK/compaction اجتازت.
- trusted-main signing job اكتمل بتوقيع SLSA provenance وSBOM للصورة المختبرة وصورة الرجوع، وimmutable signed release manifest. Synthetic restore artifact `16653164683`. لا registry publication أو deployment.
- D2 cursor guard وD3 regression slice أصبحا CI-ACCEPTED على هذا الرأس. هذه النتيجة لا تدعي اكتمال كل سيناريوهات الأجهزة المتأخرة أو دمج عميل Flutter.

## 72. D4 — bounded RecentlyWatched pull

- سبب بدء التنفيذ بعد التدقيق السابق: `user_recent_media` mutable current-state؛ إضافة revision ceiling وحده قد تُسقط صفوفاً معدلة بين صفحات HTTP مستقلة.
- التنفيذ الجديد يضيف opt-in v2 عبر `limit=1..200`؛ يحتفظ v1 وv2 غير المقسم بالتوافق السابق.
- التنفيذ يستخدم materialized snapshot لكل جهاز ونطاق داخل معاملة تثبيت revision؛ صفحات keyset مرتبة `revision/media_type/media_id`؛ cursor HMAC مربوط بالمالك والجهاز والنطاق والجلسة؛ ثبات `snapshot_revision` ووقت الخادم أثناء replay.
- continuation للقراءة فقط؛ ACK لا يقبل حتى الصفحة الأخيرة؛ جلسة/مؤشر مدتهما 30 دقيقة، مع cleanup مجدول محدود الدفعة. الكتابات التي تحدث بعد تثبيت snapshot لا تدخل ضمن صفحاته.
- أضيفت تغطية SQLite وPostgreSQL للصفحات المتعددة وثبات snapshot تحت كتابة لاحقة وcursor tampering/replay وACK النهائي وcleanup.
- **حالة D4:** تنفيذ Backend أُضيف على main؛ CI للالتزام الجديد لم يُقبل بعد. لا تُسجل D4 COMPLETE قبل نجاح البوابات الأربع على SHA التنفيذ.
- D-054 وmain-only مستمران؛ لا عمل على مستودع التطبيق ولا بيانات production أو أسرار أو خدمات خارجية.


## 73. معالجة فشل Pint الأولي على D4 — 14 ديسمبر 2026

- فشل Pint run `49179864765` على SHA `86a49e0fed5743f6c2fd83e1fbc7c1da737529f6` بسبب مخالفات تنسيق فقط: `class_attributes_separation` في Command وFeature/PG tests، `control_structures` في RecentlyWatchedSyncController، و`no_extra_blank_lines` في routes/console.php.
- سجل Pint أكد عدم وجود أخطاء syntax في ملفات PHP الستة التي فحصها.
- أُصلحت صيغ التحكم، وفصل خصائص command، والأسطر الفارغة في console route وPostgreSQL test. لا تغيير مقصود في سلوك runtime.
- **الحالة:** ينتظر التحقق من Pint على الالتزام الإصلاحي، وكذلك Docker وSecurity؛ لا يُسجل D4 مقبولًا قبل البوابات الأربع على SHA نهائي واحد.


## 74. معالجة بقية مخالفات Pint في D4 — 14 ديسمبر 2026

- فشل Pint run `49180456855` على SHA `31b30ef7a44cb206c6838928df960b42493f4238` بسبب قاعدتي `unary_operator_spaces` في Command وRecentlyWatched controller.
- شريحة التنسيق الثانية لم تتضمن Feature test ضمن قائمة الملفات المعدّلة؛ لذلك أُدرج الآن في نطاق التحقق مع إصلاح الفصل النهائي للصنف.
- تم تعديل مواضع unary-operator المتأثرة وفق تقرير Pint وإزالة الفراغ الزائد قبل قفل صنف SQLite.
- **الحالة:** ينتظر التحقق الكامل من Pint وDocker وSecurity وAuthentication على SHA إصلاحي واحد. لا تُعتمد D4 قبل نجاحها جميعًا.


## 75. إصلاح بوابات D4 بعد فشل CI على b983ba5b — 14 ديسمبر 2026

- على SHA `b983ba5be96d74501d898bb81dd183c45b270df5`: Authentication #49181161980 SUCCESS؛ Security #49181161961 SUCCESS؛ Docker #49181162008 FAILURE؛ Pint #49181161989 FAILURE.
- فشل Docker لم يكن في بناء الصورة أو اختبارات SQLite: انتهت SQLite Feature suite بـ196 passed / 2,199 assertions، ونجح S3Mock. أوقف Docker عند خطوة Pint الداخلية قبل PostgreSQL Integration وrehearsals.
- Pint كشف مخالفتين: `not_operator_with_successor_space` في PruneExpiredRecentlyWatchedSnapshots و`whitespace_after_comma_in_array` في RecentlyWatchedSyncController. صححت المسافة بعد `!` والفواصل في عمود snapshot.
- أعدت أيضًا استخدام `issued_at` الأصلي من cursor continuation بدلاً من إعادة ضبطه عند كل صفحة؛ هذا يجعل next cursor الناتج حتميًا عند replay ولا يغير انتهاء الجلسة الثابت بعد 30 دقيقة.
- **حالة D4:** بانتظار البوابات الأربع مجددًا على SHA الإصلاح. لم يبدأ تنفيذ المرحلة التالية بعد.


## 76. تجاوز تعارض قواعد Pint في D4 — 14 ديسمبر 2026

- على SHA `cda08f9106c05d82b103d611696353501e82c760` نجح Security #49182217755 وAuthentication #49182217621، بينما فشل Pint #49182217614 وDocker #49182217672 في خطوة Pint المضمنة.
- كشف Pint عن قاعدة `unary_operator_spaces` في Command وRecentlyWatchedSyncController، بعد أن عالجت الشريحة السابقة قاعدة `not_operator_with_successor_space`. إعداد Laravel Pint يحتوي القاعدتين معًا؛ تكرار تغيير الفراغ حول العامل `!` يبدل المخالفة بين القاعدتين.
- بدل تبديل التنسيق مرارًا، استبدلت شروط النفي في الملفات المتأثرة بشروط موجبة مكافئة باستخدام `=== false`؛ لم تتغير نتائج الشروط أو تدفقات التنفيذ. لا توجد الآن معاملات نفي منطقية `!` في هذين الملفين.
- **الحالة:** يحتاج SHA الإصلاح إلى تشغيل البوابات الأربع، بما فيها PostgreSQL Integration التي كانت تتخطى بسبب فشل Pint السابق.


## 77. تصحيح صياغة شرط claims في D4 — 14 ديسمبر 2026

- أثناء مراجعة source على SHA `609a5c83b36ce7fd8160997f5332e173dc11f07f` قبل اعتماد CI، كشف التدقيق أن استبدال `! isset(...)` قد أغلق قائمة الوسائط بعد أول ثلاثة عناصر وترك بقية وسائط `isset` خارج الاستدعاء.
- صححت التعبير ليحتفظ بالوسائط السبعة كاملة داخل `isset(...)` ويقارن النتيجة بـ`false`. لم أعتبر تشغيلات SHA السابق دليل قبول نهائيًا؛ معيار القبول هو البوابات الأربع على الالتزام الجديد.


## 78. معالجة مخالفة blank-line في D4 — 14 ديسمبر 2026

- على SHA `b575afa543d83522af6e759f1e2dbe63314a40ca` نجحت Authentication #49184918887 وSecurity #49184918940؛ فشل Docker #49184918888 وPint #49184918948 بسبب مخالفة Pint واحدة في RecentlyWatchedSyncController (`blank_line_before_statement`).
- انتهى بناء صورة FrankenPHP واختبار SQLite بنجاح، وبُنيت صورة PostgreSQL ونجح فحص S3Mock؛ لكن Docker توقف عند Pint قبل اختبارات PostgreSQL Integration والـrehearsals التالية.
- تمت إضافة سطر فارغ بين فك cursor والتحقق من claims، كتصحيح تنسيقي فقط.
- **الحالة:** D4 ما زالت بانتظار إعادة البوابات الأربع على commit الإصلاح، بما في ذلك PostgreSQL Integration كاملة.


## 79. تشخيص نهائي لموضع مخالفة Pint في D4 — 14 ديسمبر 2026

- أضيفت خطوة تشخيص مؤقتة في `.github/workflows/pint-format-report.yml` لتشغيل Pint formatter على نسخة CI المؤقتة عند فشل التحقق، ثم طباعة `git diff` الناتج دون تحويل فشل الاختبار إلى نجاح.
- دفعة هذا التغيير تتضمن ملف PHP متغيرًا كي تعمل بوابة Pint التشخيصية فعليًا. سيتم تطبيق الفرق الدقيق على المصدر ثم إزالة خطوة التشخيص المؤقتة.
- لا تعتمد D4 حتى نجاح Pint وDocker وSecurity وAuthentication على SHA نهائي واحد مع PostgreSQL Integration كاملة.


## 80. إصلاح مخرجات Pint الدقيقة وإزالة خطوة التشخيص المؤقتة — 14 ديسمبر 2026

- تشغيل Pint التشخيصي في #557 على SHA `b02f1555f445955e9a995009b13dcfe5b8187067` أكد أن مخالفة `blank_line_before_statement` لا تخص شرط cursor؛ بل طلب Pint سطرًا فارغًا قبل أربعة أوامر `return` في الدوال `snapshotRowsPage` و`serializeSnapshotRow` و`encodeSyncCursor` و`decodeSyncCursor`.
- طُبقت الأسطر الأربعة حرفيًا من diff الذي أنتجه Laravel Pint. لا تغيير في التعبيرات أو ترتيب التنفيذ أو API.
- أزيلت خطوة `Capture Pint normalization diff when validation fails` المؤقتة وأعيد ملف `pint-format-report.yml` إلى محتواه السابق.
- **الحالة:** ينتظر هذا الالتزام نتائج البوابات الأربع، مع ضرورة أن يتجاوز Docker خطوة Pint ثم يثبت PostgreSQL Integration وrehearsals.


## 81. تصحيح baseline تمرين PostgreSQL 18 بعد إضافة migration D4 — 14 ديسمبر 2026

- على SHA `aea32573cac8648cfeb5bcbe2d7da43b47c84253` نجحت Pint #557 وSecurity #559 وAuthentication #435؛ فشل Docker #813 فقط في Neon PostgreSQL 18 legacy rehearsal.
- رسالة الفشل كانت أن السكربت توقع 26 migration file بينما يحتوي المستودع 27 ملفًا. تأكدنا من inventory الحالي: migration D4 `2026_12_14_000023_create_recent_media_sync_snapshots.php` هو الملف السابع والعشرون.
- مراجعة حساب سجل legacy أثبتت أن الـfixture يبدأ بـ9 rows: ثمانية تطابق ملفات migrations حالية وصف تاريخي واحد يبقى orphan. لذلك مع 27 ملفًا حاليًا يجب تطبيق 19 pending migrations، وينبغي أن ينتهي السجل بـ28 row: 27 current + 1 historical.
- حُدّثت assertions الثلاثة في `scripts/postgres-neon-legacy-migration-rehearsal.sh` ورسالة النتيجة لتطابق هذا الحساب؛ لم تُخفّض شروط legacy fixture أو عدد التطابقات، ولم يتغير أي migration أو بيانات إنتاجية.
- **حالة D4:** ينتظر الالتزام الإصلاحي إعادة Docker/PostgreSQL 18 rehearsal وجميع البوابات الأربع على SHA واحد.

## 82. اعتماد D4 bounded RecentlyWatched pull بعد نجاح البوابات الأربع — 14 ديسمبر 2026

- **D4 CI-ACCEPTED** على `63de2a07e94c907905bb7e341884f6bca6170876`؛ هذا هو SHA الذي اجتازت عليه Docker #816 وSecurity #562 وPint #560 وAuthentication #438 جميعها SUCCESS.
- Docker أكمل 32/32 خطوة، ووظيفة trusted-main signing أكملت 17/17. SQLite Feature: 196 passed / 2,199 assertions. PostgreSQL Integration: 39 passed / 683 assertions، مع تخطي اختبارين اختياريين S3-only لأن التحقق المنفصل لـS3Mock نجح 2/13.
- Authentication: SQLite 27 passed / 231 assertions؛ PostgreSQL 4 passed / 99 assertions. Security scan وPint succeeded.
- Neon-shaped PostgreSQL 18 rehearsal: 27 migrations حالية؛ fixture يبدأ بـ9 ledger rows (8 حالية + سجل تاريخي orphan واحد)؛ طُبقت 19 migrations معلقة، وحُفظ السجل التاريخي، وأثبت التشغيل الثاني `Nothing to migrate`، مع احتفاظ بيانات الحساب/الجهاز/الجلسة/cache/queue الاصطناعية.
- Encrypted backup/restore: 3 accounts و4 media و2 events؛ 10 constraints واختبارات CHECK سلوكية والفهارس تطابقت. Full-schema restore طابق migration ledger والجداول والأعمدة والقيود والفهارس وsequence state وأعداد الصفوف والبصمات.
- rollback rehearsal الاصطناعي أثبت candidate HTTP 200، وفشل المرشح الموقوف HTTP 502، ثم نجاح التحويل إلى rollback target واستجابة HTTP 200 بعد التحويل. لا production traffic.
- trusted-main signing: attestations للصورة الحالية والـrollback (SLSA provenance + CycloneDX SBOM) وتوقيع manifest غير قابل للتغيير عبر Sigstore/Rekor. IDs: current provenance `80721913`, current SBOM `80721924`, rollback provenance `80721933`, rollback SBOM `80721944`, manifest `80721957`. Release bundle artifact `16706779608`; synthetic restore artifact `16706503736`.
- روابط البوابات الأربع:
  - Docker: [#816](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/49188199555)
  - Security: [#562](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/49188199558)
  - Pint: [#560](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/49188199563)
  - Authentication: [#438](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/49188199668)
- **حدود القبول:** D4 Backend مكتملة ومقبولة CI؛ لا يعني ذلك اكتمال Phase12A كلها أو Phase12/12B/12C. الشريحة التالية D5 هي global device barrier/manifest/delta على مخازن Flutter المحلية، وما زالت خارج النطاق ومحجوبة بقرار D-054. لا نفتح مستودع التطبيق أو Firebase/provider/live migration دون إعادة موافقة صريحة.

## 83. معالجة false-positive في Gitleaks بعد تحديث توثيق D4 — 14 ديسمبر 2026

- Security #563 على SHA `15b0c98bd3ecfc6c41c96a77c0cb6681c0c10cb6` كشف finding وحيدًا من `generic-api-key` في `phases/README.md`، السطر 6.
- تقرير Gitleaks المرفوع `16707383741` يحدد النص المكتشف على أنه label `API code-contract SHA` حول SHA عام لالتزام Git؛ القيمة ليست secret أو API credential. لم تُسجل أي قيمة اعتماد فعلية في التقرير.
- بدلاً من إضافة suppression/allowlist، تم تغيير التسمية إلى `D4 implementation/contract revision` مع إبقاء SHA المرجعي كما هو. إعادة فحص Gitleaks وSecurity workflow على الالتزام المصحح مطلوبة قبل اعتبار تحديث الوثائق مقبولاً.


## 84. قبول E2 وG2 runtime بعد CI موحد — 15 ديسمبر 2026

- **SHA المقبول:** `d6b8a466803631e84e024062326fdf3214188448`، على فرع `main` الوحيد.
- Docker #841: SUCCESS، 32/32 خطوة؛ Security #587: SUCCESS، 12/12؛ Authentication #463: SUCCESS، 12/12؛ Pint #585: SUCCESS، 7/7.
- E2: sent payload redaction بعد 7 أيام، failed بعد 30 يومًا، pending/processing محفوظة، manual replay مقيد، Push cap=10 لكل user/provider، stale expiry=90 يومًا، وkill switch pause مع حفظ attempts.
- G2: UUID لكل worker process، Heartbeat=60s، retention=30d، stale-unclosed threshold=180s، lifecycle/attempt counters، aggregate status، وتنظيف محدود الدفعة. لا job IDs أو payload أو PII في telemetry.
- Docker اجتاز SQLite وPostgreSQL integration، S3Mock، Neon-shaped PostgreSQL 18 legacy rehearsal، restricted roles، encrypted/full-schema restore، isolated rollback، وتغليف provenance/SBOM.
- **الحدود:** لا real Mail/Push/S3 provider، لا production DB، لا external monitoring أو alert destinations، لا registry push/deploy/cutover. Phase08 وPhase13 تظلان IN_PROGRESS.
- **الخطوة التالية:** G3 قياس enqueue-to-attempt age لأول محاولة وexecution duration percentiles على بيانات اصطناعية؛ لا يسمى القياس pure ready-queue wait ولا يضع SLO أو concurrent-user target بلا workload approval.


## 85. قبول G3 — قياس عمر الإدراج ومدة تنفيذ محاولات الطوابير — 15 ديسمبر 2026

- **SHA المقبول:** `6a28ccb928abe08fe68d9ec459c4ec533be77baf` على `main`.
- **CI الموحد:** Docker #844 (32/32)، Security #590 (12/12)، Authentication #466 (12/12)، Pint #588 (7/7) — جميعها SUCCESS على SHA نفسه.
- **الاختبارات:** SQLite Feature 212 passed / 2,333 assertions؛ PostgreSQL Integration 44 passed / 732 assertions مع تخطي اختبارين اختياريين خاصين بـS3؛ S3Mock 2 passed / 13 assertions.
- **الترحيل:** PostgreSQL 18 Neon-shaped rehearsal طبّق 22 migration معلقة، أبقى سجل legacy تاريخيًا واحدًا، واجتاز تمريرة idempotent الثانية (`Nothing to migrate`).
- **القياس:** يسجل G3 عمر `createdAt → JobProcessing` للمحاولة الأولى فقط؛ يشمل التأخير المجدول قبل أول تنفيذ، وتكون قيمة العمر null للمحاولات اللاحقة حتى لا يدخل backoff السابق في مقياس المحاولة الأولى. تُسجل مدة التنفيذ لكل محاولة، ثم nearest-rank P50/P95 حسب queue ضمن نافذة 7 أيام وعينة افتراضية 1,000 (الحد الأقصى 5,000). تتم إزالة metric records بعد 30 يومًا بدفعات محدودة.
- **الحدود:** عمر المحاولة الأولى يتضمن scheduled delay؛ لذلك لا يساوي pure ready-queue wait للوظائف المؤجلة. retries تسجل المدة والنتيجة فقط بلا enqueue-age. لا يسجل النظام job IDs أو class/command أو payload أو exception details أو user/email/token. القياسات اصطناعية ولا تثبت concurrent-user capacity أو sustainable throughput أو SLO.
- **أدلة الإصدار:** release bundle artifact `16835605014`؛ release inputs `16834653726`؛ synthetic restore evidence `16834123212`. لا registry push أو deploy أو production DB أو live load.
- **الخطوة التالية:** تعريف workload profile وقيود القبول قبل أي capacity/staging load profile؛ تبقى Phase13 IN_PROGRESS و13B WAITING_DEPENDENCY.


## 86. G4 — تدقيق جاهزية ملف الحمل واختبار السعة — 15 ديسمبر 2026

- راجعت إعدادات التشغيل الفعلية في `docker/queue-worker.sh` و`config/queue.php` و`.env.example` وعقد G3.
- القيم الحالية في المثال: database queue؛ queues=`mail,push,default`؛ sleep=3s؛ tries=5؛ timeout=45s؛ retry_after=90s؛ max_time=3600s؛ memory=128MB؛ relay batch=100 (command cap=500). لا يوجد عدد عمال أو worker replica target مثبت في المستودع.
- Mail وPush معطلان افتراضيًا؛ لا يجوز استخدام provider delivery كجزء من اختبار G4 قبل قرار مستقل. الاختبار المستقبلي يجب أن يستخدم synthetic jobs وPostgreSQL disposable/staging معتمد فقط.
- لا يوجد workload profile معتمد يحدد arrival rate/queue mix/concurrency/payload size/duration mix/test duration أو SLO/error/cost limits. لذلك لم أشغّل load test ولم أخترع أرقامًا.
- تقرير الجاهزية: `phases/reports/PRELAUNCH-SECTION-G4-CAPACITY-PROFILE-READINESS-2026-12-15.md`.
- **Disposition:** G4 static readiness audit COMPLETE؛ actual capacity/staging load test WAITING_WORKLOAD_PROFILE_AND_OWNER_APPROVAL. لا تشغيل على production.


## 87. قبول G5 — تفصيل حالة الطوابير وعدّ الوظائف الفاشلة — 15 ديسمبر 2026

- **SHA المقبول:** `324972cbac9856120d3768d3f1751a252a8bb681` على `main`.
- **CI الموحد:** Docker #849 (32/32)، Security #595 (12/12)، Authentication #471 (12/12)، Pint #593 (7/7) — SUCCESS على SHA واحد.
- **الاختبارات:** SQLite Feature 214 passed / 2,371 assertions؛ PostgreSQL Integration 44 passed / 732 assertions مع تخطي اختبارين اختياريين S3-only؛ S3Mock 2 passed / 13 assertions.
- **سلوك status:** `notifications:outbox-status --json` يحتفظ بـ`reported_size` ويضيف pending/delayed/reserved منفصلة مع status لكل capability، وعمر مرجعي لأقدم pending فقط عندما يوفّره driver، بالإضافة إلى failed-job count لكل queue عندما يكون provider قابلًا للعد.
- **حدود العمر المرجعي:** DatabaseQueue يستخدم `available_at`، وRedisQueue يستخدم payload `createdAt` الذي قد يتضمن scheduled delay؛ Beanstalkd وSQS لا يعيدان oldest timestamp في Laravel 13.46، لذلك يظهر `not_reported_by_driver` بدل اختراع عمر. لا يسمى هذا القياس ready-queue wait موحدًا.
- **حدود failed counts:** database/database-uuid وfile providers القابلة للعد تعرض العدد؛ null provider يظهر `disabled` مع قيمة null، وDynamoDB يظهر `unsupported` دون تهيئة client خارجي. لا تُعرض IDs أو payloads أو exception text.
- لا migration أو API route أو credential أو provider أو alert destination أضيفت. لا Mail/Push حقيقي أو production database أو deployment أو load test.
- **أدلة Docker:** release bundle `16843575155`؛ release inputs `16843000898`؛ synthetic restore `16841294170`.
- **الخطوة التالية:** G4 capacity execution ما زالت WAITING_WORKLOAD_PROFILE_AND_OWNER_APPROVAL؛ لا يجوز تحويل G5 metrics إلى capacity/SLO claim.


## 88. قبول اختبارات دورة العامل الفعلية ومتحقق ملف أحمال G4 — 16 ديسمبر 2026

- **SHA المقبول:** `8173147ef5994ed6b2424f8bf48afc838d840bae` على `main`.
- **البوابات الأربع:** Docker #861، Security #607، Authentication #483، Pint #605 — جميعها SUCCESS على SHA نفسه. نجح أيضًا trusted-main signing job وإنتاج release bundle موقّع.
- **دورة العامل الفعلية:** اختبارات اصطناعية تشغّل `queue:work --stop-when-empty` بدل الاكتفاء بمحاكاة أحداث Laravel أو خيار `--once`؛ تتحقق من تسجيل heartbeat ومحاولة ناجحة ومحاولة فاشلة وقياسات المحاولات وظهور الملخص دون job IDs أو payload أو user data. لا يتم إرسال أي بريد أو Push.
- **G4 profile validator:** أضيف الأمر `php artisan queue:capacity-profile:validate {path} --json` مع خدمة تحقق واختبارات تغطي مسودة القالب الفارغة، رفض profile معتمد ناقص، منع تغيير safety boundary، مجموع mix غير 100%، ومنع مسار ملف خارج المستودع. الأمر يقرأ JSON فقط؛ لا يتصل بقاعدة، ولا يرسل Queue job، ولا يبدأ worker أو benchmark، ويصدر دائمًا `benchmark_started=false` و`execution_authorized=false`.
- **سلوك الملف:** القالب الفارغ يظل `draft` صالحًا ولا يتطلب من المالك تعبئة أرقام الآن. عند تحويل profile إلى `approved` تطلب قواعد التحقق مدخلات المالك الكاملة، قاعدة PostgreSQL قابلة للتخلص منها، أحمال ومقاييس وحدود وميزانية واعتمادًا صريحًا. قيود synthetic-only وعدم استخدام بيانات حقيقية أو Mail/Push خارجي أو production DB ثابتة ولا يمكن إرخاؤها من الملف.
- **الاختبارات:** SQLite Feature 220/2,437 assertions؛ PostgreSQL Integration 44/732 assertions (تخطي اختبارين اختياريين خاصين بـS3)؛ S3Mock 2/13؛ Authentication SQLite 27/231 وPostgreSQL 4/99.
- **الأمان والإصدار:** Security Clean؛ تجربة PostgreSQL 18 الاصطناعية طبقت 22 migration معلقة وحافظت على ledger row التاريخي؛ النسخ الاحتياطي المشفر/full-schema restore وrollback المحلي نجحت. توقيعات SLSA/SBOM الحالية والتراجع وrelease manifest verified؛ bundle artifact `16955195575`.
- **تصحيح CI:** أصلحنا اعتماد الاختبار على مجلد docs غير الموجود في test image بنقل draft إلى `tests/Fixtures`، واستخدمنا `Artisan::call` للتحقق من exit code/machine output، ثم صححنا Laravel `required|array` ليدعم المصفوفات الفارغة في draft مع إبقاء `min:1` على حقول approved. جميع البوابات نجحت بعد الإصلاح.
- **حدود الحالة:** لا load test، لا benchmark runner execution، لا خدمة Backend منشورة أو Staging، لا production DB/data، لا provider أو secrets أو external send، لا registry push أو deploy أو cutover.
- **القرار:** G2 real-worker lifecycle acceptance وG4 static profile validation ACCEPTED ككود واختبارات. **G4 capacity execution مؤجل إلى ما بعد إنشاء بيئة تشغيل disposable غير إنتاجية، تشغيل الخدمة فيها، وقياس خط أساس أولي**؛ بعد ذلك فقط يمكن بناء/اعتماد workload profile من القياسات ومتطلبات المنتج. لا يُطلب من المالك تخمين rates أو SLOs قبل تشغيل الخدمة، ولا يمنع ذلك تطوير Backend المستقل.


## 89. مزامنة main وقبول إصلاحات صورة الإنتاج والتحقق من الاستعادة — 17 ديسمبر 2026

- **رأس main المتحقق:** `013448688e3816d3edc4dd3f7f0836942e4a99d7`، بلا فروع إضافية؛ أحدث commit في سجل GitHub هو إصلاح إزالة capabilities في FrankenPHP بصورة مشروطة.
- **البوابات الأربع على SHA نفسه:** Docker #876 SUCCESS، Security #622 SUCCESS، Authentication #498 SUCCESS، Pint #620 SUCCESS.
- **Docker #876:** SQLite Feature 223 passed / 2,465 assertions؛ PostgreSQL Integration 44 passed / 732 assertions مع تخطي اختبارين اختياريين S3-only؛ S3Mock 2 passed / 13 assertions. نجح PostgreSQL 18 synthetic legacy rehearsal، والنسخ الاحتياطي المشفر والاستعادة المستقلة، ومقارنة full-schema/rows/fingerprints/sequences، وتشغيل FrankenPHP بغير root مع readiness، وتمرين rollback المعزول.
- **Security #622:** Gitleaks نجح؛ ملخص Trivy لصورة الإنتاج أظهر 0 vulnerabilities في Debian 13.8 وFrankenPHP Go binary وComposer vendor. تم تأكيد تضمين `golang.org/x/net v0.65.0` في الثنائي المعاد بناؤه.
- **Authentication #498:** SQLite 29 passed / 249 assertions؛ PostgreSQL 4 passed / 99 assertions.
- **Pint #620:** SUCCESS. لم يتضمن الالتزام النهائي ملفات PHP متغيرة؛ لذلك لم توجد ملفات PHP لتشغيل فحص Pint المتعلق بتغييرات ذلك الالتزام.
- **Account recovery:** نجح اختبار حفظ `source=mobile` وبقية query parameters وترميز البريد الذي يحتوي `+`، مع اختبارات outbox/retry عبر local array mailer. الإرسال الخارجي لا يزال معطلاً ولم يتم إثبات وصول بريد فعلي.
- **القرار:** إصلاحات بناء/أمان FrankenPHP وقبول CI لهذه الشريحة COMPLETE. لا يعني ذلك قبول Neon الحقيقية أو Google Android أو Firebase exchange أو مزود بريد/Push أو R2 أو Staging.
- **بوابات الانتقال التالية:** D5 ما زال app-owned وخاضعًا لـD-054؛ Firebase exchange ينتظر قرارات مصدر الهوية وربط الحساب؛ P0-02 وPhase12B/12C تنتظر source/target حقيقيين ونسخة احتياطية/استعادة وموافقة؛ G4 capacity ينتظر disposable non-production staging baseline؛ Phase10B branch protection وPhase14/15 عقودها/قراراتها ما تزال مفتوحة. لا تبدأ أي عملية محجوبة بمجرد نجاح CI.
- لم يتم نشر صورة إلى Registry، أو إنشاء/تعديل موارد خارجية أو أسرار، أو تشغيل migration على Neon، أو التعامل مع مستودع التطبيق الأساسي.



## 90. فتح التكامل مع تطبيق RAVEN23 — Phase16 — 21 ديسمبر 2026

- أعاد المالك فتح مستودع التطبيق الأساسي للتكامل صراحةً. D-054 أصبح superseded بخصوص منع قراءة/فحص/تعديل مستودع التطبيق فقط؛ يستمر العمل على main وحده في المستودعين دون فروع.
- App baseline عند التدقيق: 69129e97862af2bc1b6255d960acd300926079c3. CI #384 كان قيد التنفيذ؛ نجحت اختبارات Google OAuth metadata وFlutter setup وformat وanalyze والاختبارات المركزة حتى خطوة Gradle wrapper، ولم تكتمل بعد بوابات Android.
- Backend baseline: 763ce00f4c247afc7a5221a8e3e43e55a305a749؛ Docker #877 وSecurity #623 وAuthentication #499 وPint #621 SUCCESS.
- manifest الحالي 9a71792808e21634f4c4cb115ce9fbda1c1e09d6 يحتوي 42 route/method/auth records. توجد routes لتسجيل/تسجيل الدخول بالبريد، Google، guest، verify-email، resend notification، وقائمة/إلغاء جلسات الأجهزة.
- الفجوات المثبتة في Flutter: reset/deep-link UI، resend/verify UI، signed-in device management UI؛ شاشة تغيير كلمة المرور تسمح بسبعة أحرف بينما الخادم يفرض ثمانية؛ Hosted Ads flag أُوقف لكن جلب الكتالوج ما زال مهيأً في main.dart ويحتاج تعطيلًا فعليًا.
- Google live Android، البريد الخارجي، Firebase legacy exchange، staging/phone E2E لم تعتمد. لا مزود أو موارد أو أسرار أو deploy أو بيانات إنتاج.
- التغيير في Backend ضمن هذه المزامنة توثيقي فقط؛ لا تغييرات PHP/schema/migrations. التقرير: phases/reports/PHASE-16-REPORT-2026-12-21.md.
- النتيجة: Phase16 IN_PROGRESS ولا تعلن جاهزية تشغيل حقيقي أو Production.


## 91. تصحيح جدول API وإثبات حالة CI لعملية التكامل — 21 ديسمبر 2026

- تم إصلاح بقايا جرد §2 الذي كان لا يزال يشير إلى 41 مسارًا وbaseline قديم؛ أصبح الجدول مولدًا من `contracts/api-v1.json` الحالي بعدد 42 record.
- App baseline `69129e97862af2bc1b6255d960acd300926079c3`؛ CI #384 اجتاز OAuth metadata/Flutter setup/format/analyze/focused Flutter tests/Gradle wrapper/25 focused Android ABI & offline tests؛ APK ARM64 step ما زال active وقت آخر poll.
- Backend current head قبل هذا التحديث `a3a9bbdccdb4b26d86d1268c4b7bd6f690c99e02`; Auth #501 SUCCESS، Pint #623 SUCCESS، Security #625 SUCCESS، Docker #879 IN_PROGRESS عند آخر poll.
- لم يبدأ live API E2E أو رسائل بريد حقيقية أو Google identity فعلية، ولم يُشغّل أي deployment أو staging أو بيانات مستخدمين.


## 92. إغلاق بوابات CI لتوثيق Phase16 وجرد API — 21 ديسمبر 2026

- Backend main `5fe45c8afa60a67ca9fca4b5ac34bfcbb688fd8a` (توثيق فقط؛ لا تغييرات runtime أو schema).
- Docker #880 SUCCESS؛ Security #626 SUCCESS؛ Authentication #502 SUCCESS؛ Pint #624 SUCCESS.
- Docker شغّل PostgreSQL schema/app-role integration suites، rehearsal لقاعدة Neon 18 synthetic schema، encrypted backup/restore، role restrictions، readiness، runtime non-root وrollback rehearsal.
- Security scan انتهى SUCCESS دون فشل HIGH/CRITICAL قابل للإصلاح حسب gate.
- هذا قبول CI للتوثيق والمصدر الحالي فقط؛ لا يثبت اتصال تطبيق Android بخادم حي أو اختيار مزود/تشغيل بريد/Push أو جاهزية Production.


## 93. تحديث تنفيذ Phase16 — إدارة جلسات التطبيق على main — 21 ديسمبر 2026

- **Backend main المتحقق:** `a481b52b6ae5cc085d98889498bc42d52e7f7b89`. البوابات الأربع Docker #881، Security #627، Authentication #503، Pint #625 — جميعها SUCCESS.
- **App main:** الالتزام `b738d43a2be11d8d380eb6c57abcc9a5ce3bf5c5` أضاف شاشة الجلسات النشطة من صفحة تعديل الحساب، قراءة `GET /api/v1/user/devices`، إلغاء جلسة واحدة `DELETE /api/v1/user/devices/{tokenId}`، وإلغاء جميع الجلسات `DELETE /api/v1/user/devices`.
- يرسل العميل `sessionOwner` و`CachePolicy.noStore` في كل طلب. جرى تحويل حقول Laravel `device_name` و`created_at` إلى نموذج الجهاز الحالي. تأكيد الإلغاء مطلوب، وعند إلغاء رمز الجهاز الحالي أو جميع الرموز ينهي SessionViewModel الجلسة المحلية حتى لا تبقى واجهة الحساب مفتوحة برمز ملغى.
- الاختبارات الجديدة تغطي parsing لعقد Laravel، bearer/current-owner guard، مسارات DELETE الفردية والجماعية، malformed payload، وعرض سجلات الأجهزة في الواجهة.
- تم تصحيح smoke/E2E test لتستخدم `GET /health` و`GET /billing/plans` الموجودة فعلاً. أزيلت التوقعات القديمة لواجهات `config/bootstrap` و`ads` و`messages/active` غير الموجودة. E2E الكتابي يبقى opt-in فقط مع URL غير إنتاجي قابل للتخلص منه وموافقة تشغيله عبر متغيرات الاختبار الموجودة.
- **App CI #390:** بدأ للتحقق من هذا الالتزام؛ لم يُقبل بعد في هذا التقرير. إلغاء #388 ليس فشل اختبار، لكن لم يكن إثبات APK كاملاً.
- لا تغييرات Backend runtime/PHP/routes/schema/migrations في هذه الشريحة. Phase16 تبقى IN_PROGRESS حتى اكتمال App CI، وتصميم/تنفيذ reset/verify action links، إثبات Google Android live، multi-device sync E2E، وبيئة staging اصطناعية معتمدة.
- لا مزود بريد/Push/دفع، لا Firebase project/console، لا أسرار، لا تشغيل على production DB أو حسابات حقيقية، ولا deployment أو cutover.


## App CI follow-up — widget-test timeout diagnosis and correction — 21 December 2026

- App commit `b738d43a2be11d8d380eb6c57abcc9a5ce3bf5c5` introduced the signed-in-device screen and client operations against the existing Backend routes.
- App CI #390 failed in the focused Flutter group due to test setup order: EasyLocalization accessed SharedPreferences before the SessionHarness installed its mock. The test setup was corrected in App commit `27a5191cb94f4237b53bceefcae779ed39d6af9f`.
- App CI #391 then passed formatting and Analyze and recorded 554 passing tests, but the new signed-in-device widget test did not settle; its indeterminate loading animation kept `pumpAndSettle` waiting until the 10-minute widget-test timeout. This is a test lifecycle failure, not evidence of a Backend API assertion failure. It did not reach Android ABI tests or APK build.
- App commit `32292eb624e6cc1f01d4ece5b3b013e180112762` replaces the unbounded `pumpAndSettle` in that widget test with six bounded 100 ms frames and an explicit assertion that the authenticated `/api/v1/user/devices` request occurred. This should expose an unresolved request as a direct contract assertion instead of a long timeout.
- App Android CI #392 is running against `32292eb`; Phase16 16E is still CI-PENDING and must not be accepted until the full Flutter, Android ABI/offline and ARM64 APK/audit gates pass.
- Backend main remains `147560a30fdb6346fb33494049a294feaf196a39`. No Backend runtime, route, database, migration or infrastructure changes were made for these App-side test repairs. Backend full CI at source `a481b52b6ae5cc085d98889498bc42d52e7f7b89` remains Docker #881, Security #627, Authentication #503 and Pint #625 — all SUCCESS.
- No live Google, real email, physical-phone-to-staging, production DB, external provider, deployment or production-readiness claim is made.


## App CI #392 result and isolated widget-test correction — 21 December 2026

- App CI #392 also timed out after 10 minutes in the same `signed_in_devices_screen_test`; 554 other focused tests passed. Replacing `pumpAndSettle` with six bounded frames did not resolve the wait, so the previous diagnosis was incomplete.
- The test has now been decoupled from `SessionHarness` and pre-authentication setup in App main commit `94ee9d4b8ef7a5716aa8d9f12456af4c2488a64b`. The UI receives an injected `DeviceRepository` and owner in the widget test; production still resolves the repository/session from `AuthRuntime`. Authenticated bearer, owner-scoping and stale-owner rejection remain independently covered in `device_repository_test.dart`.
- App Android CI #393 is running against `94ee9d4`. The signed-in-device UI/API integration remains unaccepted until CI's focused tests, Android ABI/offline gates and ARM64 APK/audit pass.
- No Backend runtime changes are associated with this repair. Backend source at `a481b52` retained Docker #881, Security #627, Authentication #503, Pint #625 all SUCCESS. No provider, production DB or deployment was touched.


## App CI #394 — Phase16 16E signed-in sessions ACCEPTED — 21 December 2026

- App main validation SHA: `a9e9a5ae68322ac066a6b0dae8bf2132d29d4afb`.
- App Android CI #394 completed SUCCESS; all 33 workflow steps succeeded, including Flutter formatting/analysis, focused Flutter regression tests, Android ABI/offline-download tests, ARM64-only release APK build, ABI/size audit, and artifact/diagnostic uploads.
- The implementation covers the existing Backend Sanctum routes: `GET /api/v1/user/devices`, `DELETE /api/v1/user/devices/{tokenId}`, and `DELETE /api/v1/user/devices`. Client maps `device_name` and `created_at`, uses no-store requests with account-owner scope, asks for confirmation before revocation, and clears local auth state when current/all tokens are revoked.
- Regression coverage verifies token bearer header, current-owner checks, stale-owner rejection, JSON mapping, revoke-one/revoke-all and widget rendering. The UI widget test uses an injected repository; production path uses AuthRuntime's authenticated session.
- CI #390–#393 were intermediate test-harness setup/lifecycle/matcher failures; #394 is the first full run to pass every workflow step. The old statements that #393 is pending are superseded by this acceptance note.
- This establishes automated Flutter/Android build and mocked-contract acceptance only. It does not establish a live Android-to-Backend round trip or production readiness.
- Phase16 remains IN_PROGRESS for recovery/verification action links and real mail (provider disabled), Google Android live E2E, Firebase exchange policy/endpoint, multi-device sync E2E, disposable staging and physical-device verification. No Backend PHP, route, schema, migration, database or infrastructure change was required for 16E.


## App-side Phase16 66D action-link integration — CI pending — 21 December 2026

- App main commit: `b001c8094581fa254af9046f10cf140aa6bd331c`.
- The Flutter client now includes a strict HTTPS `flix.quest/auth/action` parser for `reset-password` and `verify-email`, Android App Link path registration, password reset completion using a separate `password_confirmation` field, public email-verification consumption, and authenticated resend-verification UX.
- Client requests target the existing Backend contracts: `POST /api/v1/auth/reset-password`, `POST /api/v1/auth/verify-email`, and `POST /api/v1/auth/email/verification-notification`. No Backend runtime/API/schema/migration change is required by this client slice.
- Parser tests cover allowlisted host/scheme/path, plus-address email decoding, action-specific token length, positive user ID, unknown action, malformed email and duplicate action/token parameters. Auth repository contract tests assert the reset confirmation payload and public/authenticated verification endpoint behavior.
- App Android CI #396 is running on App commit `b001c80`. Flutter format/analyze and the focused pre-build test suite have passed; Gradle Wrapper generation passed; Android ABI/offline contract tests are still in progress. ARM64 APK build and audit have not completed yet. Do not mark 66D accepted until all Android gates pass.
- External mail remains disabled/fail-closed as designed. The resend action may correctly return the Backend's unavailable response until a mail provider is separately approved and configured. No external mail, Firebase exchange, production credentials, production database or deployment was enabled.
- Phase16 remains IN_PROGRESS; live Google Android E2E, Firebase identity exchange decision, disposable staging and physical-phone validation remain outstanding.


## 94. App Phase16 / Phase66 sync-contract verification — Android CI #402 ACCEPTED — 21 December 2026

- **App main:** `56cd9e73196258739a6b8a20d964e825e60adda1`; **Android CI #402:** SUCCESS, all 33 steps passed. [Workflow #402](https://github.com/m5ham3ds/RAVEN23/actions/runs/50723690316)
- **Backend main at this review:** `9d2465560ac861458f9ed3bebdb176559e2378a6`. Its application/runtime code remains based on the last code-verification SHA `013448688e3816d3edc4dd3f7f0836942e4a99d7`; intervening Backend commits are documentation-only. No Backend PHP, routes, schema, migrations, jobs, database or infrastructure were changed for this app-side slice.
- App Recently Watched now consumes the existing Backend v2 protocol: device-bound Sanctum identity, stable paginated snapshots, validation of snapshot ID/revision/server time, local application before ACK, cursor advancement only after acknowledged revision, and replay of pending local writes after first/full pull ACK.
- The client rejects v2 identity errors without fallback to v1, preserves local pending writes not acknowledged by the server, rechecks the owner before ACK, and uses the same effective timestamp/tombstone precedence as Laravel (server wins ties).
- Test fixtures for guest remap and legacy-owner-transfer now use v2 full-snapshot, ACK and replay response shapes. The Android CI focused suite now includes Recently Watched v2, Bookmark Sync, Wellness repository/engine and existing Playlist/owner-transfer coverage.
- **App CI #402 evidence:** 76 focused Flutter test files / 571 tests passed; Flutter format/analyze passed; 25 Android JVM contract tests passed (22 offline-download/Media3, 3 Mihon ABI); ARM64 release-flavor APK audit passed. APK 45.04 MiB / 47,223,129 bytes, package `com.m5ham3ds.raven23`, `arm64-v8a` only, OAuth signing SHA-1 matched.
- APK artifact `17405104699`; report/diagnostics artifact `17406206058`.
- **Disposition:** 66F accepted as automated client-contract/build verification only. It does not prove a live Android-to-Backend request, cross-device data round trip, Staging capacity, or physical-device behavior.
- **Still open:** Phase16/66G disposable non-production Staging and physical-phone E2E; live Google Android OAuth; real mail delivery (still disabled); Firebase Secure Token/UID mapping and account-linking decision; Preferences account-wide vs per-device language/timezone policy (no Flutter consumer currently exists).
- No production accounts/data, production DB, secrets, real email, external provider, deployment, DNS, migration/cutover or Backend resource was touched. Phase16 remains IN_PROGRESS.

## 95. Phase16 16G1 — real client-to-server HTTP integration accepted without Cloud Staging — 21 December 2026

- Owner direction D-062: skip a separately provisioned Cloud Staging environment for the app/backend integration; continue direct work on `main` only. No new branches.
- App commit `790dc28b922f109288e9797bbd109c597411ec0f` passed [Laravel HTTP Integration #9](https://github.com/m5ham3ds/RAVEN23/actions/runs/50732531622). Backend main tested by that workflow: `ffb20470cb02e03476ba5c5bbe06c979d530b575`.
- The workflow uses a PostgreSQL 16 service scoped to a single GitHub Actions run, guarded loopback database name/host/username and empty DB_URL/DB_MIGRATION_URL; Laravel migrations run only there. It starts Laravel over HTTP and executes Flutter's real Dio/app repositories (not FakeDio).
- PASS: register, same-device re-login with prior token replacement, authenticated profile, device session list, Recently Watched v2 full snapshot + ACK + cursor persistence after ACK, sign-out and unauthenticated rejection. Test printed `00:00 +1: All tests passed!`.
- This accepts 16G1 only. It does not test Render, live OAuth, real mail or a physical phone. Render deployment is not performed; no Neon/production DB/secrets/provider/DNS changes or destructive migration occurred.
- 16G2 physical-device check remains open until the current Backend version is deliberately made available at the API endpoint and the owner installs/tests the APK. Phase16 remains IN_PROGRESS; Google/mail/Firebase/Preferences policies stay open.


## 96. Phase16 16G1 — expanded real HTTP integration: guest upgrade and device-session revocation — 21 December 2026

- App main `cbc4e689f1c6b201241bc2639d21456956551faf` passed [Laravel HTTP Integration #14](https://github.com/m5ham3ds/RAVEN23/actions/runs/50830822360). The workflow checked out and tested Backend main `484479641e382fe17a368ba82c58fa525a7317ba` exactly.
- The run used the real Flutter Dio client, a live Laravel HTTP server, and a per-run ephemeral PostgreSQL service. Database setup remained guarded to the named loopback CI database; all accounts and device IDs were synthetic.
- Both HTTP tests passed. The first covers registration, re-login, profile, device listing, Recently Watched v2 full snapshot/ACK and cursor persistence, then a second device login, revoke-one, confirmation that the revoked token receives HTTP 401 while the primary token remains valid, revoke-all, and confirmation that the primary token also receives HTTP 401.
- The second covers guest-account upgrade: the user ID is preserved, the Sanctum token rotates, the upgraded profile remains available, and the former guest token is rejected with HTTP 401.
- This extends 16G1 to real HTTP guest-upgrade and multi-device session-revocation acceptance. It does not establish Render connectivity, physical-phone behavior, live Google OAuth, or external mail delivery.
- Backend runtime/PHP/routes/schema/migrations were not modified for this App-side test expansion. No Cloud Staging, Render deployment/configuration, Neon/production DB, secrets, DNS, mail, Push, Firebase or payment provider was changed.
- 16G2 phone-to-published-API verification remains open until a compatible Backend version is deliberately available at the configured API endpoint and the owner installs/tests the APK. Phase16 remains IN_PROGRESS; Google/mail/Firebase identity policy and Preferences consumer/policy remain open.

## 97. Composer audit security failure diagnosis and dependency remediation — 24 December 2026

- Owner confirms the Android OAuth Console package is saved as `com.m5ham3ds.raven23`; see `reports/GOOGLE-OAUTH-CONSOLE-SNAPSHOT-2026-12-24.md`. Physical-device Google E2E remains open pending a non-empty ID token and Laravel session.
- Backend commit `d81fd7467d9ec5d56a3d4f39c886039ffc58a763` produced Docker run `51505211300` and Security run `51505211257` failures. Both failed at the shared image build stage because `composer audit` found Medium `GHSA-3jp3-hwvj-8g9p` in locked `league/commonmark 2.10.11`; Authentication `51505211232` and Pint `51505211223` succeeded. Gitleaks and filesystem scanning succeeded; Trivy image scanning was skipped because the image build did not complete.
- The final Docker log included the chained PHP extension check command, but this was not an extension defect: the audit returned non-zero before the extension assertion. The root cause was verified in the full job log and the advisory's affected/fixed range.
- Remediation: `composer.lock` now selects upstream `league/commonmark 2.11.2` from release commit `e1721303431039810a04f0adab57fa1f84524bd7`; no advisory ignore or weakened gate was added. See `reports/COMPOSER-COMMONMARK-SECURITY-REMEDIATION-2026-12-24.md`.
- New four-gate validation on the remediation commit is pending. Do not mark the dependency remediation accepted until Docker, Security, Authentication and Pint all complete successfully on that same SHA.


## 98. Google live sign-in confirmation and dual-credential account-linking implementation — 24 December 2026

- Owner reports a successful physical Android Google sign-in and valid account session for a Google-created identity. A Google attempt for the same Gmail previously used for email/password returned HTTP 409 `email_password_account_exists`; that response came from the Backend's intentionally restrictive linking branch, not from Credential Manager/OAuth failure.
- Owner authorized D-063: allow a second Google credential on an existing password account only when the ID token is cryptographically verified, `sub` is present, `email_verified=true`, normalized email exactly matches, and Google is authoritative for the email (Gmail `@gmail.com` or Workspace with `hd`). Keep `sub` as stable identity; preserve password hash, original provider, name, email, username, profile and administrative verification.
- Backend AuthController implementation commit: `d47d802dc98c4fdcc8133462b1a43babb01961a2`. SQLite coverage verifies Gmail/Workspace linking and both credential methods returning one user ID; non-Gmail third-party email without `hd` remains a 409 and does not modify the account.
- PostgreSQL integration test and workflow selection commit: `e6cee228391eeda1c15513e01d038d4e5a4b31d8`. It exercises PostgreSQL account creation, Google linking, password login and repeat Google login across the same user row and real Sanctum sessions.
- Relevant implementation decision and API contract are recorded in D-063 and `contracts/API-V1.md`. No migration or new route is required; no Google verifier/audience weakening, Firebase Auth, production resource, secret, or deployment change was made.
- Four-gate CI on the latest code head is required. Physical-device acceptance of dual login remains pending: Google and email/password must both log in to the same user/profile after linking.


## تكامل موقع RAVEN23W — 25 ديسمبر 2026

- أضيفت واجهتا القراءة العامتان `/api/v1/public/media/movie/{movieId}` و`/api/v1/public/media/tv/{seriesId}` لصفحات تفاصيل المحتوى في الموقع.
- تستخدمان مفتاح TMDB من متغير البيئة `TMDB_API_KEY` على الخادم فقط، مع allowlist للحقول وتخزين مؤقت 30 دقيقة وحد 30 طلبًا/دقيقة.
- القوائم العامة تستمر عبر المسار الحالي مع الاحتفاظ بـ `Cache-Control: no-store` لتمكين إخفاء القائمة بعد جعلها خاصة.
- عنوان مشاركة القوائم الافتراضي أصبح `https://raven23w.github.io/list`. لم تُغيّر بعد إعدادات Render أو CORS أو أسرار TMDB؛ مفتاح TMDB غير موجود في إعدادات النشر الحالية.
- الحالة: IMPLEMENTED / AWAITING CI AND RENDER CONFIG. لم يثبت بعد نشر الموقع أو اختبار Android App Links من جهاز حقيقي.


## Account-state contract for search and manga — 25 December 2026

- Added authenticated `/api/v1/sync/account-state` with per-user, per-collection JSON documents, optimistic revisions and idempotent operation receipts.
- Collections are allowlisted to `search_history`, `manga_state` and `account_preferences`; document size is bounded to 1 MiB.
- A stale device receives the current server snapshot with `conflict=true`; clients must merge and retry rather than overwrite another device.
- Credentials, signed URLs, device identifiers, numeric Mihon source IDs and local file paths are rejected.
- User data export advances to v4 and includes account-state documents. Account deletion cascades through the new owner foreign keys.
- Backend contract only: Flutter owner partitioning, search/manga snapshot merge and two-device acceptance are still pending.


## Phase 17 — Public bilingual media search API

IMPLEMENTED / DEPLOYED — backend source, API tests and all four CI gates passed on final implementation SHA `27fb64fdcb3a33a47bc39f8f6e66d20b7ed155fc`. Render deployment `dep-dcmut9lckfvc7389hr20` is LIVE on the same SHA.

- [x] Add GET /api/v1/public/media/search with query/language/page validation and route throttling.
- [x] Search TMDB in en-US and ar-SA and merge duplicate movie/TV records.
- [x] Exclude adult/person results and project only public title-card fields.
- [x] Require at least one normalized query token (or its typed prefix) inside a localized/original title; reject a shorter title fragment that is only a prefix of the query word.
- [x] Normalize Arabic alef/hamza forms, diacritics and tatweel.
- [x] Add cached trending-title edit-distance typo correction and corrected_query output.
- [x] Add SQLite Feature coverage for bilingual matches, typo correction, Arabic normalization, validation and upstream cache reuse.
- [x] Extend contracts/api-v1.json and contracts/API-V1.md without changing contract version or any existing route.
- [x] Diagnose live request bursts: in one inspected minute Render logged 100 search requests, 99 HTTP 429 and one HTTP 200. The CORS response included the exact Pages origin; the issue was the prior 20/minute budget combined with a 380ms browser debounce.
- [x] Raise the route budget to 60 requests/minute; latest deployed route uses `throttle:60,1`.
- [x] Docker #51723394414, Authentication #51723394468, Security #51723394356 and Pint #51723394380 all SUCCESS on main SHA `27fb64fdcb3a33a47bc39f8f6e66d20b7ed155fc`.
- [x] Website search pacing and responsive RTL repair deployed in RAVEN23W on site SHA `6c460ca144d675bb0bc42ae214d51d5200c7c6a2`.
- [x] Render CORS response confirmed `Access-Control-Allow-Origin: https://raven23w.github.io`.
- [ ] Observe a fresh end-user/browser search after the latest deployment and confirm HTTP 200 suggestions. No new search request was present in Render logs after the final deploy at report time.


## Phase 18 — Server-rendered social share previews — 25 December 2026

- Added public HTML preview routes for shared movies and series/seasons/episodes under /share/m/{id} and /share/t/{id[.season[.episode]]}.
- Laravel reuses the existing cached TMDB metadata proxy and emits title, concise synopsis, poster/still image, canonical website destination, Open Graph and Twitter Card metadata in the initial HTML response. Social crawlers do not need JavaScript.
- Normal visitors receive a responsive RAVEN23-branded page with a direct handoff to the official Pages URL, preserving the existing Android App Links destination.
- The generated share links are provided by the app to the backend preview host. The preview card is branded, but the visible link domain remains the Render hostname until a custom domain is configured.
- Website homepage metadata now uses a JPEG Open Graph image rather than SVG, while retaining the SVG favicon.
- Automated coverage is added for movie and episode metadata, malformed routes, upstream failures, app URL parsing and share URL generation. Acceptance requires Backend four-gate CI, Website checks/Pages and Android build workflows on their respective final main commits, followed by a real WhatsApp test.


### Phase 18 automated acceptance update — 25 December 2026

Backend source SHA: bd9a0a9ee6fa4bb7db238da6e8316458e4d6f4aa
Render deployment: dep-dcn9co95efls73dfm6jg — LIVE

- [x] Docker validation and complete Laravel Feature suite — workflow #51812845230 SUCCESS; trusted release-evidence signing job SUCCESS.
- [x] Authentication regression suite — workflow #51812845357 SUCCESS.
- [x] Security scans — workflow #51812845333 SUCCESS.
- [x] Laravel Pint validation — workflow #51812845339 SUCCESS.
- [x] Render deployed the same backend SHA and reports LIVE.
- [x] Android CTA uses an explicit intent:// link for package com.m5ham3ds.raven23 on Android, with the canonical HTTPS Pages media URL as browser fallback; non-Android user agents receive the canonical URL directly.
- [x] The website's static root social metadata is deployed separately on website SHA 9e7b0d22074fde7c3aadf51fc171abeaff281615; Website checks #51811938957 and Pages deployment #51811937061 both SUCCESS.
- [x] Latest app parser bounds tests and ARM64 APK workflow #51816390694 passed on app SHA 0778a64eb384f9928478439551a3dc1f5bb43b9f; Laravel HTTP Integration #51816390695 also passed. The RAVEN23-apk artifact was generated (45,013,412 bytes; ID 17861675123).
- [ ] Real WhatsApp card preview and device tap-through remain pending owner-device acceptance. External web tooling could not fetch the public page directly; no claim of real WhatsApp validation is made.


## Phase19 — Unified identity and ADMIN authentication — 25 December 2026

- Decision: one canonical RAVEN23 `users` identity is used by the main app and ADMIN. ADMIN access is a separate server-side membership, not a second user/password account.
- Code slice adds separate MFA-gated admin sessions, Google ID-token entry, owner bootstrap CLI, permission-checked membership administration, and focused feature tests.
- Main RAVEN23 app source remains untouched. Only Backend and ADMIN repositories are in scope.
- Status: CODE + CI ACCEPTED on backend SHA `8d3f6faffba124b17dcbe897dbff3b852349c5e4`; Docker, Authentication Regression, Pint and Security passed, including trusted-main release evidence signing. Production migration `2026_12_25_000028_create_admin_access_tables` is applied in Neon production (batch 7); the five admin tables exist. The owner-approved account `msalah564s@gmail.com` (user 249) has the sole active owner membership (membership 1) and an audit event; MFA awaits first ADMIN sign-in. Render's temporary migration URL/one-off flag were cleared and cleanup deploy `dep-dcnctgl6e07s73fj35r0` is live. Google Android OAuth still requires an Android client for package `com.m5ham3ds.raven23admin` and verified signer SHA-1 `3c9edb8672aaddff3d3dcb653803580fc3ba2d6a` from ADMIN CI.


## CI acceptance — 25 December 2026

**Implementation commit tested:** `8d3f6faffba124b17dcbe897dbff3b852349c5e4` on `main`.

- Docker Validation #51836968057 — SUCCESS, including portable runtime/SQLite tests, PostgreSQL integration with restricted roles, the updated 32-migration Neon rehearsal, synthetic backup/restore, rollback rehearsal, and release-image provenance/SBOM packaging.
- Authentication Regression #51836968158 — SUCCESS.
- Pint Format Validation #51836968137 — SUCCESS.
- Security Scans #51836968097 — SUCCESS.
- Trusted-main release-evidence signing job — SUCCESS; SLSA provenance and SBOM attestations for current and rollback image, immutable manifest signing, and evidence upload all passed.
- The Neon rehearsal confirms 32 current migrations (24 pending applied against the synthetic 9-row legacy ledger, with the historical orphan row retained; final ledger count 33). This is a disposable PostgreSQL CI fixture only.

**Phase19 code/CI gate: PASS.** Production deployment, production migration, and owner bootstrap are not included in CI and have not been run.


## Phase19 production activation — 25 December 2026

- Render production migration deploy `dep-dcncsemc6qcc73d0fn4g` succeeded at 2026-12-25 20:13:23 UTC; logs recorded `Release migrations completed successfully.`
- Neon project `old-forest-30208548`, production branch `br-lively-sound-ak7ixm0b`: migration `2026_12_25_000028_create_admin_access_tables` is in batch 7 and all five admin tables are present.
- The pre-existing verified, non-guest Google-linked user `msalah564s@gmail.com` (user ID 249) was granted the sole active `owner` membership (membership ID 1) inside a guarded transaction. `admin_owner_registry.user_id=249`; `admin_audit_logs` contains `admin.owner.bootstrapped`. No duplicate user, password change, or normal Sanctum session was created.
- MFA remains disabled/un-enrolled until first ADMIN login; the API supplies the TOTP enrollment seed only after credential proof and before session issuance.
- Temporary Render variables `DB_MIGRATION_URL` and `RAVEN23_RUN_MIGRATIONS_ON_START` were set empty after the successful migration; cleanup deploy `dep-dcnctgl6e07s73fj35r0` ended live at 2026-12-25 20:15:39 UTC.
- Admin client login repair and verified APK are recorded in the RAVEN23-ADMIN Phase20 report. The primary RAVEN23 app repository remains untouched.


## Phase 21 — Global device block/restore

Source implementation committed on main. Automated CI and deployed acceptance pending. See `phases/PHASE-21-GLOBAL-DEVICE-BLOCK-AND-RESTORE.md`.


# CI failure repair — release schema, conditional ETag and device access — 28 December 2026

## Findings from Docker validation

- `AdminAuthenticationTest` builds its own focused SQLite schema instead of running the complete migration chain. It still omitted the new `grace_period_hours` column, so the release controller's insert raised a database exception which was returned as a release conflict. The test schema now matches the persisted release contract.
- `AdminReleasesController::update` persisted `grace_period_hours` but had not whitelisted it in request validation. Added the missing server-side validation (0–2160 hours).
- The new release-policy helper reused one fixed owner email while publishing both Android and TV fixtures. The second fixture hit the users email unique constraint; the test helper now generates a fresh email for every release fixture.
- Conditional ETag handling now parses multiple validators and weak validators and returns an explicit Symfony 304 response with no body.

## Revalidation

The above fixes and the new device-ban implementation are committed on main. The current Backend CI run is required to accept them; no CI gate was relaxed.


## CI repair — Pint style

The Docker job for `8b807f0` completed its portable runtime validation and all **297 feature tests / 3,077 assertions passed**, including the new release and device-access tests. It stopped at Pint because `ConfigBootstrapController` used fully qualified Facade class names inside methods.

This repair imports `DB` and `Schema` conventionally and uses the imported Facades. No application behavior or gate is weakened.


Phase 21 follow-up: registered the three device-access capabilities in the administrator delegation allowlist and expanded the maximum selectable permission count to 26. Owner-invite test covers returned permissions.


2026-12-28 security follow-up: updated `nette/utils` 4.1.6 → 4.1.7 to address GHSA-hccp-p4jh-xqp3 / PKSA-n1cr-865k-z8y6 (quadratic-time `toAscii()`/`webalize()` DoS). Composer audit, Docker and Pint gates must revalidate the updated lock.


## CI repair — Neon synthetic legacy rehearsal baseline — 28 December 2026

The Docker workflow applied all 38 repository migrations and passed the PostgreSQL restricted-role and integration tests, then the disposable Neon-shaped legacy rehearsal stopped because its guard expected 36 migration files. The guard counted the two new release/device migrations as unreviewed. Updated the expected count to 38, ledger total to 39 (including the existing single synthetic historical orphan), and pending count to 30. Added direct schema assertions for the new grace-period column and global device-access table/unique device ID. Full Docker and Security revalidation pending; no production database was used.


## Phase 22 — Reinstall-resistant Android stable device identity

The existing installation UUID remains unchanged; optional `device_fingerprint` support adds a namespaced SHA-256 Android ANDROID_ID derivative to device registrations and Sanctum tokens. Device blocking checks either identity, and admin restoration works through any known installation alias. Raw Android ID is never sent or persisted. Source committed; CI and physical-device acceptance pending. See `phases/PHASE-22-STABLE-ANDROID-DEVICE-FINGERPRINT.md`.


Phase22 CI repair: device admin query now selects its grouped `device_fingerprint`; block action resolves the current admin membership before starting its transaction. Docker feature test re-run pending.


Phase22 Neon CI assertion repair: the old rehearsal expected exactly one UNIQUE constraint on `device_access_controls`; it now checks specifically the original `device_id` uniqueness, while separately asserting `device_fingerprint` uniqueness. The new migration completed on PostgreSQL 18; the prior failure was only the stale aggregate constraint count.


Phase22 follow-up test: successful Android sign-in now verifies the optional stable fingerprint is stored in both `user_devices` and the new Sanctum token, and is surfaced by the admin list. CI pending.


## Current-main verification addendum — 29 December 2026

This addendum supersedes earlier CI-pending statements for Backend Phases 20–22. The verified `main` head is `f139d4cb174c3879d5adb6acb2661a4b40dc4cd0`.

- Authentication Regression #52414497028: SUCCESS.
- Laravel Pint #52414497061: SUCCESS.
- Security Scans #52414497130: SUCCESS.
- Docker Validation #52414497087: SUCCESS, including SQLite/PostgreSQL validation, Neon-shaped PostgreSQL 18 migration rehearsal, backup/restore, isolated rollback, and trusted-main signing.
- Docker release bundle artifact: `18100162731`; the signing job generated SLSA provenance, SBOM attestations and a signed immutable manifest for current and rollback images.
- Phase20 release bootstrap/update enforcement, Phase21 global device block/restore, and Phase22 stable fingerprint are source- and CI-accepted on this main lineage.

**Still not accepted:** Render deployment/live bootstrap behavior and physical-device uninstall/reinstall block/restore. No production deployment, release publication, real account/device block, or production database mutation was performed by this verification.


## PHASE14 / PHASE65A — runtime configuration contract reconciliation — 29 December 2026

Backend Phase20 now provides a public release/maintenance bootstrap with ETag/304; it does not implement the full Flutter `BootstrapConfig` document or a general app-config publication surface. Features, branding, network, ads, banners and occasional themes remain missing. Full config cutover remains disabled for fresh-install safety. Contract matrix and recommended DB + ADMIN publication model: `phases/reports/PHASE14A-CONFIGURATION-CONTRACT-RECONCILIATION-2026-12-29.md`. Implementation is awaiting owner approval of the publication mechanism and public/private classification. No production settings or resources were changed.


## Phase14B/14D — versioned public app configuration — 29 December 2026

- Owner-approved design implemented in source: revision/draft tables and one active pointer; published snapshots are immutable; restore creates a new revision.
- ADMIN routes use separate `config.publish` for draft/edit/publish/restore. Existing `config.write` remains maintenance-only.
- Public bootstrap composes validated feature, branding, network, ads, banner and seasonal-theme sections with existing release/maintenance state; ETag covers the resulting payload.
- Strict allowlist rejects `tmdb_api_key`, `laravel_api_url`, unknown keys and non-HTTPS URLs. TMDB credential classification/proxy is still a separate decision.
- New SQLite feature tests and Docker PostgreSQL integration/Neon migration rehearsal are pending current-main CI. ADMIN client publisher surface is in progress.
- No Render deployment, production migration, active release/config publish or production setting mutation was performed.

## Phase14B/14D backend + ADMIN CI acceptance — 30 December 2026

- **Backend accepted:** commit `895e1f593bcc6b1230eb9edbb1a1bcbe2e302991`; Pint, Auth, Security, Docker validation and trusted SLSA provenance all green.
- Docker acceptance: 304 SQLite tests / 3,175 assertions; 2 S3Mock tests / 13 assertions; 45 PostgreSQL integration tests / 773 assertions (2 optional skipped); Neon PostgreSQL 18 legacy ledger successfully migrated with 40 current migrations and one historical ledger entry preserved; encrypted/full-schema restore and rollback traffic rehearsal passed.
- The new versioned app-config revision/state tables were verified in PostgreSQL and Neon rehearsal. The initial active pointer is null, and the second migration pass is idempotent.
- ADMIN publisher client independently accepted by Android CI run `52619835823`.
- Public allowlist and permission separation remain in force: `config.publish` is distinct from maintenance-only `config.write`; TMDB private credential and internal Laravel URL stay excluded.
- App-side Laravel contract/HTTP E2E has passed, but Android APK + focused Android ABI/offline suite is still pending. Keep `MigrationFlags.config` disabled and do not call end-to-end migration accepted yet.
- No Render deploy, production DB migration, config publication or production setting mutation.
