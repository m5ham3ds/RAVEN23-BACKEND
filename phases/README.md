# مساحة مراحل تطوير RAVEN23 Backend

> **Current main snapshot — 1 January 2027:** `65af0bf54a1ffcac7039362c3c154bcd5cd9871c` — Phase36 code/docs accepted; Phase37 privacy/data-contract audit opened.
> **Current integrated ADMIN contracts:** protected System Health and read-only Billing & Finance remain accepted. Phase36 code SHA `1a34742360bb04821ff103e2a3a027a8553867a8` passed Docker #1114/Auth #736/Pint #858/Security #860. Phase37 has no runtime endpoints yet; see `PHASE-37-PLAYBACK-DIAGNOSTICS-INGEST-AND-ADMIN-AGGREGATES-2027-01-01.md`.

> المستودع: m5ham3ds/RAVEN23-BACKEND  
> الفرع الأساسي: main  
> Latest fully CI-verified D4 implementation SHA: `63de2a07e94c907905bb7e341884f6bca6170876` — Docker #816, Security #562, Authentication #438 and Pint #560 all SUCCESS on the exact same SHA — 14 December 2026.
> D4 implementation/contract revision: `63de2a07e94c907905bb7e341884f6bca6170876` — additive RecentlyWatched v2 bounded-pull contract, materialized snapshot migration, signed cursor continuation and bounded cleanup.
> Docker #816: SQLite Feature 196/2,199; PostgreSQL Integration 39/683 (two optional S3-only skips); S3Mock 2/13; PostgreSQL 18 legacy rehearsal applied 19 pending migrations and retained one historical ledger row; encrypted/full-schema restore, rollback and trusted-main signing all PASS. Release bundle artifact `16706779608`.
> الفرع التشغيلي الوحيد: main

هذا المجلد هو المرجع الرسمي لخطة تطوير Backend، والأدوات، وقرارات التصميم، وقواعد المستخدم، وحالة كل مرحلة، وأدلة اكتمالها.

## ابدأ بالقراءة بهذا الترتيب

1. MASTER_PLAN.md — الخطة الشاملة وتقسيم المراحل واعتمادياتها.
2. STATUS.md — الحالة الحالية لكل مرحلة وما يمنع البدء أو الإغلاق.
3. BASELINE_AUDIT.md — جرد خط الأساس وحدود الإثبات التاريخية.
4. BACKEND_FILE_CATALOG.md — فهرس ملفات الشجرة الحالية مع SHA المزامنة.
5. API_CONTRACT_INVENTORY.md — مطابقة المسارات مع تطبيق RAVEN23.
6. DATABASE_AND_DATA_INVENTORY.md — جرد الجداول والبيانات والـmigrations.
7. PHASE-12-DATA-MAPPING-AND-INTEGRITY.md — خريطة الترحيل وعقود سلامة البيانات.
8. ENVIRONMENT_AND_SECRET_NAMES.md — أسماء متغيرات البيئة فقط دون قيم أسرار.
9. WORKFLOW_INVENTORY.md — جرد GitHub Actions ونتائج CI.
10. FEATURE_MATRIX.md — الموجود والمختبر والجزئي والمفقود.
11. TOOLS_AND_SERVICES.md — الأدوات والتقنيات والخدمات.
12. USER_RULES_AND_CONSTRAINTS.md — قيود المالك غير القابلة للتجاوز.
13. EXECUTION_PROTOCOL.md — قواعد التنفيذ والاختبار والتقارير.
14. DECISIONS.md — سجل القرارات المعمارية وقرارات المنتج.
15. SECURITY-OPERATIONS-POLICY.md — PostgreSQL وTLS والسجلات والنسخ الاحتياطية.
16. PHASE-XX-*.md — مواصفات المراحل ومعايير القبول.
17. PUSH-PROVIDER-SELECTION-DEFERRED.md — تأجيل اختيار مزود Push.
18. reports/PHASE_REPORT_TEMPLATE.md — قالب تقارير المراحل.
19. reports/PHASES-SOURCE-RECONCILIATION-AND-GLOBAL-PROVIDER-DEFERRAL-2026-11-27.md — قرار D-050/D-051.
20. reports/PHASE-11-CI-AND-PROVIDER-NEUTRAL-READINESS-2026-11-27.md — دليل Phase11 المحايد.
21. reports/PHASE-11-DEFERRAL-AND-PHASE-12-ENTRY-2026-11-28.md — تأجيل Phase11 وفتح Phase12A.
22. reports/PHASES-FULL-AUDIT-AND-REPORT-SYNC-2026-11-29.md — أحدث تدقيق شامل ومزامنة.
23. reports/PHASE-06-PLAYLIST-SHARING-BACKEND-IMPLEMENTATION-2026-11-29.md — تنفيذ مشاركة القوائم العامة/الخاصة ومزامنة العقد.
24. PROVIDER-INDEPENDENT-AWS-FREE-TRIAL-EXECUTION-PLAN.md — خطة D-055 لاستقلال المزود وAWS Free Plan كأول هدف اختبار مؤقت.
37. reports/PROVIDER-INDEPENDENCE-STAGE1-AUDIT-2026-12-01.md — جرد coupling وطبقات Adapter وأدلة Stage1/Stage2.
38. reports/PROVIDER-STACK-REVIEW-RENDER-NEON-R2-2026-12-02.md — فحص التصميم الاقتصادي وحدود الخطط وموانع تكامل R2 والسعة.
39. PROVIDER-PORTABILITY-AND-INDEPENDENT-SWAP-PLAN.md — قاعدة D-057 لاستبدال كل مزود منفرداً أو استبدالها جميعاً.
40. reports/NEON-PRODUCTION-BRANCH-AND-SCHEMA-READINESS-2026-12-03.md — حالة فرع production واختلاف migrations في Neon.
## تحديث مسارات الحساب — 24 ديسمبر 2026

