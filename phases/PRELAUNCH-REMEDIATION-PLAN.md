# خطة إغلاق العوائق الحرجة والمرتفعة والمتوسطة قبل نشر RAVEN23 Backend

**التاريخ:** 10 ديسمبر 2026  
**المستودع:** `m5ham3ds/RAVEN23-BACKEND` — **الفرع:** `main` فقط  
**آخر SHA اجتاز البوابات الأربع:** `4981ade08ded1c607b88f2414d7ee9d91fe398c9`؛ Docker #778 وSecurity #524 وAuthentication #400 وPint #522 كلها SUCCESS على الالتزام نفسه (10 ديسمبر 2026). Docker #778 اجتاز أيضاً rollback rehearsal والتبديل المعزول وتوقيع أدلة الإصدار الحالية والسابقة.
**النطاق:** Backend فقط، بموجب D-054.

## 1. الهدف وحدود الخطة

إغلاق كل ما يمكن معالجته داخل Backend من النواقص الحرجة والمرتفعة والمتوسطة، وإعداد شروط النشر في قائمة قبول منفصلة. لا يعني ذلك السماح بالنشر الآن؛ أعمال المزودين والبيانات الحية والـsecrets والـdeployment تبقى محجوبة بقرارات D-050/D-051 وموافقة المالك.

الثوابت:
- `main` فقط؛ لا فروع إضافية.
- D-054: لا قراءة أو تعديل لمستودع Android حتى إعادة فتحه صراحة.
- D-050/D-051: لا اختيار أو تفعيل نهائي للاستضافة أو DB أو object storage أو mail أو Push أو payment أو monitoring أو DNS قبل إكمال تطوير Backend وموافقة المالك.
- D-056: Render + Neon + Cloudflare R2 مرشح اقتصادي للتقييم فقط.
- D-057: كل مزود قابل للاستبدال منفرداً دون تغيير Domain أو API.
- لا production migrations، أو deploy، أو نقل بيانات حقيقية، أو تعديل أسرار/موارد خارجية ضمن العمل الحالي.

## 2. تعريف الأولوية

| الرمز | المعنى | قاعدة التنفيذ |
|---|---|---|
| P0 — حرج | قد يسبب كشف بيانات أو فقدها أو يمنع اعتماد الهوية/قاعدة البيانات | يعالج أولاً، والنشر محجوب حتى الإغلاق أو استثناء مكتوب |
| P1 — مرتفع | نقص أساسي في الحساب أو API أو التشغيل أو توافق المنتج | يغلق قبل الإصدار الذي يعتمد عليه |
| P2 — متوسط | موثوقية أو سعة أو صيانة أو وظيفة تجارية/إضافية | يغلق حسب نطاق الإصدار، أو يؤجل بقرار واضح |
| GATE — شرط نشر | إجراء تشغيلي لا يغلق بتعديل الكود فقط | يحتاج دليلاً وموافقة مستقلة |

## 3. سجل العوائق

### P0 — حرج

| ID | العائق والحالة | الإجراء ومعيار الإغلاق |
|---|---|---|
| P0-01 Private media | **CLOSED — code/CI acceptance 9 Dec 2026.** 08L streaming وS3-compatible no-ACL وowner/checksum/expiry اختبارات اجتازت؛ إثبات bucket provider حقيقي يبقى بوابة staging مستقلة. | تم قبول Feature + PostgreSQL + S3Mock tests وDocker/Security/Authentication/Pint على SHA واحد. راجع تقرير إغلاق A؛ لا يعني ذلك اختيار أو تفعيل مزود تخزين خارجي. |
| P0-02 DB schema drift | **OPEN / PRODUCTION HOLD — synthetic CI rehearsal accepted 10 Dec 2026; live Neon discrepancy unresolved.** تقرير Neon read-only بتاريخ 3 ديسمبر رصد 25 migration حالية مقابل 9 ledger rows: 17 migration حالية غير مسجلة وسجل تاريخي واحد لا يقابله ملف حالي. | اجتاز Docker #759 تمرين Neon-shaped PG18 الاصطناعي (17 migration معلقة + حفظ historical ledger row + idempotent second pass)، encrypted backup/restore، وfull-schema restore comparison. هذا يثبت rehearsal tooling فقط. يبقى الهدف الفعلي والـledger/rows/schema والنسخة الاحتياطية الحقيقية غير متحقق منها؛ القاعدة HOLD حتى source/target approval وbackup/restore معزول ومقارنة وخطة forward migration معتمدة. لا تشغيل migrate استكشافياً على Neon. |
| P0-03 Firebase identity | `POST /api/v1/auth/firebase/exchange` غير موجود؛ Google verifier ليس Firebase Secure Token verifier. سياسة إنشاء/ربط الحساب وفحص disabled/revoked لم تعتمد. | لا auto-link عبر البريد ولا ثقة بـUID من العميل. اعتماد السياسة أولاً ثم verifier مستقل وجدول mapping فريد واختبارات التزامن والتعارض وعدم إصدار token قبل اكتمال الربط. |
| P0-04 Data owner migration | Phase12A لم تغلق كلياً؛ synthetic CI لا يساوي قبول نقل حقيقي. | snapshot ثابت وACK/delta/conflict/cursor handling وrollback في بيانات اصطناعية، مع حفظ المصدر. Phase12B/12C تتطلبان backup/restore وموافقة مباشرة. |
| P0-05 Security boundary | الكود وCI يثبتان عدة حواجز، لكن إعدادات Staging الحية وsecret rotation وnetwork allowlists غير مقبولة بعد. | مراجعة app/migrator identities وTLS وCORS وtrusted proxies وsecret injection، ثم أدلة Staging بعد اعتماد المزود. |