راجع التقرير الجديد `reports/PHASE-04-AUTH-ACCOUNT-ACTIONS-2026-12-24.md`. على `071a68a` اجتازت بوابات Backend Authentication/Pint/Security/Docker؛ أضيف إثبات لدورة تغيير كلمة المرور وإلغاء الجلسات، وأصبح تغيير البريد يفشل بأمان إذا لم يمكن إرسال التحقق. هذا لا يفعّل البريد ولا يثبت تسليم رسائل الاستعادة في Render. Render ما زال على `cb916bf`، ولا يوجد Background Worker أو Cron Job مخصص للبريد؛ لا نشر أو أسرار أو اختيار مزود تم ضمن هذا التغيير.

## الحالة الحالية

راجع `STATUS.md` بوصفه سجل الحالة الحاكم؛ أضيفت إليه مقدمة Current-main reconciliation بتاريخ 1 يناير 2027، بينما تبقى الفقرات الأقدم أدلة تاريخية. D4 bounded RecentlyWatched pull أصبحت CI-ACCEPTED على SHA `63de2a07e94c907905bb7e341884f6bca6170876`؛ Docker #816 وSecurity #562 وAuthentication #438 وPint #560 نجحت على SHA نفسه، مع trusted-main signing وrollback. D1/D2/D3/D4 backend slices مقبولة؛ Phase12A الكلية تبقى IN_PROGRESS بسبب D5 device-wide barrier/manifest/delta وowner re-key/Firebase exchange المحجوبة بـD-054 وقرارات الهوية. 12B/12C/13B وعمليات Neon الحية تبقى HOLD/WAITING_EXTERNAL حتى الموافقات المحددة.

`main` هو الفرع التشغيلي الوحيد؛ branch listing الحالي يعيد main فقط. جميع اختبارات Feature/Integration/Auth موجودة على main. Phase36 Billing & Finance API accepted on `1a34742360bb04821ff103e2a3a027a8553867a8`: dedicated `billing.read`, read-only wallet/transaction/Plus/event resources, per-currency integer accounting, all four Backend implementation CI gates green. Phase37 is now IN_PROGRESS at source-audit/design only: no player diagnostics ingest model, route or Admin aggregate endpoint exists yet. New first-party ingest must have separate explicit opt-in, allow-listed fields, rate limits, idempotency, 30-day retention and aggregate-only Admin reads. No raw content IDs, URLs, sessions, credentials or free text. See `PHASE-37-PLAYBACK-DIAGNOSTICS-INGEST-AND-ADMIN-AGGREGATES-2027-01-01.md`. أزيلت workflows التي كانت تكتب على Render production؛ راجع `WORKFLOW_INVENTORY.md`.

## Phase37 — Playback diagnostics ingestion and aggregate ADMIN contract (IN_PROGRESS — audit/design only)

- The Backend currently has queue-worker operational telemetry, but no first-party player-diagnostic event table, user ingest route, retention policy for playback reports, or aggregate ADMIN endpoint.
- Mixpanel events from the RAVEN23 player are not a trusted Backend support data source and must not be imported wholesale.
- The proposed ingest endpoint is user-authenticated and requires an independently stored explicit user opt-in on the client. Consent OFF means no upload. Do not infer consent from login, Mixpanel state or a device registration.
- Store only finite, typed, allow-listed metrics; reject unknown keys, arbitrary nested values, URLs, raw errors, identity and content identifiers. Enforce bounded batches, idempotency and per-account throttling.
- Admin access is aggregate-only under a separate proposed `support.playback.read` permission. No event-level rows or ticket-like queue are to be exposed.
- Draft retention is 30 days with a tested purge; low-volume cohorts are suppressed. These are acceptance requirements, not implemented policies yet.
- See [Phase37 specification](PHASE-37-PLAYBACK-DIAGNOSTICS-INGEST-AND-ADMIN-AGGREGATES-2027-01-01.md) and [initial Backend audit report](reports/PHASE-37-PLAYBACK-DIAGNOSTICS-BACKEND-INITIAL-AUDIT-2027-01-01.md).

## قواعد هذا المجلد

- مواصفة المرحلة تُكتب قبل تنفيذها.
- عند إكمال مرحلة أو تعليقها أو حظرها، ينشأ تقرير مستقل جديد داخل reports/.
- لا يُنشأ تقرير نجاح وهمي قبل تنفيذ العمل.
- لا تُحذف التقارير السابقة ولا تُستبدل؛ التصحيحات تكون في تقرير إضافي.
- المرحلة لا تُعتبر مكتملة بمجرد نجاح البناء؛ يجب تحقق معايير القبول مع أدلة مرتبطة بالـcommit الصحيح.
- إذا كانت المرحلة مكتملة برمجيًا لكنها تنتظر حسابًا أو سرًا أو موافقة أو جهازًا حقيقيًا، يُسجل الجزء المنجز والجزء المنتظر بوضوح.
- بعد كل تغيير حالة، يجب تحديث STATUS.md وMASTER_PLAN.md.

## سلامة البيانات

هذه الملفات توثيقية فقط. لا يتم الاتصال بقاعدة الإنتاج أو تعديلها خلال Phase 00. لم تتم قراءة أي قيم secrets أو إنشاء أي موارد AWS.


## قرار المستخدم — تأجيل حماية main

تُنفذ إعدادات Branch protection وRequired status checks يدوياً بعد اكتمال خطة تطوير Backend بالكامل. هذا التأجيل لا يوقف تطوير الميزات أو الاختبارات، لكنه لا يغلق Phase10B ولا يسمح بتجاوزها قبل Phase11B2 والنشر. التفاصيل في `reports/POST-PLAN-MANUAL-BRANCH-PROTECTION-SETUP.md`.

## قرار موحد بشأن مزودي الخدمات — 27 نوفمبر 2026

تُؤجل جميع اختيارات المزود/المنصة/المنطقة/التكلفة إلى ما بعد الانتهاء النهائي من خطة تطوير Backend بالكامل (D-051)، ولا يقتصر ذلك على Push. اقرأ `DECISIONS.md` (D-050) بوصفه القرار الحاكم. ممنوع افتراض اختيار مزود أو إضافة credentials أو provider-specific resources أو deploy قبل قرار لاحق وموافقة صريحة. تستمر أعمال Laravel والـcontracts والاختبارات وCI وprovider-neutral IaC الآن.


## Phase11 — آخر تحقق شامل على main

رأس main 74f57a01c1475c66a32337dc6be549b187a23344 اجتاز بوابات Docker/Auth/Security/IaC/Pint الخمس؛ guardrails المحايدة للمزود 30/30. راجع تقرير reports/PHASE-11-CI-AND-PROVIDER-NEUTRAL-READINESS-2026-11-27.md. لا يغلق ذلك Phase11 الكلية: تبقى 11B2 و11C provider adapters و11D–11F مؤجلة حسب D-050/D-051، وPhase11 تظل IN_PROGRESS.

20. infra/opentofu/contracts/POST-PLAN-11B2-11F-EXECUTION-PLAYBOOK.md — تسلسل التنفيذ ومعايير قبول 11B2–11F بعد نقطة قرار D-051.
21. PHASE-12-DATA-MAPPING-AND-INTEGRITY.md — source-level mapping وAPI export v3 والـintegrity invariants.


## انتقال 28 نوفمبر 2026

- Phase11 متوقفة عند بوابات مزود الخدمة، وليست مكتملة؛ جميع الاختيارات تبقى مؤجلة حتى نهاية خطة Backend.
- Phase12A هي المرحلة النشطة الآن للأعمال المحايدة؛ full-schema encrypted restore وsequence checks اجتازت على main `acef3f2` (23 migrations/ledger rows، 34 public tables، 21 sequence states). تمت إضافة مراجعة مخازن الأجهزة وguest/offline merge؛ التقرير في `PHASE-12A-DEVICE-LOCAL-STORES-AND-GUEST-MERGE-REVIEW-2026-11-28.md` وخريطة mapping في `PHASE-12-DATA-MAPPING-AND-INTEGRITY.md`.
- main هو الفرع الدائم الوحيد. لا تنشئ فروعًا إضافية.


## تحديث Phase12A — CI result and mapping — 28 نوفمبر 2026

اجتازت على current main بوابات Docker #671 وAuthentication #293 وSecurity #417 وPint #415. اختبار IaC #31 اجتاز على dbd281c وبقي صالحًا لأن ملفات IaC لم تتغير. تقرير full-schema artifact #15235408250: 23 migration files/ledger rows و34 public tables، وكل المقارنات المقررة متطابقة. لا يدل ذلك على بيانات إنتاج ولا يمنح إذنًا للترحيل الحقيقي.