### P1 — مرتفع

| ID | العائق والحالة | الإجراء ومعيار الإغلاق |
|---|---|---|
| P1-01 Account recovery | منطق verification/reset موجود، لكن الإرسال الخارجي معطل؛ forgot-password يرجع 503 عندما mail غير جاهز. | إكمال mail sink/action URL/retry tests الآن؛ اختبار delivery فعلي لاحقاً بعد اختيار وموافقة مزود البريد. |
| P1-02 Google OAuth | verifier موجود، لكن الاختبارات الاصطناعية لا تثبت OAuth حقيقياً على Android. | Backend tests تستمر؛ E2E الحقيقي عند إعادة فتح D-054 واعتماد Staging. |
| P1-03 Sync/snapshot contracts | Phase07 مكتملة وفق تقارير الإغلاق، لكن Phase12A تشمل أوسع من sync اليومي: owner mapping وsnapshot/ACK/delta. | تثبيت replay/idempotency/tombstone/conflict/rollback في Backend؛ client-owned acceptance ينتظر D-054. |
| P1-04 Missing API contracts | 41 route records؛ Firebase exchange وplaylist import وBootstrap وannouncement/message-read غير موجودة. | لا endpoints بالتخمين؛ مطابقة التطبيق بعد إعادة فتح المستودع، وقرار source-of-truth/privacy قبل Phase14/15. |
| P1-05 Phase08 | Outbox/queue/retry/dead-letter وتسجيل Push موجودة؛ تدقيق E1 وثق retention/fan-out/kill-switch gaps؛ لا sender حقيقي أو mail/storage provider staging. | إكمال backend-neutral remediation والاختبارات. لا external mail/Push/storage قبل موافقة D-050/D-051، واعتماد retention وfan-out limits وpause semantics. |
| P1-06 Release enforcement | البوابات تنجح لكن `main.protected=false`. | تنفيذ 10B يدوياً بصلاحية Admin بعد اكتمال الخطة، وإثبات required checks وPR/review enforcement. |
| P1-07 Operations | Backup/restore والـrollback مثبتة في CI اصطناعي فقط؛ لا backup حي أو alerts أو RPO/RTO مقاس. | runbooks ومؤشرات محايدة الآن؛ backup/restore/alerts الفعلية على Staging لاحقاً بموافقة. |

### P2 — متوسط

| ID | العائق والحالة | الإجراء ومعيار الإغلاق |
|---|---|---|
| P2-01 Capacity | لا توجد حتى الآن بيئة Backend فعلية/Stage أو baseline قياس خدمة؛ اختبارات CI الاصطناعية لا تمثل حمل مستخدمين. | أداة G4 profile validation أصبحت CI-ACCEPTED. **لا يُطلب ملء workload profile الآن**: أولًا بيئة disposable غير إنتاجية بموافقة مستقلة، تشغيل Backend وقياس baseline؛ ثم تستمد معدلات الأحمال والحدود من القياسات ومتطلبات المنتج، وتعتمد قبل أي controlled load test. |
| P2-02 Retention/cost | quota الافتراضية غير محدودة والتنظيف معطل؛ E1 أثبت عدم وجود outbox payload cleanup أو subscription stale-expiry policy. قرارات retention/egress/cost مؤجلة. | اعتماد مدد retention للـsent/failed/pending، redaction آمن مع حفظ audit key، stale subscription expiry، limits/egress/cost واختبارات حدودها. |
| P2-03 Playlist import | TMDB/IMDb import غير منفذ. | شريحة مستقلة بعد اعتماد source-resolution contract؛ ليس شرطاً للحسابات الأساسية. |
| P2-04 Commercial billing | 09A–09F منفذة برمجياً؛ `purchases_enabled=false` و`plans=[]`. | تبقى المشتريات معطلة؛ استكمال الأسعار والشراء/webhooks بعد قرار تجاري ومزود دفع. |
| P2-05 Bootstrap/announcements | Phase14/15 محجوبتان عند عقد النشر/المصدر/الخصوصية. | تنفذان فقط إذا تم اعتمادهما للإصدار وبعد قبول DTO وsource-of-truth والنشر. |

## 4. الأقسام التنفيذية A–H