## تحديث مصدر التطبيق وsequence-state — 28 نوفمبر 2026

خريطة PHASE-12-DATA-MAPPING-AND-INTEGRITY.md تتضمن الآن أدلة مستودع RAVEN23 Flutter على commit 387feafb: Firebase/Firestore legacy candidate، ملفات SQLite المحلية، الانتقال عبر LaravelSyncCoordinator، وفجوة حقول Firebase Scrypt المشروطة. لا يوجد إثبات لمصدر production حي.

full-schema CI على 6750eac تحقق من 21 Sequence بالإضافة إلى 23 migrations/34 public tables؛ Docker #675 اجتاز أيضًا rollback والتوقيع الموثوق. Docker #674 فشل مؤقتًا بسبب parameter $2 غير الممرر، وأُصلح ذلك في 6750eac وأعيد الاختبار بنجاح.


## تحديث field mapping — 28 نوفمبر 2026

أضيفت إلى خريطة البيانات مطابقة field-level لقواعد SQLite المحلية، عقود bookmark/recent/wellness/playlists في Laravel، ومخاطر owner scope وtombstones والـUTC milliseconds والـoffline operation queues. كما سُجلت فجوة حقول playlist source/share التي لا يغطيها sync contract الحالي، دون تغيير API أو schema.


## Phase12A contract finding — 28 نوفمبر 2026

عميل Flutter يتوقع عمليات playlist import/sharing، لكن Backend الحالي يقدم sync endpoint فقط ولا يملك schema/fields/routes المقابلة. تم توثيق `PLAYLIST_IMPORT_SHARING_BACKEND_CONTRACT_MISSING` في خريطة البيانات لإحالته إلى contract review الخاصة بـPhase06 قبل التنفيذ؛ لم يحدث أي تغيير API أو schema.


## Phase13A — دليل التشغيل المحايد

- أضيف phases/PHASE-13-OPS-RUNBOOKS.md، ويحتوي contracts الصحة الفعلية (/up و/ready و/api/v1/health)، وإجراءات API/DB/queue/outbox/private media/credentials/migration/release/backup incidents، وسجل SLI/SLO وRPO/RTO وincident template، مع إبقاء جميع العتبات والأدوار والجدولة والتكلفة TBD.
- Phase13A design baseline was reviewed against source/code and CI on `4bf0535`; it remains documentation-only. Phase12 stays IN_PROGRESS and Phase13B remains WAITING_DEPENDENCY; no external services/resources were created.

- توضيح 28 نوفمبر: guest owner لا يزامن إلى Laravel في المسار الحالي؛ أما Firebase legacy owner re-key فما زال غير مثبت لأن callback ينقل Wellness فقط وauth/firebase/exchange غير موجود في Backend. راجع تقرير Phase12A المحدث.

## Phase12A next slice — 28 November 2026

The guest/legacy-device merge acceptance specification is now documented at `PHASE-12A-DEVICE-MERGE-AND-SNAPSHOT-ACCEPTANCE.md`. It is not test evidence: no client code was changed and no acceptance cases have been run. See the matching report under `reports/`. Phase12A remains IN_PROGRESS; Phase12B/12C and Phase13B remain gated.

## Latest CI and Phase12A handoff — 28 November 2026

All four workflows on `be14f83568e5abd51a9628d21b4e8a0c55f23d13` passed: Docker #686, Security #432, Authentication #308 and Pint #430. Docker artifacts include synthetic restore report [15246550109](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/46101471248/artifacts/15246550109) and release bundle [15245482428](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/46101471248/artifacts/15245482428).

The next design artifact is `PHASE-12A-FIREBASE-SESSION-EXCHANGE-CONTRACT.md`. It records the missing server route and safe account-linking requirements but does not implement Firebase authentication. Phase12A remains IN_PROGRESS; Phase12B/12C and Phase13B remain gated.

## Phase12A private media handoff — 28 November 2026

The new specification `PHASE-12A-PRIVATE-MEDIA-OBJECT-MIGRATION-AND-INTEGRITY.md` covers DB metadata/object-byte reconciliation, SHA-256 and byte-length verification, private visibility, orphan/missing object handling, queue/write deltas, and rollback/source-retention rules. It is design only. A live object inventory, copy verifier, provider integration, or actual media backup has not been performed.

## أحدث مزامنة شاملة — 29 نوفمبر 2026

- تمت مراجعة الشجرة recursive على `7676cf651891a40258bdcb83ce380b66ef6ddd91`؛ `truncated=false` وبها 278 ملفًا متتبعًا، و93 ملفًا تحت `phases/`، و54 تقريرًا.
- آخر بوابات CI على SHA نفسه: Docker #711 وSecurity #457 وAuthentication #333 وPint #455 — جميعها SUCCESS.
- شريحة Phase12A الخاصة بـPrivate Media لها تنفيذ اصطناعي واختبارات CI ناجحة؛ Phase12A الكلية لا تزال IN_PROGRESS.
- تفاصيل حالة كل مرحلة والملفات التي تمت مزامنتها والاعتماديات المفتوحة في `reports/PHASES-FULL-AUDIT-AND-REPORT-SYNC-2026-11-29.md`.
## تحقق مزامنة الوثائق — 29 نوفمبر 2026