| القسم | الأولوية | المحتوى | بوابة الخروج |
|---|---|---|---|
| A — Private Media Safety & Streaming | P0 | streaming، adapter no-ACL، الخصوصية، owner-scope، checksum، expiry، compensation | Feature + PostgreSQL + S3Mock tests ثم بوابات CI الأربع على SHA واحد |
| B — Identity & Account Recovery | P0/P1 | Backend-neutral auth recovery and Google verifier hardening accepted on `05f7af0`; Firebase project/UID/link policy and real mail/Android integrations remain deferred | Docker #759, Security #505, Authentication #381 and Pint #503 pass on one SHA for the neutral slice. Firebase exchange/UID mapping remains blocked until owner identity decisions; real mail delivery later. |
| C — Database & Migration Integrity | P0 | Neon-shaped legacy rehearsal، reconciliation، encrypted backup/restore comparison، full-schema restore | **Synthetic CI rehearsal ACCEPTED** on `05f7af0` / Docker #759: ledger/schema/rows/sequences/constraints/indexes/fingerprints compared successfully in disposable targets. **Live Neon reconciliation remains OPEN / PRODUCTION HOLD** until real source/target, actual backup/restore and owner approval. |
| D — Sync, Snapshot & Contracts | P0/P1 | D1 owner-approved; D2 Bookmark/Playlist cursor guards, D3 90-day tombstone retention/ACK regression coverage, and D4 RecentlyWatched bounded pull are implemented and CI-accepted in Backend. D4 uses per-device materialized snapshots, HMAC-bound continuation cursors, read-only paging, final-page ACK gating and bounded cleanup. | D4 accepted on `63de2a07e94c907905bb7e341884f6bca6170876`; Docker #816 / Security #562 / Authentication #438 / Pint #560 all pass. D5 global device barrier/manifest/delta remains Flutter-owned and blocked by D-054; Firebase identity and 12B/12C remain decision/approval gated. |
| E — Notifications & Runtime APIs | P1 | mail sink/outbox/retry/dead-letter؛ E2 retention/replay/fan-out/kill-switch policies accepted on `d6b8a466`; Push remains disabled | E2 Backend code/CI accepted؛ real mail/Push providers, native idempotency, staging, Bootstrap/Announcements remain externally/contract gated |
| F — Subscription & Entitlements | P2 | plans/entitlements/wallet/purchases عند الحاجة | قرار منتج وقواعد معتمدة قبل تفعيل التجارة |
| G — Reliability, Capacity & Operations | P1/P2 | G1 queue aggregate, G2 heartbeat, G3 attempt telemetry and G5 driver-aware queue health/failed-job counts accepted; G4 readiness audit recorded | G4 capacity/load execution still requires approved workload shape and acceptance bounds; alerts, monitoring and production DR remain gated |
| H — Release & Pre-Publish Gate | GATE | 10B، Staging، secrets/TLS، tested digest، rollback، go/no-go | جميع البوابات مغلقة وموافقة المالك؛ لا registry push/deploy/cutover قبلها |

## 5. ترتيب التنفيذ

1. القسم A أولاً لحماية ملفات المستخدم ومعالجة buffering وACL incompatibility.
2. القسم B: شريحة Backend-neutral مقبولة؛ Firebase والسياسات/التكاملات الحقيقية تبقى fail-closed إلى قرار المالك.
3. القسم C: rehearsal الاصطناعي مقبول على CI؛ P0-02 live Neon ما زال HOLD ولا توجد migration إنتاجية.
4. القسم D: D1 معتمد؛ D2 cursor guards وD3 retention/ACK وD4 bounded RecentlyWatched pull أصبحت Backend CI-ACCEPTED. D4 مثبت بـmaterialized per-device snapshot وHMAC cursor وread-only continuation وACK بعد الصفحة الأخيرة وcleanup محدود. لم تثبت أي خسارة بيانات حية. الشريحة التالية D5 (global device barrier/aggregate manifest/durable delta) مملوكة لمستودع التطبيق وتنتظر إعادة فتح D-054؛ لا تُقرأ أو تُعدل ملفات Flutter قبل ذلك. Firebase exchange ينتظر قرارات project/UID/revocation/identity-link؛ 12B/12C تبقيان gated.
5. القسم E: اكتمل E1 static audit؛ يعالج backend-neutral gaps فقط بعد اعتماد retention/fan-out/kill-switch policy، مع إبقاء mail/Push disabled حتى provider approval.
6. القسم G للقياس والتعافي واختبارات السعة.
7. القسم F عند اعتماد أن monetization جزء من الإصدار.
8. القسم H بعد إغلاق الشروط والموافقات.

## 6. شروط النشر الإلزامية

- [ ] كل P0 مغلق أو له استثناء مكتوب محدد المخاطر.
- [ ] Docker وSecurity وAuthentication وPint ناجحة على SHA واحد.
- [ ] Gitleaks/Trivy/Composer audit بلا HIGH/CRITICAL قابلة للإصلاح.
- [ ] `main` محمي وrequired checks مفعّلة (10B).
- [ ] نفس OCI image digest المختبر هو الذي ينتقل للنشر، مع provenance وSBOM وrelease manifest.
- [ ] Staging معزولة وTLS/CORS/trusted proxies/roles/secrets مقبولة.
- [ ] Backup مشفر استُعيد إلى هدف مستقل، وقورنت schema/rows/constraints/indexes/sequences/ledger.
- [ ] تخزين الملفات خاص فعلياً على الهدف، بلا ACL غير مدعوم؛ اختبارات upload/download/unauthorized/expiry/delete/restore ناجحة.
- [ ] Mail/Push/Payment مختبرة عند تفعيلها؛ وإلا تبقى disabled ولا يعتمد عليها التطبيق.
- [ ] اختبارات auth/session/revoke/sync/API contract على Staging دون بيانات إنتاج.
- [ ] load profile واقعي ونتائج P95/5xx/DB/queue موثقة.
- [ ] backup/restore/alerts/RPO/RTO/runbooks/rollback مجربة.
- [ ] موافقة المالك على provider/region/budget/secrets/deploy/cutover كل على حدة.

## 7. ما يؤجل صراحة

- اختيار مزودي الاستضافة/DB/storage/mail/Push/payment/monitoring/DNS والمنطقة والخطة، وإنشاء موارد أو credentials/secrets.
- نشر OCI image إلى Registry أو Staging/Production deployment أو DNS cutover.
- أي migration أو نقل أو استعادة إلى بيانات مستخدمين حقيقية قبل backup وموافقة مباشرة.
- sender فعلي للبريد أو Push واختيار FCM/OneSignal؛ flags تبقى على الوضع الآمن.
- المدفوعات/Top-up/pricing ما لم يعتمد إطلاق تجاري.
- لوحة إدارة وإدارة الإعلانات وBootstrap إن لم يعتمدها مالك المنتج.
- اختبار Android أو فتح مستودع التطبيق حتى إعادة فتح D-054 صراحة.