- اجتازت بوابات CI الأربع على documentation SHA `429a69c4da6d46b0affd116662285a4aa3fdd8b4`: Docker #712 (31/31 build/test steps؛ SQLite 178/1,957؛ PostgreSQL 33/587 مع تخطي S3-specific في invocation PostgreSQL؛ S3Mock منفصل 2/15)، Security #458 (12/12)، Authentication #334 (12/12)، Pint #456 (الخطوات الخاصة بملفات PHP skipped لأن التغيير توثيقي؛ workflow SUCCESS).
- full-schema CI restore طابق 24 migration ledger entries و36 public tables و22 sequence states. Trusted-main signing والـrollback 17/17 اكتملتا.
- بعد إضافة هذا التقرير، الشجرة أصبحت 279 ملفًا متتبعًا و94 ملفًا في phases و55 تقريرًا؛ الفهرس في `BACKEND_FILE_CATALOG.md` يعكس هذا العدد.

## تصحيح متابعة مشاركة القوائم — 29 نوفمبر 2026

الملاحظة المؤرخة 28 نوفمبر التي سجلت غياب مسارات المشاركة كانت صحيحة في لقطة ذلك التاريخ. على SHA `00f809b` أصبحت مشاركة القوائم العامة/الخاصة منفذة ومختبرة في Backend؛ أما عمليات استيراد القوائم من TMDB/IMDb فما زالت غير منفذة. راجع تقرير `reports/PHASE-06-PLAYLIST-SHARING-BACKEND-IMPLEMENTATION-2026-11-29.md`.

Phase12A ما زالت IN_PROGRESS بسبب دمج بيانات الضيف/الأجهزة، bookmark journals، إعادة ربط المالك عبر جميع المخازن، وسياسة/تنفيذ Firebase exchange. لا تغيير في سياسة D-050/D-051: لا اختيار مزود الآن، ولا 12B/12C أو 13B قبل الاعتمادات والموافقات.


## D-055 — AWS-first trial التاريخي — 1 ديسمبر 2026

Stage0 وStage1 وStage2 أُنجزت وأدلتها محفوظة. بعد D-056 لم تعد AWS-first Stage3 هي الخطوة التالية؛ أوقفت بقية الخطة حتى إعادة تحديد النطاق. Render + Neon + R2 هو المرشح الحالي للتقييم فقط، وليس ارتباطاً دائماً. راجع سجل D-056/D-057 وخطة الاستبدال المستقل.



## تقييم التصميم الاقتصادي متعدد المزودين — 2 ديسمبر 2026

- سجل D-056 اعتماد Render + Neon + Cloudflare R2 كهدف معماري مرشح للفحص والتصميم فقط، مع بقاء كل provisioning/paid upgrade/credential/deploy/cutover بحاجة إلى موافقة مستقلة.
- تقرير التدقيق: `reports/PROVIDER-STACK-REVIEW-RENDER-NEON-R2-2026-12-02.md`.
- النتيجة CONDITIONAL PASS: Render Free غير صالح للإنتاج؛ Neon Free محدود بحصة الاستخدام؛ تكامل R2 يحتاج adapter يتجنب ACL؛ ومسار media يحتاج تحسيناً قبل اختبار التزامن. لم تتغير حالات المراحل ولم تُنشأ موارد خارجية.


## آخر تحقق شامل — 3 ديسمبر 2026 — `ac4d262e6652894e96cc6edb13085aabc8131e28`