## 8. معايير إغلاق الشريحة

لا تغلق الشريحة بمجرد إنشاء الملفات أو build. يلزم تقرير، قائمة ملفات وجداول، Feature/PostgreSQL/security tests، نجاح البوابات الأربع على SHA واحد، تحديث STATUS/MASTER_PLAN/README/phase report، وتصنيف الحالة COMPLETE أو IN_PROGRESS أو WAITING_EXTERNAL أو DEFERRED_BY_OWNER.

## 9. الوضع الحالي

- القسم A مقبول على مستوى الكود وCI في 9 ديسمبر 2026. SHA: `740d21825a7918853908af63a479d64f9e14eeb7`; Docker #750 وSecurity #496 وAuthentication #372 وPint #494 جميعها SUCCESS على الالتزام نفسه. Docker أكمل أيضاً وظيفة توقيع أدلة الإصدار الموثوق.
- 08L streaming/no-ACL مقبولة في CI؛ يبقى اختبار مزود حقيقي وسياسة bucket private على Staging مؤجلاً وفق D-050/D-051. Phase08 العامة تبقى IN_PROGRESS لبقية mail/Push/provider/retention/cost gates.
- بدأ القسم B — Identity & Account Recovery. الأعمال المحايدة المسموح بها تشمل تثبيت fail-closed mail action URL checks، retryable Google verifier dependency failures، واختبارات conflict/claim trust وعدم إصدار token قبل إكمال ربط الهوية.
- Firebase exchange لا يزال DEFERRED_BY_OWNER / WAITING_DECISION: لا route أو migration أو verifier أو Firebase credentials قبل اعتماد قرارات القسم 8 من `PHASE-12A-FIREBASE-SESSION-EXCHANGE-CONTRACT.md` وبموجب D-050/D-051. لا email auto-link ولا ربط تلقائي بحساب password/Google.
- البريد الخارجي وGoogle Android E2E الحقيقيان يظلان WAITING_EXTERNAL حتى مراجعة موحدة للمزودين والإعدادات والموافقة؛ `RAVEN23_AUTH_MAIL_ENABLED=false` هو الوضع الافتراضي.
- لم يطرأ تغيير على API manifest أو migrations أو بيانات حية أو secrets أو مزودين أو deploy. لا مستودع Android ضمن النطاق، وD-054/main-only مستمران.

## 10. تحديث تنفيذ الأقسام B/C وبدء D — 10 ديسمبر 2026

- القسم B المحايد للـBackend مقبول على SHA 05f7af0: Docker #759 وSecurity #505 وAuthentication #381 وPint #503 كلها SUCCESS. Firebase exchange وmail/provider الحقيقي ما زالا مؤجلين.
- القسم C الاصطناعي مقبول في Docker #759: PG18 legacy rehearsal، encrypted backup/restore، وfull-schema restore كلها PASS؛ هذا لا يغلق live P0-02 أو Phase12B/12C.
- المرحلة التالية هي القسم D داخل Backend فقط: مراجعة مكونات snapshot/delta/ACK/conflict/cursor الموجودة والاختبارات المرتبطة قبل أي تغيير في schema أو API.

## 11. تدقيق القسم D — 10 ديسمبر 2026

تمت مراجعة الخمسة sync domains والـprivate-media journal. النتيجة ليست D acceptance؛ هي baseline audit تحدد ما هو موجود وما بقي:

- Wellness has a signed HMAC cursor bound to user, since revision and snapshot revision, and test evidence for stable pagination/corrupt cursor recovery.
- Bookmark/Playlist have stable high-water pagination, but use unsigned numeric change IDs and lack tests for corrupt/cross-owner cursor reuse.
- Recently-watched deletes server tombstones after 90 days and relies on client full-pull cadence; no server retention floor forces full resync for an old incremental checkpoint. Pull is unbounded.
- `user_sync_revisions` tracks owner/domain revision, not per-device ACK or a global six-store snapshot.
- Private-media snapshot/delta is independently guarded by its own journal/write lock; it does not create a cross-domain epoch.
- Phase12A device manifest/global barrier remains app-owned and blocked by D-054.

D1 is a non-approved contract draft. D2 static cursor-safety review is recorded; adversarial tests and any guard remain blocked until invalid-cursor/full-resync semantics are approved. D3 retention-floor and D4 bounded-pull work remain contract-gated. D4 requires immutable event history or a materialized snapshot/session to guarantee a complete paged view when current-state rows are overwritten. D5 remains app-owned unless D-054 is explicitly reopened.


## 12. D2 — Cursor safety readiness audit — 10 December 2026

The detailed review is recorded in `reports/PRELAUNCH-SECTION-D2-CURSOR-SAFETY-READINESS-2026-12-10.md`.

- Bookmark and Playlist change queries remain scoped to the authenticated owner, so the audit did not establish a cross-owner data disclosure.
- Their returned cursors are unbound auto-increment row IDs. A cursor from another owner or an arbitrary high value can move the current owner's `id > cursor` boundary past eligible changes. This is a potential silent omission/completeness defect.
- Existing tests cover owner-scoped operations and normal high-water pagination, but not foreign-owner, high, unknown, wrong-domain, or out-of-window cursor reuse. Adversarial executable reproduction is NOT TESTED.
- D2 implementation remains WAITING_DECISION until D1 defines the explicit invalid-cursor/full-resync response and compatibility semantics. No runtime/API/schema change was made.
- D-054 continues to block the application repository; Phase12A remains IN_PROGRESS and 12B/12C/13B remain gated.


## 13. D3 — RecentlyWatched tombstone retention readiness audit — 10 December 2026

The detailed static audit is recorded in `reports/PRELAUNCH-SECTION-D3-TOMBSTONE-RETENTION-READINESS-2026-12-10.md`.

- On baseline `3e9da07427ba5309fc4834988c9c3c3bf9dd509a`, the controller prunes tombstones older than 90 days after processing the incoming batch and before pull; it has no retained-revision floor or durable per-device download ACK.
- The source path permits a later stale active upload to be inserted after the tombstone has been pruned. This is a potential integrity failure, not evidence of actual production data loss.
- Existing tests cover tombstone precedence while the marker still exists; they do not cover retention-boundary behavior or stale upload after purge.
- D3 static audit is COMPLETE. Runtime/schema/API implementation remains WAITING_DECISION until D1 defines device expiry, retention/ACK, invalid-checkpoint/full-resync response, and pending-operation preservation. No runtime/API/schema change was made.

## 14. D4 — RecentlyWatched bounded-pull readiness audit — 10 December 2026

The detailed static review is recorded in `reports/PRELAUNCH-SECTION-D4-BOUNDED-PULL-READINESS-2026-12-10.md`.

- `RecentlyWatchedSyncController::pullRows()` has no pull limit or continuation cursor and materializes all matching rows with `get()`; the upload limit of 450 does not cap response size.
- `user_recent_media` stores one mutable current row per owner/type/media ID. Because uploads overwrite that row and its revision, a `snapshot_revision` ceiling alone cannot make multiple HTTP pages complete under concurrent updates.
- Correct paging requires an approved immutable change journal, materialized server snapshot/session, or another design that can retrieve the exact historical versions selected by the page's high-water mark.
- Current Feature/PostgreSQL tests do not prove response bounds, continuation/replay, high-volume behavior, or concurrent-update completeness across pages.
- D4 static readiness audit is COMPLETE; D4 runtime/API/schema implementation remains WAITING_DECISION under D1. No route, response, migration, controller, or test change was made.
- D5's device-wide barrier/manifest remains app-owned under D-054.

## 15. CI close-out لاعتماديات Composer وRollback وD4 — 10 ديسمبر 2026