| Workflow | Run | Result |
|---|---:|---|
| Docker Validation | [#738](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/47021651781) | SUCCESS — validation 32/32؛ Neon legacy PostgreSQL 18 rehearsal وencrypted/full-schema restore وisolated rollback PASS؛ trusted-main signing 16/16. |
| Security Scans | [#484](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/47021651534) | SUCCESS — 12/12. |
| Authentication Regression | [#360](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/47021651802) | SUCCESS — 12/12. |
| Pint Format Report | [#482](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/47021651576) | SUCCESS؛ لا PHP files متغيرة في commit الوثائق، وstrict Pint داخل Docker نجح. |

**قرار الانتقال:** لا توجد حالياً شريحة Backend runtime مستقلة غير محكومة بقرار أو مستودع آخر. لا تُعد Phase12A مكتملة؛ لا يبدأ 12B/12C أو 13B. يظل العمل محصوراً في Backend `main` حتى يفتح المالك D-054 أو يعتمد سياسات Firebase/playlist import ومصدر/وجهة الترحيل. لا production migration أو deployment أو secret change حدث في هذه المراجعة.


## Phase12A — نتائج شريحة guest/playlist/bookmark/Firebase owner re-key — 3 ديسمبر 2026

- أعاد المالك فتح نطاق محدود في m5ham3ds/RAVEN23 لملفات نقل القوائم ودمج الضيف وbookmark journals وإعادة ربط الملكية المحلية لـFirebase واختباراتها.
- App main SHA a5520b2a562c28ea76134a54ddc570cd518322f8: CI #340 — SUCCESS. Flutter: 516 passed؛ Android ABI/offline-download: 25 passed (3 Mihon ABI + 22 Media3/download)، دون فشل أو تخطٍ.
- APK Release ARM64 بُني ودُقق: 45.64 MiB، ABI arm64-v8a فقط، package com.m5ham3d.raven23، version 4.4.0+12. الملف ضمن artifact 15776194713 في تشغيل CI #340؛ توقيع CI development key، وليس إصدار توزيع نهائي.
- Backend HEAD 6e9a1082114d29cf92c22d30c762870e3485eab1: Docker #739 وSecurity #485 وAuthentication #361 وPint #483 — SUCCESS.
- النتيجة قبول جزئي لشريحة التطبيق فقط؛ لا تغلق Phase12A: snapshot/write barrier/delta، conflict resolution، stale-cursor invalidation وFirebase backend exchange policy لا تزال غير مكتملة. 12B/12C و13B تبقى gated. راجع PHASE-12-DATA-MIGRATION-CUTOVER.md وسجل التدقيق المحدث.

41. reports/PHASES-FULL-PROJECT-AND-READINESS-SYNC-2026-12-08.md — المزامنة الشاملة لرأس main وCI وتقارير المراحل ومصفوفة الميزات وتقييم الاستخدام الشخصي/الإنتاجي.


## خطة إغلاق العوائق قبل النشر — 9 ديسمبر 2026

- [الخطة التنفيذية P0/P1/P2 وبوابات النشر](PRELAUNCH-REMEDIATION-PLAN.md)
- [تقرير جرد الجاهزية وتصنيف العوائق](reports/PRELAUNCH-BACKEND-READINESS-AND-PRIORITY-PLAN-2026-12-09.md)

الأقسام A–H تنفذ على `main` فقط وبنطاق Backend فقط. القسمان A وB-neutral مقبولان، كما قُبل القسم C الاصطناعي على SHA موحد؛ D هو المسار النشط التالي. لا تُغلق شريحة إلا بعد الاختبارات وبوابات CI على SHA نفسه.


## تحديث المزامنة — 9 ديسمبر 2026

- أحدث SHA اجتاز البوابات الأربع: `05f7af0f3f1254f488bca87fe95f4f3cc2a5cf4e`؛ Docker #759 / Security #505 / Authentication #381 / Pint #503؛ trusted-main signing نجح.
- القسم A مقبول على مستوى code/CI؛ راجع [تقرير الإغلاق](reports/PRELAUNCH-SECTION-A-CLOSEOUT-2026-12-09.md).
- القسم B-neutral مقبول على مستوى Backend/CI فقط؛ Firebase وGoogle Android والبريد الحقيقي مؤجلة. راجع [تقرير B](reports/PRELAUNCH-SECTION-B-IDENTITY-ACCOUNT-RECOVERY-2026-12-09.md).
- القسم C synthetic rehearsal مقبول؛ راجع [تقرير سلامة قاعدة البيانات والترحيل](reports/PRELAUNCH-SECTION-C-DATABASE-MIGRATION-INTEGRITY-2026-12-10.md). القسم D هو التالي ضمن Backend فقط.
- Phase04 تظل PARTIAL، وPhase08 تظل IN_PROGRESS. Firebase exchange وإرسال البريد وتكامل Google Android الحقيقي لا تزال مؤجلة بموجب القرارات النافذة.

## قبول القسم C وبدء القسم D — 10 ديسمبر 2026

- [تقرير إغلاق القسم C الاصطناعي — سلامة قاعدة البيانات والترحيل](reports/PRELAUNCH-SECTION-C-DATABASE-MIGRATION-INTEGRITY-2026-12-10.md)
- Docker #759 أتم rehearsals PostgreSQL 18 migration، encrypted backup/restore وfull-schema restore بنجاح، بالإضافة إلى اختبارات التطبيق والـS3Mock وtrusted release evidence.
- القسم D هو المسار النشط التالي: مراجعة Sync, Snapshot & Contracts داخل Backend فقط.

## Section D — Sync, Snapshot & Contracts

- [Backend sync/snapshot contract audit — 10 December 2026](reports/PRELAUNCH-SECTION-D-SYNC-SNAPSHOT-CONTRACT-AUDIT-2026-12-10.md)
- Audit status: current per-domain behavior verified; global snapshot/ACK, cursor consistency, recent tombstone retention floor, and bounded pull gaps remain.
- D1 contract proposal exists as a draft only. D2 static audit found that foreign/high numeric cursors can silently skip current-owner changes even though row reads are owner-scoped. D2 tests/guard await approved cursor-invalid/full-resync semantics; device-wide local barrier/manifest remains app-owned under D-054.

## Section D1 — Draft sync contract

- D1 sync contract proposal — draft only: reports/PRELAUNCH-SECTION-D1-SYNC-CONTRACT-PROPOSAL-2026-12-10.md
- The proposal is not approved for implementation. Current v1 behavior remains unchanged until client compatibility and owner decisions are recorded.


## Section D2 — Cursor safety readiness audit

- [D2 Bookmark/Playlist cursor safety audit — 10 December 2026](reports/PRELAUNCH-SECTION-D2-CURSOR-SAFETY-READINESS-2026-12-10.md)
- Static code-path review found a completeness risk in the unbound numeric v1 cursors. Owner-scoped queries prevented a demonstrated cross-owner data disclosure.
- The adversarial regression tests and any controller guard remain pending D1 response/compatibility approval; no runtime or schema changes were made.


## Section G2 — Worker heartbeat and latency readiness

- [G2 static readiness audit — 10 December 2026](reports/PRELAUNCH-SECTION-G2-WORKER-HEARTBEAT-LATENCY-READINESS-2026-12-10.md)
- Laravel 13.46 provides provider-neutral worker lifecycle/job-attempt hooks, but the Backend does not yet persist a per-process heartbeat or queue latency aggregates.
- Runtime implementation awaits approval of heartbeat cadence, record retention/cleanup and stale classification. No runtime code/schema/monitoring destination was changed by the audit.


## Section D3 — retention-boundary regression verification — 13 December 2026

- [D3 regression verification report](reports/PRELAUNCH-SECTION-D3-RETENTION-REGRESSION-VERIFICATION-2026-12-13.md).
- Added an exact 90-day/90-days-plus-1ms Feature test and a PostgreSQL full-snapshot → ACK → tombstone-compaction parity test. CI for the new test commit is pending.
- This does not approve D1 or close all D3 acceptance cases. D2 and D4 contract-changing runtime work remain gated; D4 static audit is already complete.


## Section D1/D2 — owner approval and cursor safety implementation — 13 December 2026

- D1 implementation baseline approved by the owner and recorded as D-058 in DECISIONS.md; v2 remains opt-in and valid v1 behavior is preserved.
- Added v1 cursor checks for authenticated owner/revision window (Bookmark) and owner/item-entity/latest row/revision window (Playlist). Invalid values return HTTP 409 cursor_invalid with requires_full_sync=true.
- Added adversarial SQLite and PostgreSQL integration tests for foreign-owner, unknown/high, wrong entity, out-of-window and valid initial cursors. The new commit's CI is pending.
- Numeric v1 cursors remain transitional and are not cryptographically signed; D1's signed owner/domain/device-bound v2 cursor is the future-proof contract. D4 bounded-pull implementation is not part of D2.
- No Flutter repository access; D-054 remains in force.


## D1–D4 sync contract handoff — 14 December 2026

- D1 was approved under D-058 on 13 December; v1 stays compatible and v2 remains opt-in.
- D2 cursor guards and D3 retention regression coverage are CI-accepted on main SHA `690057a6b79c85bf89c450e8958e13c136d96ada` (Docker #805, Security, Authentication and Pint all successful).
- D4 implementation report: `reports/PRELAUNCH-SECTION-D4-BOUNDED-PULL-IMPLEMENTATION-2026-12-14.md`; CI acceptance report: `reports/PRELAUNCH-SECTION-D4-CI-ACCEPTANCE-2026-12-14.md`. D4 is accepted on `63de2a07e94c907905bb7e341884f6bca6170876`; D5 remains app-owned and blocked by D-054.

## D4 acceptance and next gate — 14 December 2026

D4 bounded RecentlyWatched paging is accepted on Backend main SHA `63de2a07e94c907905bb7e341884f6bca6170876`. All four CI workflows and trusted-main signing passed. See `reports/PRELAUNCH-SECTION-D4-CI-ACCEPTANCE-2026-12-14.md` for the exact runs, test totals, PostgreSQL 18 migration-ledger correction, backup/restore, rollback and attestation evidence.

The next planned slice is D5: a device-wide cross-store write barrier, aggregate-only manifest and durable delta/replay contract. That work is owned by the Flutter application's local stores and remains blocked by D-054. Backend-only work does not authorize opening or changing the app repository, selecting a Firebase identity policy, or running a real source/target migration.


## Website metadata integration — 25 December 2026

The RAVEN23W Pages repository is `raven23w/raven23w.github.io`. Backend work adds public read-only TMDB metadata endpoints for browser title pages while keeping the TMDB key in server environment variables. Render key/CORS setup, Pages enablement and Android App Links remain external prerequisites; see `reports/PHASE-WEB-PUBLIC-METADATA-API-2026-12-25.md`.


## Phase 17 — Public bilingual media search API

See PHASE-17-PUBLIC-BILINGUAL-MEDIA-SEARCH.md. The source adds a public read-only Laravel TMDB search proxy for English and Arabic, title-token filtering and a cached trending-title typo-correction path. It introduces no database migrations, account data access or browser credentials. Completion is gated by the four Backend CI workflows; Render deployment remains a separate owner-authorized action because Auto Deploy is disabled.


## Phase 17 deployment prerequisite

The Laravel runtime must explicitly allow `https://raven23w.github.io` in `CORS_ALLOWED_ORIGINS` before browser search requests can succeed. Do not add a wildcard and never expose `TMDB_API_KEY` in the website. Render Auto Deploy remains disabled; production deployment requires explicit owner authorization.


## Phase 17 operational update

The public search endpoint is deployed on Render with a 60/minute route budget. The website spaces autocomplete requests (650ms debounce / 1.3s minimum interval), caches recent results, pauses during Arabic IME composition and gives a localized Retry-After message for 429 responses. The deployed CORS response confirms the exact Pages origin. See Phase 17 and D-066 for CI and deployment evidence.


## Phase 18 — Server-rendered social share previews

See PHASE-18-SERVER-RENDERED-SOCIAL-SHARE-PREVIEWS-2026-12-25.md. Laravel serves complete Open Graph/Twitter metadata in the initial HTML for shared movie, series, season and episode links. The pages display TMDB artwork and concise text, with a branded RAVEN23 handoff to the official website route. No new database, paid provider or secret is introduced.


## Phase19 — الهوية الموحدة وتسجيل ADMIN — 25 ديسمبر 2026

بموافقة المالك الصريحة، أصبحت هوية المستخدم الموحدة في جدول `users` هي مصدر الدخول إلى التطبيق وADMIN معًا. لا يحصل الحساب على صلاحية إدارة لمجرد تسجيل الدخول؛ يجب وجود `admin_memberships` فعّالة. تستخدم كلمة مرور RAVEN23 نفسها أو Google identity المرتبطة بالسجل نفسه، ثم يكتمل تحقق TOTP قبل إصدار جلسة منفصلة عن Sanctum. لا يوجد تسجيل إداري عام.

أضيفت مواصفة `PHASE-19-UNIFIED-USER-IDENTITY-AND-ADMIN-AUTH.md` وتقرير `reports/PHASE-19-UNIFIED-ADMIN-AUTH-IMPLEMENTATION-2026-12-25.md`. تشمل الشريحة مسارات المصادقة وإدارة عضوية المديرين وbootstrap للمالك عبر CLI، واختبارات الأمن والهوية.

**نتيجة CI:** اكتملت جميع بوابات Backend على SHA `8d3f6faffba124b17dcbe897dbff3b852349c5e4` بنجاح: Docker #51836968057، Authentication #51836968158، Pint #51836968137، Security #51836968097، وتوقيع release evidence. اجتاز rehearsal Neon جميع 32 migration وسيناريو النسخ الاحتياطي والاستعادة والـrollback على بيانات اصطناعية.

**حدود الإثبات:** لا Deploy أو migration على قاعدة الإنتاج، ولم ينفذ bootstrap للمالك. لا يزال إعداد Android OAuth الخاص بحزمة ADMIN وبصمة شهادة توقيع ثابتة متطلبًا خارجيًا. إغلاق شريحة الكود وCI لا يعني التحقق الواقعي بعد النشر.


## Phase19 production activation — 25 December 2026

The additive ADMIN migration is live in Neon production (batch 7). The existing verified owner-selected account `msalah564s@gmail.com` (user 249) is the only active owner membership (membership 1), registry-bound and audit-logged. MFA remains unenrolled until the first ADMIN sign-in. Render's one-off migration URL and flag were cleared after the migration and the cleanup deploy is live. ADMIN client API/Google OAuth signing repair and the exact APK artifact/SHA-1 are documented in `RAVEN23-ADMIN/phases/PHASE-20-ADMIN-LOGIN-REPAIR-2026-12-25.md`.


## Phase21 — Optional MFA and operational admin modules — 26 December 2026

ADMIN TOTP is now opt-in. Disabled MFA returns a direct ADMIN session after the existing RAVEN23 first-factor identity and active membership checks; enabled MFA still requires verification. ADMIN now has authenticated, permission-scoped operational endpoints for overview, users, notification queue metadata, runtime diagnostics, audit history, and a release catalog with controlled lifecycle actions. Notification payloads and device tokens are never exposed. The release catalog is admin-managed metadata only; the primary mobile app update flow was not changed. See `phases/reports/PHASE-21-OPTIONAL-MFA-AND-ADMIN-OPERATIONS-2026-12-26.md`.