- الالتزام المقبول: `4981ade08ded1c607b88f2414d7ee9d91fe398c9`.
- قفل الاعتماديات يتضمن Laravel Framework `v13.46.0)، Guzzle `8.6.5)، Symfony HTTP Foundation/Kernel `v8.2.1)، وCarbon `3.15.2`. الحد الأدنى في manifest هو Laravel `^13.46` وGuzzle `^8.6.5`.
- Composer audit باقٍ مفعلاً؛ الاستثناءات محددة بالمعرفين `PKSA-4hy6-m98j-dz9f` و`PKSA-8qx3-n5y5-vvnd` فقط مع مبررات عدم انطباق نطاقات التنبيه على Laravel 13. لا تعطيل للتدقيق ولا تجاهل واسع.
- البوابات الأربع على نفس SHA:
  - Docker #778 — SUCCESS: https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/48592379194
  - Security #524 — SUCCESS: https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/48592379181
  - Authentication #400 — SUCCESS: https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/48592379273
  - Pint #522 — SUCCESS: https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/48592379253
- Docker #778 اجتاز بناء الصورة واختبارات SQLite/PostgreSQL وS3Mock، والأدوار المقيدة، وتمرين PostgreSQL 18 الاصطناعي، والنسخ الاحتياطي المشفر والاستعادة، والـnon-root smoke. كما أعاد بناء rollback baseline المصحح وأثبت HTTP 200 → 502 → 200 على loopback فقط.
- Trusted-main signed evidence اجتاز: SLSA provenance وSBOM للصورة الحالية وصورة rollback، release manifest موقّع وغير قابل للتغيير، والتحقق من hashes ومراجع المصدر. لا نشر أو registry push أو استعمال production resources.
- تم تصحيح فشل Docker #777 بتحديث rollback target من Laravel قديم لا يجتاز composer audit إلى `e434dda051b139388fa6baf95cebf547a53b505b` الذي يحمل نفس قفل Laravel/Guzzle المصحح. لا تغيير في بوابات الأمن.
- D4 readiness audit مكتمل كتدقيق ساكن فقط؛ bounded pull لا ينفذ قبل اعتماد D1 واختيار مصدر snapshot تاريخي (immutable journal أو materialized snapshot/session). D2/D3 runtime كذلك ينتظران قرارات D1؛ D5 يبقى app-owned ومحجوباً بقرار D-054.

## 16. E1 — Phase08M notification outbox retention and provider readiness — 10 December 2026

تفاصيل التدقيق في `reports/PHASE-08M-NOTIFICATION-OUTBOX-RETENTION-AND-PROVIDER-READINESS-2026-12-10.md`.

- تم تأكيد الضوابط القائمة: encrypted transactional outbox، HMAC idempotency، afterCommit، relay كل دقيقة، حد dispatch الافتراضي 100 والأقصى 500، lease/retry/dead-letter، encrypted queue jobs، owner-scoped subscriptions، وتقرير status aggregate redacted.
- **E08M-01:** لا يوجد outbox retention/cleanup؛ encrypted payloads في sent/failed تبقى حتى حذف المستخدم أو إجراء يدوي. يلزم قرار مدد منفصلة وسياسة redaction/replay.
- **E08M-02:** Push fan-out يستخدم `get()` لكل subscriptions دون per-account cap أو stale expiry؛ يلزم حد/سياسة expiry وحدود batch.
- **E08M-03:** إيقاف Push يمنع relay من إعادة dispatch، لكن وظيفة سبق إدخالها الطابور قد تستهلك retries وتصبح failed؛ الاختبارات الحالية لا تحسم pause-vs-cancel semantics.
- **E08M-04/E05/E06:** لا sender FCM/OneSignal فعال؛ mail readiness لا يثبت مزوداً حقيقياً؛ header idempotency لا يثبت exactly-once عبر SMTP. تبقى adapters/provider-native idempotency/staging WAITING_EXTERNAL.
- **E08M-07:** status command موجود، لكن لا alerting evidence لـqueue lag أو oldest pending أو failed/expired claim.
- E1 static readiness audit COMPLETE؛ **Phase08 لا تغلق** قبل قرارات D-050/D-051 وموافقة retention/fan-out/kill-switch/provider/staging. لا runtime/API/schema change في هذه الشريحة.


## 17. E2 — Notification lifecycle policy implementation accepted — 15 December 2026

- **Accepted SHA:** `d6b8a466803631e84e024062326fdf3214188448`; Docker #841, Security #587, Authentication #463 and Pint #585 all SUCCESS on the same commit.
- Outbox sent payloads are redacted after 7 days; failed payloads after 30 days. Audit records and idempotency keys remain. Pending/processing payloads are never pruned.
- Manual replay is restricted to failed, unredacted records within the 30-day window. Expired/redacted payloads are rejected.
- Push registration is capped at 10 active subscriptions per user/provider; subscriptions older than 90 days are stale. Legacy null last_seen_at is retained conservatively.
- The global Push kill switch is pause semantics: a pre-enqueued/processing Push job returns to pending, clears its claim, consumes no attempt and resumes through relay when re-enabled.
- SQLite Feature and PostgreSQL Integration coverage includes retention boundaries, replay boundaries, stale subscription cleanup, cap enforcement and pause → re-enable → same-idempotency-key delivery.
- Scheduler jobs are provider-neutral and bounded; Mail/Push remain disabled by default. No sender adapter, credential, provider staging, external send or production setting was activated. Phase08 remains IN_PROGRESS.

## 18. G1 — Queue and Outbox provider-neutral telemetry — 10 December 2026

Implementation report: `reports/PRELAUNCH-SECTION-G1-QUEUE-STATUS-IMPLEMENTATION-2026-12-10.md`.

- **Accepted:** `notifications:outbox-status --json` now includes `queue_connection` and `queue_depth_by_queue` through Laravel's queue abstraction, as driver-reported `reported_size`. This value is separate from outbox lifecycle counts; configured queues are derived from `QUEUE_WORKER_QUEUES`. For Laravel 13.46 database queues, `size()` includes reserved rows, so this metric is not a normalized ready-job count.
- SQLite Feature: 188 passed / 2,072 assertions; PostgreSQL Integration: 34 passed / 605 assertions (two optional S3-only skips); S3Mock: 2 / 13. Docker #787, Security #533, Authentication #409 and Pint #531 all SUCCESS on SHA `92aeb491b47e0b7dcd53f30b0e38691e7523374e`.
- Docker completed rollback rehearsal and trusted-main signed SLSA provenance/SBOM for current and rollback images plus signed immutable release manifest. Artifact `16456565912` is the release bundle.
- **Still open:** worker heartbeat, oldest queued-job age, enqueue/consumption latency, failed queue-job aggregates across non-database drivers, alert thresholds/destinations and live monitoring. Do not turn this aggregate status command into a false readiness or delivery claim.
- Phase13A remains design-only/measurement preparation; Phase13B remains WAITING_DEPENDENCY. No monitoring provider, alert destination, threshold, secret or production resource was configured.


## 20. G2 — Worker heartbeat and queue-latency readiness — 10 December 2026

The Backend-only source review is recorded in `reports/PRELAUNCH-SECTION-G2-WORKER-HEARTBEAT-LATENCY-READINESS-2026-12-10.md`.

- Pinned Laravel 13.46 lifecycle events provide process-start/loop/stop and job-attempt hooks.
- A worker display name is not a unique identity; each process needs its own random instance UUID.
- Graceful stop is not emitted on every crash/forced termination. Report raw last-seen age until an owner-approved stale threshold exists.
- The `Looping` listener must return `null` or it can stop the worker loop; telemetry persistence must be throttled and fail open.
- Execution duration can be collected from `JobAttempted`; the payload's `createdAt` is enqueue-to-attempt age, not pure ready-queue wait when delay/retry is present.
- A durable SQL heartbeat registry is a provider-neutral candidate; the cache default is not guaranteed to be cross-process/shared under all supported settings. A per-process table requires an approved retention/cleanup horizon.
- **G2 static audit COMPLETE; runtime instrumentation WAITING_OWNER** for heartbeat cadence, record retention and stale classification. No schema/code/alert/provider change was made.

## 21. G2 — Worker heartbeat runtime implementation accepted — 15 December 2026

- **Accepted SHA:** `d6b8a466803631e84e024062326fdf3214188448`; Docker #841 (32/32), Security #587 (12/12), Authentication #463 (12/12) and Pint #585 (7/7) all SUCCESS on this exact commit.
- Per-process random UUID, non-unique display label, connection/queue list, start/last-seen/stop timestamps, current-job marker, execution duration and success/failure attempt counters are implemented through Laravel 13.46 lifecycle events.
- Owner-approved settings: 60-second heartbeat cadence, 30-day telemetry retention, 180-second stale-unclosed classification threshold. Stale means “heartbeat age exceeds threshold”; it does not prove a process is dead.
- `queue-workers:status --json` reports aggregates only. `queue-workers:prune` performs bounded cleanup. Telemetry writes fail open and do not stop queue execution.
- SQLite and PostgreSQL tests cover distinct UUIDs for same-named workers, heartbeat throttling, job attempt outcomes, graceful stop, stale reporting, retention and DB failure behavior.
- No monitoring vendor, alert destination, threshold policy beyond the approved stale classification, live worker or production resource was configured.
- **Disposition:** G2 runtime implementation is ACCEPTED as provider-neutral Backend code/CI. G3 is now accepted below; workload capacity remains a separate gated exercise.

## 22. G3 — Bounded queue attempt age and execution-duration telemetry accepted — 15 December 2026

- **Accepted SHA:** `6a28ccb928abe08fe68d9ec459c4ec533be77baf`; Docker #844 (32/32), Security #590 (12/12), Authentication #466 (12/12), Pint #588 (7/7) all SUCCESS on one exact commit.
- SQLite Feature: 212 passed / 2,333 assertions. PostgreSQL Integration: 44 passed / 732 assertions, plus two optional S3-only skips. S3Mock: 2 passed / 13 assertions.
- PostgreSQL 18 Neon-shaped legacy rehearsal: 22 pending migrations applied, one historical ledger row preserved, second migration pass reported nothing to migrate.
- G3 writes bounded, privacy-safe per-attempt metrics. Enqueue age is derived from Laravel payload `createdAt` to `JobProcessing` only for attempt 1 and includes scheduled delay before the first execution; retries store null age while retaining duration/outcome.
- `queue-workers:status --json` reports queue-grouped nearest-rank P50/P95, count, window, sample limit and truncation. Defaults: 7-day metrics window, 1,000 recent samples, hard maximum 5,000. Metrics retention follows the approved 30-day telemetry horizon and bounded pruning.
- The reported first-attempt age includes scheduled delay and is not pure ready-queue wait for delayed jobs. Retry attempts store no enqueue-age, so earlier retry/backoff does not contaminate this metric. No job ID/class/payload/exception/PII is stored or exposed.
- **Disposition:** G3 measurement instrumentation ACCEPTED. It is not a load/capacity certification, concurrent-user target or SLO. Define and approve workload shape, concurrency, payload size, queue mix, run duration and acceptable bounds before staging load testing. No production load test.

## D4 — bounded RecentlyWatched pull implementation accepted — 14 December 2026

**Accepted Backend commit:** `63de2a07e94c907905bb7e341884f6bca6170876`.

All four workflows passed on the same SHA: Docker #816 (32/32 validation plus 17/17 trusted-main signing), Security #562 (12/12), Authentication #438 (12/12) and Pint #560 (7/7). Docker evidence: 196 SQLite Feature tests / 2,199 assertions; 39 PostgreSQL integration tests / 683 assertions with two optional S3-only skips; separate S3Mock 2/13; 19 pending migrations applied in the PostgreSQL 18 legacy rehearsal with one historical ledger row preserved; encrypted and full-schema backup/restore; and isolated HTTP rollback. Current/rollback SLSA provenance and SBOMs plus signed immutable manifest were produced. Release bundle artifact: `16706779608`.

**Disposition:** D4 is accepted as a Backend-only slice. Phase12A remains IN_PROGRESS. D5 cross-store device barrier/manifest/delta is app-owned and remains blocked under D-054; Firebase owner-rekey/exchange decisions and real Phase12B/12C migration approvals remain separate gates. No production DB, application repo, external provider, secret, deployment or cutover was touched.


## 23. G4 — Capacity-profile readiness audit — 15 December 2026

- Static inventory completed from `docker/queue-worker.sh`, `config/queue.php`, `.env.example` and G3 telemetry.
- Current sample defaults: database queue; `mail,push,default`; sleep 3s; tries 5; timeout 45s; database retry_after 90s; max-time 3600s; worker memory 128MB. The launcher runs one process per invocation and does not define a replica count.
- Outbox dispatch defaults to batch 100 with a hard command maximum of 500. Mail/Push remain disabled and external providers are not part of a safe synthetic load test.
- Missing workload inputs are explicitly TBD: arrival rate by queue, queue mix, worker concurrency/ramp, payload size, job execution distribution, delayed/retry share, test duration, acceptable P50/P95/P99 and oldest-age bounds, error/retry thresholds, DB connection/resource ceiling, staging region and budget cap.
- **Disposition:** G4 readiness audit COMPLETE; capacity execution is WAITING_WORKLOAD_PROFILE_AND_OWNER_APPROVAL. A test against production is prohibited. The profile template/report is `reports/PRELAUNCH-SECTION-G4-CAPACITY-PROFILE-READINESS-2026-12-15.md`.


## 24. G5 — Driver-aware queue health and failed-job aggregates accepted — 15 December 2026

- **Accepted SHA:** `324972cbac9856120d3768d3f1751a252a8bb681`; Docker #849 (32/32), Security #595 (12/12), Authentication #471 (12/12), Pint #593 (7/7) all SUCCESS.
- `notifications:outbox-status --json` preserves Laravel `reported_size` and adds optional driver-reported pending/delayed/reserved sizes, a driver-defined oldest-pending reference age/status, and a per-queue failed-job count/status.
- Driver differences are explicit: DatabaseQueue returns `available_at`; RedisQueue returns payload `createdAt` (may include scheduled delay); Beanstalkd/SQS return no oldest timestamp. Unsupported or missing values remain null with a status, not a fabricated zero.
- Countable failed-job providers are counted by connection/queue. Null provider is marked disabled; DynamoDB is reported unsupported without constructing an external client. Payload/IDs/exception text are never emitted.
- SQLite Feature: 214 passed / 2,371 assertions. PostgreSQL Integration: 44 passed / 732 assertions with two optional S3 skips. S3Mock: 2 / 13.
- **Disposition:** G5 operator status aggregate ACCEPTED. No API route, schema migration, provider, credential, alert destination or production resource changed.
- **Next:** G4 capacity execution remains WAITING_WORKLOAD_PROFILE_AND_OWNER_APPROVAL; G5 values are not a capacity estimate or normalized SLO.


## 25. G3 — P99 queue-attempt percentiles accepted — 16 December 2026

- **Accepted code SHA:** `1767f10625b90af26048863eb82fe8b62b1ed34d`; **fully CI-verified documentation SHA:** `82fbdc710aee313cbeb9cd1130aa62a15d166794`.
- `queue-workers:status --json` adds `first_attempt_enqueue_age_p99_ms` and `execution_duration_p99_ms` using the existing nearest-rank helper and bounded sample set. Existing P50/P95 keys, first-attempt/retry semantics and output redaction remain unchanged.
- No migration, database schema, API route, provider, secret, worker setting, external send, monitoring destination or production resource changed.
- **Code SHA gates:** Docker #851 SUCCESS; Security #597 SUCCESS; Authentication #473 SUCCESS (SQLite 27/231 and PostgreSQL 4/99); Pint #595 SUCCESS.
- **Docker #851 evidence:** SQLite Feature 214/2,373 assertions; PostgreSQL Integration 44/732 assertions with two optional S3-only skips; S3Mock 2/13; PostgreSQL 18 synthetic legacy rehearsal, encrypted/full-schema backup/restore, isolated traffic rollback and tested-image release inputs all passed. Security reported zero findings; Pint passed the changed PHP files.
- Documentation SHA `82fbdc710aee313cbeb9cd1130aa62a15d166794` also passed Docker #852, Security #598, Authentication #474 and Pint #596.
- **Disposition:** G3 P99 measurement extension ACCEPTED. It is telemetry readiness, not a capacity certification, throughput result or SLO.

## 26. G4 — machine-readable workload profile contract prepared — 16 December 2026

- Added `phases/workload-profiles/QUEUE-CAPACITY-PROFILE-TEMPLATE-2026-12-16.json` and its usage guide. The template contains explicit nulls and empty arrays; it deliberately invents no rate, concurrency, job duration, SLO or budget.
- The profile separates target/environment approval, per-queue average/peak arrival rates and mix, worker pools/ramp, synthetic job shape, test/run shape, acceptance bounds, resource ceilings and abort conditions.
- Safety requirements are fixed in the template: synthetic jobs only; no real user data, real Mail/Push delivery or production database.
- This deliverable defines the owner-input contract only. It does not execute a benchmark and is not an approved workload profile.
- **Disposition:** G4 static readiness and profile-validation CLI are COMPLETE/CI-ACCEPTED. Actual capacity execution is **DEFERRED_UNTIL_DISPOSABLE_STAGING_BASELINE**. The owner does not need to guess traffic values while Backend has not yet been run as a service. First create/approve an isolated disposable non-production environment, start Backend and collect a measured baseline; only then derive and approve the workload profile and acceptance bounds before implementing/running the controlled harness.
- Files: `workload-profiles/README.md`, `workload-profiles/QUEUE-CAPACITY-PROFILE-TEMPLATE-2026-12-16.json`, `workload-profiles/QUEUE-CAPACITY-PROFILE-SCHEMA-2026-12-16.json`, `reports/PRELAUNCH-SECTION-G4-WORKLOAD-PROFILE-CONTRACT-2026-12-16.md`.


## 27. G2/G4 real-worker integration and profile validation accepted — 16 December 2026

- **Accepted SHA:** `8173147ef5994ed6b2424f8bf48afc838d840bae`; Docker #861, Security #607, Authentication #483 and Pint #605 — SUCCESS on one exact SHA.
- G2/G3/G5 worker telemetry is now covered by a true database queue worker lifecycle test, not only event fakes. A no-op synthetic job runs under `queue:work --stop-when-empty`; the test asserts persisted worker heartbeat, attempt age/duration/outcome, success/failure counters and privacy-safe queue status.
- G4 adds `queue:capacity-profile:validate {path} --json`. The CLI validates JSON from inside repository root and blocks traversal; draft profiles can preserve nulls/empty arrays, approved profiles require complete owner/target/workload/run/acceptance/resource/abort fields, queue mix must total 100% (0.01 tolerance), and the safety boundary cannot be weakened.
- Every validator response states `benchmark_started=false`; even a complete approved profile is not an execution command. The CLI never connects to a database, dispatches work, starts a worker, or starts a benchmark.
- CI evidence: SQLite Feature 220/2,437 assertions; PostgreSQL 44/732 assertions (two optional S3 skips); S3Mock 2/13; Auth SQLite 27/231 and PostgreSQL 4/99. Gitleaks/Trivy passed with a clean production image scan. Signed release bundle: `16955195575`.
- **G4 actual capacity execution is deferred**, not blocked on owner guesses: defer until the Backend service is first started in a disposable non-production environment and a real baseline is collected. Do not infer customer load, throughput, worker counts, SLOs or spending from CI defaults. No external provider, secret, production DB, sender, deploy or cutover is enabled.
