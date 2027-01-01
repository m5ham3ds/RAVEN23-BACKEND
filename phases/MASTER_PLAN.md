# الخطة الرئيسية لتطوير RAVEN23 Backend

## 1. الهدف العام

تحويل المستودع الحالي إلى Backend متكامل وآمن وقابل للاختبار والنقل بين مزودي الخدمات، بحيث يمكن استبدال الاستضافة أو قاعدة البيانات أو التخزين أو أي تكامل خارجي منفرداً أو استبدالها جميعاً دون إعادة كتابة منطق المجال أو تغيير عقود API بسبب المزود. يحافظ المشروع على وظائف الحسابات والمصادقة ويضيف خدمات بيانات المستخدم التي يحتاجها تطبيق RAVEN23.

GitHub هو مصدر الكود والمخططات والاختبارات وتعريفات النشر. أما خادم الاستضافة وقاعدة البيانات والتخزين فهي خدمات تشغيل قابلة للاستبدال، ولا يجوز أن يصبح منطق التطبيق مرتبطًا بمزود واحد.

## 2. مبادئ التصميم

- Laravel 13 مع PHP واعتماديات مُدارة بملفات Composer ثابتة.
- PostgreSQL كقاعدة بيانات علائقية قياسية.
- Docker لصورة تشغيل قابلة للنقل.
- بيئة HTTP إنتاجية حقيقية؛ الاختيار بين Nginx + PHP-FPM أو FrankenPHP يكون بعد التحقق والقياس.
- واجهات مستقلة للتخزين والملفات والرسائل والمهام الخلفية.
- GitHub Actions للبناء والاختبار والنشر.
- هوية نشر اتحادية قصيرة العمر عبر GitHub OIDC أو ما يعادلها؛ AWS IAM/OIDC فقط إذا تم اختيار AWS، دون مفاتيح ثابتة داخل المستودع.
- Infrastructure as Code لإعادة إنشاء الموارد.
- نسخ احتياطية مستقلة واختبارات استعادة فعلية.
- التوافق مع واجهات تطبيق RAVEN23 الحالية وعدم تغييرها بصمت.
- عزل إعدادات مزود الاستضافة عن منطق التطبيق.

## 3. تقسيم المشروع إلى مراحل

| المرحلة | الاسم والنتيجة المطلوبة | الاعتماديات |
|---|---|---|
| 00 | جرد المستودع وعقود API وخط الأساس | لا شيء |
| 01 | مشروع Laravel مستقل وقابل لإعادة البناء — COMPLETE (Docker #210 SUCCESS على SHA موحد؛ SQLite 14/100 وPostgreSQL 3/72) | 00 |
| 02 | بيئة تشغيل إنتاجية مستقلة عن المزود — COMPLETE (Docker #249 SUCCESS؛ SQLite 20/138، PostgreSQL 3/72، HTTP/non-root/readiness/PHP asset block PASS) | 01 |
| 03 | الأمن والرصد والتشغيل الأساسي — COMPLETE (Docker #291 SUCCESS: SQLite 34/210، PostgreSQL 3/72؛ least-privilege DB roles، TLS guard، log redaction؛ Pint #27 وSecurity #29 SUCCESS على SHA `6b14d55fb87bdd6948b0f896db9a4c99c43f7748`) | 01–02 COMPLETE |
| 04 | إكمال المصادقة والحسابات والأجهزة — PARTIAL (account-action hardening accepted on `071a68a`; Authentication #51640721050, Pint #51640721108, Security #51640721048 and Docker #51640721085 all SUCCESS. Change-password lifecycle tests pass; email change now fails closed and rolls back unless verification can be queued.) | 01–03 COMPLETE؛ external password-reset/email-verification delivery, Google Android real E2E and Firebase legacy exchange remain WAITING_EXTERNAL under D-050/D-051. Render live remains on `cb916bf`; no new deployment. |
| 05 | أساس بيانات المستخدم وعقود الحساب — COMPLETE (Docker #339/#340، Pint #68/#69، Security #70/#71) | 00–04 code/CI؛ Google/mail الحقيقيان يظلان شرط staging مستقلًا |
| 06 | المكتبة الشخصية وسجل المشاهدة والقوائم — COMPLETE؛ Docker #397: 81 Feature/824 assertions و9 PostgreSQL/219 assertions؛ Auth #19: 20 SQLite/151 assertions و4 PostgreSQL/99 assertions؛ Security #143 PASS على main SHA `608c94f` | 05 COMPLETE؛ عقد Flutter موثق ومطبق على main |
| 07 | المزامنة بين الأجهزة والعمل دون اتصال — COMPLETE؛ Flutter Android CI: 496 Flutter tests و25 Android ABI/offline tests. Backend Docker أثبت 8 عمليات PostgreSQL مستقلة، تقارب السجل/الملخص اليومي، وثبّت retry/account-owner guard وقياسات request/response/latency/conflicts. | 05–06 |
| 08 | التخزين والإشعارات والمهام — IN_PROGRESS؛ E2 lifecycle policies CI-ACCEPTED على `d6b8a466`: Outbox redaction/replay، Push cap/stale expiry، pause/resume. | mail/Push/S3 الحقيقي، provider-native idempotency/staging، Bootstrap/Announcements تبقى مؤجلة؛ لا external send أو provider enabled. |
| 09 | الاشتراكات والصلاحيات — IN_PROGRESS (09A–09F COMPLETE برمجيًا وCI؛ اعتماد الخطط والأسعار والشروط ومزود الدفع مؤجل إلى ما بعد تطوير Backend) | 03–05؛ لا مشتريات أو أسعار أو PaymentProvider قبل قرار المالك في مرحلة الاختيارات النهائية |
| 10 | الجودة والاختبارات والإصدارات — IN_PROGRESS (10A/10C/10D/10E/10F/10G COMPLETE؛ 10B DEFERRED_BY_OWNER إلى ما بعد اكتمال خطة تطوير Backend) | 01–09 تدريجيًا؛ تستمر بوابات CI الآن، وتنفذ حماية main قبل 11B2 والنشر |
| 11 | البنية التحتية المحمولة والنشر — IN_PROGRESS / PAUSED عند التكامل الخارجي. D-056 يحدد Render + Neon + Cloudflare R2 مرشحاً اقتصادياً للتقييم، لا حزمة إلزامية؛ D-057 يفرض استقلال كل طبقة وقابلية تغيير أي مزود منفرداً أو الجميع. Stage1/2 portable evidence تبقى أساساً محايداً؛ AWS-first Stage3 وما بعدها متوقفة كمسار نشط. | لا موارد أو أسرار أو ترقية أو Deploy حالياً. أي adapter حقيقي أو Staging أو cutover يحتاج اختباراً وموافقة منفصلة، مع بقاء Phase10B و11B2 وبوابات 11D–11F. لا إعلان COMPLETE قبل إثبات الخروج إلى بديل. |
| 12 | نقل البيانات والتحويل الإنتاجي — IN_PROGRESS؛ D1 معتمد؛ D2/D3 CI-ACCEPTED؛ D4 bounded RecentlyWatched pull CI-ACCEPTED على `63de2a07e94c907905bb7e341884f6bca6170876`. | Phase12A ما زالت غير مكتملة: D5 global device barrier/manifest/delta وowner re-key/Firebase exchange تحتاج إعادة فتح D-054 أو قرارات الهوية؛ 12B/12C و13B تبقى WAITING_EXTERNAL/OWNER_APPROVAL. D4 قبول Backend فقط، لا قبول تطبيق أو ترحيل حي. |
| 13 | تشغيل الإنتاج والتعافي وإدارة التكلفة — IN_PROGRESS؛ 13A وG1–G5 provider-neutral queue telemetry accepted. G2 real-worker lifecycle smoke tests وG4 machine-readable workload-profile validator accepted on `8173147`. | G4 capacity execution DEFERRED_UNTIL_DISPOSABLE_STAGING_BASELINE: لا يُطلب من المالك تخمين الحمل قبل تشغيل الخدمة. أولًا تُنشأ بيئة non-production disposable بموافقة مستقلة، يُشغّل Backend ويُقاس baseline؛ بعدها تحدد workload values/acceptance bounds وتُعتمد قبل أي controlled load run. Alerts/live monitoring/actual DR remain open; 13B WAITING_DEPENDENCY. |
| 14 | إعدادات تشغيل RAVEN23 وواجهة Bootstrap عامة — PROPOSED / ENTRY BLOCKED at 14A. Flutter PHASE65A needs a Laravel-owned public configuration snapshot with ETag/304, but `GET /api/v1/config/bootstrap` is absent and no runtime-settings store/operator publication surface exists. | Flutter PHASE65A owner direction; Phase05 API/data foundations. Select the operator publication workflow and approve the complete public key matrix before storage/API implementation. No admin panel, storage migration or write endpoint is assumed. |
| 15 | إعلانات عامة ومحتوى رسائل داخل التطبيق — PROPOSED / ENTRY BLOCKED at 15A. Flutter PHASE65B needs `GET /api/v1/messages/active` and `GET /api/v1/push/messages/{id}`, neither exists in Backend. | Phase08 storage/outbox foundations; owner approval for announcement source-of-truth, operator publication workflow, DTO/privacy/ETag/ownership contract. No Push provider selection or sender; D-050/D-051 remain active. |
| 16 | Flutter ↔ Laravel Backend integration — IN_PROGRESS; 16E/16F automated acceptance remains valid; 16G1 expanded real HTTP CI acceptance passed on App `cbc4e68` / E2E #14 against Backend `4844796`. | Two real HTTP tests now cover register/login/profile/Recently Watched v2 ACK, guest upgrade + old-token revocation, secondary-device revoke-one and revoke-all with 401 checks. 16G2 physical-phone-to-published-API check remains open. No Cloud Staging service or production deployment is authorized; live Google/mail/Firebase/Preferences gates remain open. |
| 36 (cross-repository ADMIN) | Billing & Finance read-only API — **COMPLETE / CI-ACCEPTED** on Backend `1a347423`; five protected GET resources, dedicated `billing.read`, per-currency integer accounting, immutable ledger reads; Docker #1114/Auth #736/Pint #858/Security #860 all PASS. | ADMIN Phase36 UI + Backend API; no payment-provider/payment enablement. |
| 37 (cross-repository ADMIN / RAVEN23) | Support & Playback Diagnostics — **IN_PROGRESS / AUDIT**. Existing client events are Mixpanel-only and sampled; no Backend ingest or Admin aggregate source exists. Open consent/privacy and data-contract slice before runtime implementation. | Explicit client opt-in, privacy allow-list, rate-limit/idempotency, retention, aggregation and Admin permission. |

يمكن تطوير نطاقات Backend الوظيفية والاختبارات بالتوازي بعد تثبيت عقود البيانات المشتركة، ولا يوقفها تأجيل إعدادات Branch protection في 10B؛ ينفذ مالك المستودع هذه الإعدادات يدوياً بعد اكتمال خطة التطوير وقبل Phase11B2/النشر. لا يجوز تجاوز اعتماديات التكامل الخارجي أو اختيار مزود أو أسعار أو شروط اشتراك دون موافقة.

## 3.1 D-050/D-051 وD-055/D-056/D-057 — فصل التقييم عن الارتباط بالمزود

تظل قاعدة D-050/D-051 نافذة للخدمات الخارجية غير المعتمدة، بينما يتيح D-056 تقييم Render + Neon + Cloudflare R2 كمرشح اقتصادي حالي للباك إند. هذا التقييم لا يحول الخدمات الثلاث إلى منصة مغلقة أو إلزامية.

**D-057 هو القيد المعماري الأعلى:** يجب أن يكون كل مكوّن خارجي قابلاً للاستبدال منفرداً أو استبدال جميع المكونات معاً. يظل OCI/Docker هو عقد التشغيل، وPostgreSQL هو عقد قاعدة البيانات، و`PrivateObjectStorage` هو عقد تخزين الملفات، وLaravel contracts هي حدود queue/cache/session/mail/Push. تبقى تفاصيل كل مزود في adapter أو configuration أو IaC منفصل.

- يمكن تغيير Render وحده مع الإبقاء على قاعدة البيانات والتخزين.
- يمكن تغيير Neon وحده مع الإبقاء على API host وobject storage، باستخدام backup/restore PostgreSQL واختبارات ledger/schema/sequence.
- يمكن تغيير R2 وحده مع الإبقاء على API host وPostgreSQL، باستخدام object inventory/checksum/private-access acceptance.
- يمكن تغيير كل الخدمات معاً عبر workstreams مستقلة، snapshots/deltas، قبول مستقل لكل طبقة، وخطة rollback.
- لا يُسمح بتسريب vendor SDK أو resource ID أو vendor-specific data type إلى Domain أو public API.
- لا يجيز D-056/D-057 إنشاء موارد أو buckets أو credentials/secrets أو upgrade أو تغيير بيئة الإنتاج أو Deploy أو نقل بيانات حقيقية أو cutover؛ كل عملية تتطلب موافقة منفصلة.

الخطة المرجعية لمعايير قابلية النقل والاستبدال: `PROVIDER-PORTABILITY-AND-INDEPENDENT-SWAP-PLAN.md`. أما خطة AWS تحت D-055 فمحفوظة تاريخياً، وStage3–Stage9 متوقفة حالياً إلى أن يعاد فتح نطاقها صراحة. D-054 وmain-only مستمران دون تغيير.

## 4. خريطة الاعتماديات

```
00 جرد المستودع والعقود
 └── 01 مشروع Laravel مستقل
      └── 02 بيئة تشغيل محمولة
           └── 03 الأمن والرصد
                ├── 04 إكمال المصادقة
                └── 05 أساس بيانات المستخدم
                     ├── 06 المكتبة وسجل المشاهدة
                     │    └── 07 المزامنة
                     ├── 08 التخزين والإشعارات والمهام
                     └── 09 الاشتراكات والصلاحيات
01–09 ──> 10 بوابة الجودة والإصدارات
02 + 03 + 10G ──> 11A portability baseline + 11B1 trust design
11A + 11B1 ──> 11C provider-neutral IaC design/validation (لا موارد ولا backend)
D-055: Stage1/2 portability prep ──> Stage3 AWS Free Plan preflight ──> Stage4 AWS adapter plan-only ──> Phase10B + موافقة موارد ──> Stage5 synthetic staging؛ بقية الخدمات والـproduction تبقى gated
Phase12A محايدة للمزود (inventory + data mapping + CI restore rehearsal) يمكن تنفيذها بالتوازي مع استكمال Backend
انتهاء جميع أعمال Backend المستقلة ──> قرار مزود موحد + موافقة مصدر/وجهة ──> 11B2/11D–11F وPhase12B real backup/restore
Phase12A provider-neutral preparation + D-053 ──> Phase13A runbooks/SLI/SLO/DR design (parallel, no services)
Phase12B + 12C COMPLETE + قرار الخدمات وموافقات تشغيل ──> Phase13B live operations/resilience
```

## 5. بوابة جاهزية المرحلة

لا تبدأ أي مرحلة إلا بعد:
1. قراءة حالة المشروع وآخر تقرير.
2. التأكد من اكتمال الاعتماديات أو تسجيل اعتماد غير مانع بوضوح.
3. حصر الملفات والواجهات والجداول المتأثرة.
4. تحديد السلوك القديم الذي يجب الحفاظ عليه.
5. تحديد مخاطر البيانات والأمن والتراجع.
6. كتابة معايير قبول يمكن اختبارها.
7. حسم قرارات المستخدم المطلوبة، أو تسجيلها كاعتماد خارجي بدل التخمين.

## 6. تعريف اكتمال المرحلة

لا تسجل COMPLETE إلا بعد تحقق جميع ما ينطبق:
- التنفيذ كامل ضمن النطاق المتفق عليه.
- جميع معايير القبول اجتازت الاختبار.
- اختبارات PostgreSQL عند وجود تغييرات بيانات أو migrations.
- التوافق مع عقد تطبيق RAVEN23.
- فحص الأمن وحماية البيانات.
- تحديث الوثائق وملفات البيئة النموذجية.
- نجاح GitHub Actions على نفس commit الذي يذكره التقرير.
- وجود تقرير إغلاق مستقل داخل phases/reports/.
- تحديث حالة المرحلة والخطة وسجل القرارات.

نجاح compile أو Docker build وحده لا يعني اكتمال ميزة للمستخدم. اختبار mock لا يثبت تكامل Google أو البريد أو الدفع الحقيقي.

## 7. الأولويات الملزمة

1. حماية حسابات المستخدمين والبيانات الحالية.
2. توثيق ما هو موجود قبل تغييره.
3. بناء مشروع قابل لإعادة الإنتاج.
4. جعل التشغيل والإعدادات مستقلة عن المزود.
5. إكمال الأمن والمصادقة.
6. بناء نماذج بيانات المستخدم ثم المكتبة والمزامنة.
7. استكمال الخدمات الخلفية والاشتراكات وفق قرارات المستخدم.
8. اختبار النسخ الاحتياطي والاستعادة قبل AWS والنقل.
9. عدم تغيير وجهة الإنتاج إلا بعد موافقة مباشرة.

## 8. القرار المعماري الحالي

**المسار المعتمد: تطوير تدريجي للمنظومة الحالية، وليس إعادة كتابة من الصفر.** نحافظ على AuthController وUser model وSanctum وGoogle verifier والمigrations والاختبارات بعد التحقق منها. نعيد بناء هيكل المشروع والتشغيل حولها، ثم نضيف وحدات البيانات الناقصة.

## 9. ما لا يجوز فعله قبل موافقة صريحة

- حذف أو استبدال Neon أو قاعدة الإنتاج الحالية.
- حذف حساب مستخدم أو token أو بيانات مشاهدة.
- تنفيذ cutover أو تغيير DNS/API الإنتاجي.
- إنشاء موارد AWS مدفوعة أو اختيار خطة شهرية دون الموافقة على التكاليف.
- تخزين الفيديوهات على قرص خادم التطبيق.
- إضافة نظام دفع أو اشتراكات بأسعار أو قواعد غير معتمدة.
- استكشاف مستودعات أو أرشيفات غير مرتبطة بالمشروع دون طلب مباشر.

## 10. سجل الانتقالات والحالة الموحدة — 23 نوفمبر 2026

### حالة التنفيذ
- Phase00–03 COMPLETE وفق أدلتها التاريخية؛ Phase04 PARTIAL للتكاملات الخارجية؛ Phase05 COMPLETE على مستوى schema/API/code/CI.
- Phase06: bookmarks وrecently-watched وplaylists منفذة، وثمانية ملفات اختبار Feature/Integration نُقلت إلى main في SHA `800cff70b9663815e57b47db2be8340e8c19215e`.
- Docker على SHA الدمج نجح: 81 Feature tests /824 assertions و9 PostgreSQL Integration tests /219 assertions؛ Pint وSecurity نجحا.
- Workflows Docker/Pint/Security/Auth regression أصبحت تستهدف main فقط. Pint وAuth regression على إعداد main-only SHA `5a1b0d5` نجحا؛ Docker/Security كانا قيد الإكمال.
- Phase06 COMPLETE. Phase07 بدأت؛ Wellness API اجتاز Docker/Pint/Security/Auth على main SHA `ef3db49dea53c33622a716f8f46aa1dadccd5109` (Docker 45118862759، Pint 45118862746، Security 45118862763، Auth 45118862792). Phase07 تبقى IN_PROGRESS حتى اختبارات multi-device/offline/account-switch وdaily-summary conflict.

### سياسة الفروع
- `main` هو الفرع الدائم الوحيد؛ التطبيق والاختبارات والوثائق وCI كلها عليه.
- `RAVEN23-BACKEND-TEST` و`RAVEN23-BACKEND-USERS` حُذفا؛ GitHub branch listing أعاد `main` فقط. جميع ملفات الاختبارات الوظيفية باقية في main.

### اعتماديات AWS
- Phase08 التخزين/المهام/الإشعارات وPhase09 قرارات الاشتراكات والاستحقاقات لم تكتمل بعد.
- Phase10 release engineering تعتمد على إكمال نطاقات 01–09.
- Phase11 تعتمد على 02–03 و08 و10، وتحتاج قرار المنطقة والميزانية والتنبيهات وموافقة صريحة.
- Phase12 تتطلب backup/restore rehearsal وموافقة cutover؛ Phase13 تعتمد عليها.
- نجاح CI لا يثبت Google Android أو تسليم البريد أو مزود دفع أو استعادة إنتاجية حقيقية.


## 11. تحديث التنفيذ — 23 نوفمبر 2026 (Phase06 closure / Phase07 progress)

- Phase06 COMPLETE؛ تقرير الإغلاق موجود في `phases/reports/PHASE-06-COMPLETION-REPORT-2026-11-23.md`.
- حذف المستخدم TEST وUSERS، وتحقق branch listing من وجود `main` وحده.
- بدأ Phase07 على main دون إنشاء فرع إضافي. أضيف `POST /api/v1/sync/wellness` وmigration 000013 وجداول الجلسات اليومية وسجل التغييرات وإيصالات upload.
- CI على SHA `ef3db49dea53c33622a716f8f46aa1dadccd5109`: Docker 85/925 SQLite و10/240 PostgreSQL، Pint، Security، Authentication 20/151 SQLite و4/99 PostgreSQL — جميعها SUCCESS.
- Phase07 IN_PROGRESS؛ تبقى multi-device convergence، offline retry/recovery، account switch/token revoke، full resync وdaily-summary conflict contract.
- لا production DB/secret reads أو migrations أو deploy أو AWS resources.

### سياسة الفروع الحالية

الفرع الدائم الوحيد هو `main`. تم حذف refs TEST وUSERS والتحقق من ذلك بعد الحذف. لا تنشئ فروع اختبار أو phase دائمة جديدة.


## 12. متابعة CI والتنفيذ — Phase07/08، 23 نوفمبر 2026

- Current main SHA: `f4a64407b3c5ca5b8de72def9e7e13009eca57d0`.
- Docker Validation [45204060525](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45204060525): SUCCESS — SQLite Feature 92/1,046؛ PostgreSQL Integration 12/265؛ queue worker configuration guards وruntime smoke وleast-privilege PASS.
- Authentication Regression [45204060572](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45204060572): SUCCESS — SQLite 20/151؛ PostgreSQL 4/99.
- Pint [45204060578](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45204060578): SUCCESS.
- Security [45204060417](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45204060417): SUCCESS؛ Gitleaks/Trivy اجتازا، وصورة الإنتاج ظهرت Clean دون security findings في ملخص Trivy.
- Phase07 تبقى IN_PROGRESS؛ شريحة Phase08 لا تغير هذا الحكم ولا تسمح ببدء Phase09 أو AWS.
- Phase08: إشعارات البريد مشفرة في queue database، after-commit، fixed retry deadline، bounded attempts/backoff؛ لم يتم ضبط مزود بريد أو push أو object storage.
- لم تُقرأ secrets ولم تُشغّل worker على بيئة إنتاج؛ لا migrations أو deploy أو موارد مدفوعة.


## 13. متابعة CI وحماية الإنتاج — 23 نوفمبر 2026

تم التحقق من اكتمال تشغيلات CI الأربعة التي كانت قيد التنفيذ على الرأس التوثيقي: Docker #45205731260 وSecurity #45205731207 وPint #45205731265 وAuthentication #45205731245. كلها SUCCESS؛ Pint تخطى فقط خطوات الملفات المتغيرة لعدم وجود PHP changes، بينما strict Pint ضمن Docker نجح.

خلال جرد workflows اكتشفت ستة workflows lifecycle تنشئ وتحذف حسابات اصطناعية على Render production وworkflow route probe. أزيلت الملفات السبعة من main لأنها ليست بوابات CI آمنة. لا يتم حذف/تعديل قاعدة الإنتاج أو أسرارها. Phase07 وPhase08 تظلان IN_PROGRESS ولا ينتقل العمل إلى Phase09.


### تحديث Phase08 — 24 نوفمبر 2026

- آخر SHA موثق: `f4a64407b3c5ca5b8de72def9e7e13009eca57d0`.
- CI الأربعة ناجحة: Docker Validation #45288019564، Authentication #45288019611، Pint #45288020088، Security #45288019627.
- Docker يثبت 109 Feature tests / 1,196 assertions على SQLite و15 Integration tests / 295 assertions على PostgreSQL.
- Phase08 لم تُغلق؛ S3-compatible test/staging وpush وmail provider وoutbox/idempotency وretention ما زالت شروطًا مفتوحة.
- orphan cleanup لا ينفذ حذفًا فعليًا افتراضيًا: يلزم `--apply` مع إعداد تفعيل صريح. لم تُنشأ موارد تشغيل أو تُستخدم credentials.


## 14. تحديث حالة التنفيذ — 24 نوفمبر 2026 (Phase08D / queue worker)

- رأس `main` المرصود: `d0aa6d4a0e467fe6d72619858b13ef30a466722e`.
- أضيف تنفيذ اختباري مباشر لـdatabase queue worker لمعالجة `DeletePrivateObjectJob`، والتحقق من اختفاء object وعدم تسجيل failed job، ثم تكرار job بأمان بعد اختفاء object.
- بوابات CI الأربع على SHA نفسه ناجحة: Docker #45289473199، Authentication #45289472959، Pint #45289473303، Security #45289472973.
- Phase08 ما زالت IN_PROGRESS؛ S3-compatible integration وexternal mail/push وoutbox/idempotency وretention policy ما زالت مفتوحة.
- لا ينتقل العمل إلى Phase09 قبل قرارات المنتج والدفع، ولا إلى AWS/deployment قبل Phase10 والموافقات المطلوبة.


## 15. تحديث Phase08E — 24 نوفمبر 2026

- SHA `8f34a0b0b725eb6704149154e2558eed81bc497f` اجتاز البوابات الأربع: Docker #45296772477، Authentication #45296772381، Pint #45296772496، Security #45296772309.
- تم اختبار transactional notification outbox على SQLite وPostgreSQL: تشفير الحمولات، HMAC unique event keys، after-commit rollback safety، retry/crash replay، وexpired worker-claim recovery.
- تم التحقق من Flysystem S3 adapter عبر S3Mock محلي داخل Docker؛ لا يوجد تكامل staging مع S3 provider فعلي أو مورد AWS.
- Phase08 تبقى IN_PROGRESS حتى مزود البريد/push الحقيقي، provider-native idempotency، S3 staging وسياسة retention/cost المعتمدة.

## 16. تحديث التنفيذ على main — 24 نوفمبر 2026

آخر SHA برمجي اجتاز CI الكامل: df390286cbe2170d4b18a96dad06835379091019.

- Phase07: ثلاثة أجهزة تتقارب بعد تحديثات متضاربة out-of-order؛ اختبارات SQLite/PostgreSQL تؤكد السجل النهائي والملخص اليومي. PostgreSQL pagination يحافظ على snapshot عند commit كتابة بعد الصفحة الأولى، ثم يستعيد full sync بعد cursor تالف.
- Phase08F: مسارات تسجيل Push التي يستهلكها تطبيق Flutter متاحة خلف Sanctum: POST /api/v1/devices/register لـFCM، POST /api/v1/push/subscriptions لـOneSignal، وDELETE /api/v1/push/subscriptions/{subscriptionId}. تخزين token مشفر، وفهرسة hash عبر HMAC، idempotency وowner scoping.
- CI proof: Docker [45320144852](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45320144852)، Authentication [45320144671](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45320144671)، Pint [45320144645](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45320144645)، Security [45320144702](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45320144702) — كلها SUCCESS على SHA نفسه.
- Phase07 و08 تظلان IN_PROGRESS. لا يجوز وصف sequential interleaving بأنه concurrent transaction stress test، أو وصف تخزين Push بأنه actual notification delivery.
- Phase09 تظل WAITING_EXTERNAL حتى قرارات المنتج والدفع. لا production DB/secrets/deploy/AWS paid resources.


## 17. إغلاق Phase07 وتقدم Phase08G–08I — 24 نوفمبر 2026

- Phase07 COMPLETE على أدلة App `d9418ea` / Android CI [45328849434](https://github.com/m5ham3ds/RAVEN23/actions/runs/45328849434) وBackend concurrent sync Docker [45411252479](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45411252479).
- App: 496 Flutter tests، 25 Android tests، ARM64-only APK بحجم 45.64 MiB.
- Backend 8-process PostgreSQL sync: request_bytes=4191، response_bytes=546، average=166.538ms، max=209.686ms، stale_conflicts=5/8، winning timestamp=5000؛ اختبارات التقارب والملخص اليومي نجحت.
- Phase08G: provider-neutral Push transport contract مع encrypted outbox، stable idempotency key، queue باسم `push`، provider مثبت داخل encrypted event، stale subscription suppression، global kill switch، وdefault binding إلى disabled transport.
- Phase08H: `notifications:outbox-status` يعرض counts/ages فقط دون PII أو payload أو token أو idempotency key.
- Phase08I: relay لا يرسل ولا يغير سجل Push المستحق أثناء تعطيل `RAVEN23_PUSH_ENABLED`؛ يظل pending حتى إعادة التفعيل.
- Final Backend SHA `1d354f7e57ee3b5c03ee003f0fb2dbc1eff78ca3`: Docker #45411252479 SUCCESS (125 SQLite / 1,382 assertions؛ 24 PostgreSQL / 493 assertions، 1 optional skip؛ S3Mock 1/8)، Auth #45411252843 SUCCESS، Pint #45411252483 SUCCESS، Security #45411252485 SUCCESS.
- Phase08 ما زالت IN_PROGRESS لأن real S3/mail/push provider staging وnative idempotency وسياسة retention/cost تتطلب اختيارًا/موافقة/اعتمادات خارجية. Phase09 WAITING_EXTERNAL لقرارات المنتج والدفع.


## 18. Phase09F closeout and Phase10A start — 24 November 2026

- Backend main SHA 009d2f1a9e8bf1a0f7ee82cc7f4939719eda8060 passed Docker [45450292965](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45450292965), Authentication [45450293025](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45450293025), Pint [45450293004](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45450293004), Security [45450292826](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45450292826): all SUCCESS.
- Phase09F COMPLETE at code/CI; Phase09 remains IN_PROGRESS for commercial/payment decisions. No checkout, top-up or payment provider enabled.
- Phase10 started incrementally with 10A: remove obsolete write-enabled Composer lock bootstrap; audit workflow inventory, triggers and permissions.
- Governance finding: main is the only branch but protected=false and no rulesets exist. Required-check activation needs GitHub admin settings write and remains open; no deployment or production modification is included.



## تحديث 24 نوفمبر 2026 — Phase10

- 10A COMPLETE بعد نجاح بوابات CI الأربع على SHA 8889f4f8da2acaedad2ed7420d30e6a35d8f2f63.
- 10B IN_PROGRESS: تقييم branch protection/required checks مكتمل، لكن main ما زال unprotected ولا توجد rulesets؛ تفعيل إعدادات GitHub يتطلب مالك/Administrator.
- 10C IN_PROGRESS: migration rehearsal مستقل لقاعدة فارغة وsnapshot قديم اصطناعي قيد التحقق عبر CI.
- لا يعتبر هذا جاهزية إصدار أو تفويضًا للنشر أو تغيير قاعدة الإنتاج.


## تحديث 24 نوفمبر 2026 — Phase10C closeout / Phase10D start

- 10C COMPLETE على SHA b8c0bb91cea76db003501e81ec30dce09e3bf858: Docker 146 SQLite / 1,548 assertions؛ PostgreSQL 31 / 541 مع optional skip؛ S3Mock 1/8؛ Auth SQLite 20/172 وPostgreSQL 4/99؛ Pint وSecurity SUCCESS. اختبار empty schema وlegacy snapshot نجحا.
- 10D IN_PROGRESS: API v1 contract manifest (39 routes)، وثيقة العقد، وautomated router/auth/response/error contract tests بدأت على main؛ تنتظر CI.
- 10B تبقى مفتوحة لحماية main وrequired checks لأنها تحتاج صلاحيات GitHub Admin ونموذج enforcement يطابق سياسة single-main branch.


## 16. Phase11B1 trust-boundary remediation verified — 26 November 2026

- Verified repository SHA: c17fc84ac0f6acbe4a6d300913871441fb4e7ebe; application/runtime baseline remains 84b87d9e2b746a0fa6c1fca26ae57c02d36d9181، والتغيير هنا workflow/documentation فقط.
- Docker Validation [45723087433](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45723087433) وAuthentication [45723087469](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45723087469) وPint [45723087423](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45723087423) وSecurity [45723087484](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45723087484) كلها SUCCESS على SHA نفسه.
- تم تقليل صلاحيات Docker validation إلى contents: read، ونقل OIDC/Sigstore permissions إلى وظيفة signing منفصلة مقيدة بـtrusted main push أو workflow_dispatch وبعد نجاح Docker. PR events لا تحصل على هذه الصلاحيات.
- تم إصلاح action resolution باستخدام actions/download-artifact@v8.0.2. اكتمل التحقق من مدخلات الإصدار والتراجع والـSHA256، وخمس attestations (current/rollback provenance & SBOM + signed release manifest) وحزمة الإصدار immutable.
- هذا لا يفعّل branch protection ولا cloud deployment identity أو registry push. 10B OPEN؛ 11A cost scorecard WAITING_INPUT؛ 11B2 و11C–11F تظل WAITING_EXTERNAL حتى تتوفر الاعتماديات والموافقات. لا موارد أو نشر.


## 11. قرار ترتيب إعداد حماية GitHub — 26 نوفمبر 2026

أُجّل إعداد Branch protection وRequired status checks يدوياً حتى اكتمال خطة تطوير Backend بالكامل بناءً على توجيه المستخدم. لذلك:
- تستمر مراحل تطوير API/domain/schema/tests وCI المعتادة دون انتظار تفعيل الحماية.
- Phase10B تبقى `DEFERRED_BY_OWNER` ولا تُعتبر مكتملة.
- يظل إغلاق 10B شرطاً قبل Phase11B2 enforcement وقبل نشر Staging/Production.
- تفاصيل الإعداد اليدوي وأسماء required checks واختبار enforcement محفوظة في `phases/reports/POST-PLAN-MANUAL-BRANCH-PROTECTION-SETUP.md`.


## 15. تحقق Phase11C provider-neutral IaC — 26 نوفمبر 2026

- تم التحقق من رأس main `c709ba7a73aa9ab6d05aa1b6971e44b6912d97dc` ومن تشغيلات Docker/Auth/Security/Pint الأربع الناجحة على SHA نفسه.
- تشغيل IaC رقم [45754424342](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45754424342) نجح على `f95e361`، ومقارنة commit أثبتت أن التغييرات اللاحقة كانت في مواصفة Phase11 فقط دون تغيير ملفات IaC أو workflow. نجحت 18/18 guardrail regression cases مع fmt/init/validate/provider-free plan.
- لا يعني هذا إغلاق Phase11C: adapter modules تتطلب provider وregion وworkload/cost inputs. تظل 11C IN_PROGRESS و11D–11F WAITING_EXTERNAL/DEPENDENCY.
- لم يُنفذ apply أو إنشاء state backend أو موارد خارجية. 10B لا تزال مؤجلة بطلب المالك؛ 11B2 لا تبدأ قبل إغلاقها.

## 19. Phase08K وتصحيح Symfony security baseline — 26 نوفمبر 2026

- أضيفت تغطية integration-level للـdatabase queue worker باستخدام `TransientFailingNotificationOutboxTransportFake`: ثلاث محاولات نقل فاشلة، بقاء سجل outbox pending أثناء retry، ثبات idempotency key، ثم status=failed ووجود failed_jobs بعد terminal exception، دون إرسال إلى provider حقيقي.
- أصلح PSR-4 namespace للـfixture قبل تشغيل النسخة النهائية.
- كشف Composer audit خمسة advisories في Symfony HTTP Kernel/Mailer/Routing والعائلة المرتبطة. تم تحديث الحزم المتأثرة إلى `v8.1.12`؛ ارتفع سبعة lock entries، ثم أصبح Composer audit بلا findings.
- على SHA `1e79bb3`: Docker 151 SQLite / 1,719 assertions؛ PostgreSQL 31 / 546 مع optional skip واحد؛ S3Mock 1 / 8؛ Auth 20 / 172 وPostgreSQL 4 / 99؛ Pint وSecurity SUCCESS.
- تشغيل Docker baseline تعمّد skip rollback/signing مؤقتًا بعد تغيير dependency baseline؛ تم الآن إعادة تفعيل جميع بوابات rollback/release وإسناد هدف rollback إلى هذا SHA الذي اجتاز البوابات الأربع. سيُثبت push التالي traffic rehearsal والتوقيعات على المسار الكامل.


## 20. Phase12 safe preflight — synthetic PostgreSQL backup/restore

- أضيف مسار تحقق مستقل إلى Docker Validation يستخدم خدمة PostgreSQL 16 المؤقتة في GitHub Actions فقط.
- التجربة تنشئ بيانات اصطناعية، وتنفذ pg_dump custom-format ثم تشفيرًا مؤقتًا وفك تشفير مع SHA-256، وتستعيدها إلى قاعدة ثانية مستقلة.
- معيار المطابقة يشمل صفوف الحسابات وmedia progress والأحداث، بصمات البيانات، constraints وindexes؛ يتم حذف قاعدتي الاختبار آليًا، ويحفظ JSON evidence artifact لمدة 30 يومًا.
- **لا تعني النتيجة (حتى عند نجاح CI) أن Phase12 COMPLETE أو أن Phase11 أغلقت.** تبقى Phase12 WAITING_DEPENDENCY حتى اكتمال المراحل 04–11، واعتماد المصدر والوجهة، backup/restore حقيقيين معزولين، قرار التزامن وcutover والموافقة المحددة.
- حالة هذا التغيير: ينتظر أول تشغيل CI على commit التنفيذ؛ لا production data/secret/DB أو cloud resources أو cutover.


## 21. Phase12 CI preflight — إصلاح اعتماد أداة OpenSSL

- فشل أول تشغيل للخطوة الجديدة على `19bbeea` بسبب عدم وجود executable `openssl` في صورة PostgreSQL Alpine؛ توقف قبل تنفيذ dump أو إنشاء أي restore output.
- أضيف تثبيت الحزمة داخل الحاوية المؤقتة قبل تشغيل السكربت. لا يتغير مصدر/وجهة PostgreSQL أو قيد localhost أو بيانات الاختبار.
- إعادة التحقق على commit الإصلاح مطلوبة قبل تسجيل PASS؛ تبقى Phase12 WAITING_DEPENDENCY.


## 22. Phase12 synthetic restore diagnostics

- المحاولة الأولى وجدت أن PostgreSQL Alpine لا تتضمن OpenSSL؛ أضيف تثبيت الأداة في حاوية CI المؤقتة.
- المحاولة الثانية أنشأت البيانات الاصطناعية ثم انتهت برمز 1 دون رسالة تميّز خطوة dump/encryption/restore/compare؛ أضيفت الآن diagnostics وassertions صريحة.
- لا يسجل هذا المسار PASS قبل تشغيل Docker جديد على SHA التشخيصي ورفع دليل JSON.


## 12. انتقال Phase11 إلى التأجيل وفتح Phase12A — 28 نوفمبر 2026

- Phase11 متوقفة عند أول حد يتطلب اختيار مزود أو منصة أو تكلفة أو حساب خارجي؛ هذه ليست موافقة على إكمال 11B2 أو provisioning. يظل 11A و11B1 مكتملين تقنيًا، و11C guardrails المحايدة مثبتة، بينما تبقى adapters وstaging وdeployment مؤجلة بقرار D-050/D-051.
- تم فتح Phase12A فقط: استمرار جرد البيانات والمخطط والاختبارات الاصطناعية المحايدة، مع توسيع CI ليحاول backup/restore مشفرًا لنسخة كاملة من قاعدة PostgreSQL المؤقتة بعد تطبيق migrations.
- اختبار full-schema الجديد يقارن migration ledger وعدد ملفات migrations، والجداول العامة، والأعمدة والقيود والفهارس وتعريفات sequences وtriggers وviews، ثم عدد الصفوف وبصمة محتوى كل جدول. لا يرفع قيم الصفوف إلى Artifact؛ يرفع أعدادًا وبصمات فقط.
- الالتزام 46dd00b أضاف السكربت والـworkflow بعد مراجعة مسار اتصال CREATE/DROP ومتغير rehearsal. النتيجة ما تزال بانتظار CI؛ لا تسجل PASS قبل انتهاء Docker gate بنجاح.
- لا اتصال بقاعدة Neon/Render أو Firebase، ولا قراءة secrets، ولا backup/restore لبيانات مستخدمين، ولا اختيار target DB أو cutover أو تغيير DNS.
- تظل Phase12 الكلية IN_PROGRESS فقط لأعمال 12A المحايدة؛ 12B real-source/target migration و12C cutover/hypercare تنتظر قرار الخدمات والموافقات المحددة.


## 13. Phase12A full-schema CI acceptance and data mapping — 28 November 2026

- اجتاز Docker Validation #671 على main commit 72730281a6c96208979e4c8a1eaa46fbc723dcdd تمرين full-schema PostgreSQL backup/encryption/restore؛ تقرير artifact سجل 23 migration files و23 ledger rows و34 public tables، مع تطابق schema/data manifests.
- بقية بوابات الرأس نفسه: Docker #671 SUCCESS؛ Authentication #293 SUCCESS؛ Security #417 SUCCESS؛ Pint #415 SUCCESS. IaC لم تتغير منذ IaC #31 SUCCESS على dbd281c (30/30 guardrails)، ولذلك يسجل التقرير SHA منفصلًا ولا يدعي أنها أعيد تشغيلها على 7273028.
- خريطة البيانات وعقد integrity أصبحت في \`phases/PHASE-12-DATA-MAPPING-AND-INTEGRITY.md\`. تفرق بين API export v3 ونسخة database كاملة، وتحدد أن source/target الحقيقيين لا يزالان مجهولين حتى الموافقات.
- Phase12A تبقى IN_PROGRESS حتى إكمال mapping والمخاطر/التسلسل والـsequence high-water checks وخطة consistent snapshot/delta المحايدة. لا يبدأ 12B/12C قبل D-051 وقرار الخدمات والمصدر/الوجهة وموافقات منفصلة.


## 14. Phase12A — Flutter source candidates and sequence-state validation — 28 November 2026

- أضيفت أدلة قراءة فقط من مستودع التطبيق m5ham3ds/RAVEN23@387feafb4865d991223897088b82eacb7a42061a: legacy Firebase/Firestore PRD، SQLite local stores، LegacyFirebaseSession، وLaravelSyncCoordinator. لا يثبت ذلك مصدر الإنتاج الحالي.
- ظهرت فجوة يجب إبقاؤها معلّقة: PRD القديم يقترح Firebase Auth Scrypt import وحقول firebase_uid/hash_algorithm/password_salt؛ مخطط Laravel الحالي لا يتضمنها. إذا تم اختيار Firebase لاحقًا فهذا blocker تصميمي، لا تنفيذ في هذه المرحلة.
- full-schema PostgreSQL CI rehearsal على 6750eac566c513c4fc97951f1b80cb7f54cd0c0a نجح كخطوة مستقلة: 23 migrations/ledger rows، 34 public tables، 21 sequences، state matched، schema/data fingerprints matched، safety flags سليمة. Artifact #15236350311، digest sha256:907d099c910c463919fea0842a7b43f22723a356c9f756d304ec09ded778a0b6.
- في نفس SHA، Pint #419/Auth #297/Security #421 SUCCESS. Docker #675 ما زالت في isolated rollback عند آخر poll؛ لا تعلن البوابة كاملة حتى job/signing تنتهي. IaC #31 بقيت صالحة على dbd281c لأن ملفات IaC لم تتغير.
- Phase12A تواصل source mapping والـguest/offline data coverage؛ Phase12B/12C تنتظران القرار الموحد وموافقات المالك.


## 15. Phase12A — اكتمال Docker #675 وإصلاح sequence-state — 28 November 2026

- Docker #675 (46078577654) SUCCESS على runtime SHA 6750eac؛ تضمنت full-schema backup/restore، التحقق من 21 Sequence، isolated rollback للصورة السابقة، وتوقيع أدلة الإصدار.
- Docker #674 فشلت لأن دالة sequence manifest قرأت $2 مع set -u دون parameter؛ تم إصلاح مصدر اسم ملف الاستعلام في 6750eac وأعيدت التجربة بنجاح.
- Pint #419/Auth #297/Security #421 SUCCESS على 6750eac؛ IaC #31 بقيت SUCCESS على dbd281c لأن مسارات infra لم تتغير.
- التحديثات اللاحقة على main وثائقية فقط بعد نجاح runtime SHA؛ الفرع الوحيد main.
- Phase12A تبقى IN_PROGRESS لعمل source-of-truth/guest/offline and mapping acceptance؛ Phase12B/C ما زالتا مؤجلتين.


## 16. Phase12A — field-level mapping and offline operation safety — 28 November 2026

- تمت إضافة field mapping بين local SQLite bookmark/recent/wellness/playlist schemas وبين Laravel sync controllers والجداول.
- تمت إضافة قواعد حفظ identity/tombstones/progress timestamps/owner mapping/revisions/operation queues.
- تم تحديد contract gap: local playlist schema تحتوي source_provider/source_id/share_code/share_url؛ API الحالي لا يقبلها ولا يعيدها. يتطلب قرارًا صريحًا إن كانت قيمًا محلية أو user-visible sync data.
- لا تغييرات في التطبيق أو Backend API/database schema؛ مرحلة 12A توثق وتختبر contract فقط قبل قرار المصدر/الوجهة.


## 17. Phase12A — playlist import/sharing contract gap

كشف تدقيق العميل/الخادم أن واجهات import/sharing متوقعة في Flutter لكنها غير منفذة في Backend الحالي. لا ننفذها ضمن Phase12، ولا نفترض توافر تلك البيانات مركزيًا. تراجع ضمن contract review مع Phase06؛ تظل Phase12 تحفظ SQLite fields محليًا ولا تجري migration فعلية.


## 18. Phase13A opened after successful CI review — 28 November 2026

- أحدث main قبل هذا التغيير كان f46751768a4299aa08de221911343c2f2abb9520، والفرع الوحيد main.
- Docker Validation #681, Security #427, Authentication #303, Pint #425 كلها SUCCESS على f467517. تغييرات Infra لم تحدث، لذلك IaC #31 لا تزال latest relevant pass (30/30) على dbd281c. auth-smoke workflow manual فقط ويتطلب api_base_url؛ لا عنوان staging معتمد، لذلك لم يُشغّل.
- بناءً على نجاح البوابات، بدأ نطاق Phase13A المحايد بموجب D-053 بالتوازي مع بقاء Phase12B/12C الخارجية مؤجلة. لا يعني ذلك أن Phase12 COMPLETE أو أن Phase13 التشغيلية بدأت.
- Phase13A runbooks/SLI/SLO/RPO/RTO forms هي وثائق design فقط؛ كل القيم والعتبات والأدوار والجدولة والتكلفة TBD.
- 13B live monitoring, alert delivery, provider backup, restore drills, DNS, deployments and production access remain gated by Phase12 COMPLETE and later owner/provider approvals.


## 19. Phase13A design baseline review — 28 November 2026

- تم تدقيق runbooks وSLI/SLO وRPO/RTO وDR templates في `PHASE-13-OPS-RUNBOOKS.md` ومطابقتها مع Laravel health/readiness، queue/outbox، private media، runtime worker guards، وCI backup/restore/rollback evidence.
- كل target أو threshold أو cadence أو retention أو owner أو severity أو cost/RPO/RTO غير المعتمد بقي `TBD`; لا توجد أرقام تشغيلية مفترضة.
- CI على `4bf0535b587aeb6f8e7ca333224d3d8585716714`: Docker #682، Security #428، Authentication #304، Pint #426 — SUCCESS.
- Phase13A design baseline أصبح مراجعًا كوثيقة؛ هذا لا يغلق Phase13 ولا يحقق التشغيل الفعلي. Phase13B تظل WAITING_DEPENDENCY حتى Phase12 COMPLETE والاعتمادات اللاحقة.
- المرحلة التالية المسموح بها الآن هي متابعة عناصر Phase12A المحايدة (مصدر الحقيقة المرشح، نطاق بيانات الأجهزة/الضيوف/العمليات غير المرفوعة، وفجوات mapping)؛ لا يبدأ 12B/12C أو 13B.

## 20. Phase12A — جرد مخازن الأجهزة وguest/offline merge — 28 نوفمبر 2026

- قورِن RAVEN23 source المثبت على `387feafb4865d991223897088b82eacb7a42061a` مع رأس app main `51f12760cc4e06a5651f7e07dbd89f774bafece4`؛ commit واحد فقط غيّر وثائق phases، لذا لا تغيّر في مصدر كود SQLite/sync المراجع.
- أضيفت خريطة دقيقة لستة SQLite stores وSharedPreferences journal المنفصلة، مع تمييز owner-suffixed databases من Wellness shared DB keyed by owner_id.
- سُجلت مخاطر guest merge: نقل pending playlist operations دون confirmed lists/items/share/source metadata، وعدم وجود نقل صريح لbookmark known/deletion journals. هذه فجوات مصدرية يجب اختبارها، وليست ادعاءً بفقد بيانات مستخدمين حقيقيين.
- Phase12A تبقى IN_PROGRESS حتى توفير synthetic acceptance coverage أو إثبات عدم قابلية الوصول للحالات، وحسم مصدر الحقيقة ومجموعة الأجهزة offline. لا يبدأ 12B/12C أو 13B.
- التقرير: `phases/reports/PHASE-12A-DEVICE-LOCAL-STORES-AND-GUEST-MERGE-REVIEW-2026-11-28.md`.
## 21. Phase12A — runtime owner scopes وFirebase legacy re-key — 28 نوفمبر 2026

- الوضع الافتراضي للتطبيق غير المحلي يحول MigrationFlags إلى auth/ads/sync، ويضبط injector قيمة LibraryScope.enabled عند owner change. الحسابات المصادق عليها تستخدم owner-suffixed SQLite stores؛ guest يبقى local-only لأن coordinator يشترط owner يبدأ بـ user: للمزامنة.
- FirebaseSessionBridge يطلب نقل owner من Firebase UID إلى Laravel ID. callback الحالي في main.dart ينقل Wellness فقط ولا يعيد ربط bookmark/recent/playlist DB files أو SharedPreferences journals.
- اختبار Firebase bridge يختبر callback fake لا نقل البيانات، وPOST /api/v1/auth/firebase/exchange غير موجود في Backend routes الحالية. لذلك لا يوجد إثبات end-to-end لنقل Firebase account.
- تبقى Phase12A IN_PROGRESS حتى إضافة synthetic owner-rekey acceptance تشمل كل المخازن والـjournals وحسم prior-release guest playlist state؛ لا يفتح هذا 12B/12C أو Phase13B.

## Phase12A — Device merge and snapshot/delta acceptance specification (28 November 2026)

The next provider-neutral design slice is documented in `phases/PHASE-12A-DEVICE-MERGE-AND-SNAPSHOT-ACCEPTANCE.md`. It defines synthetic test cases for confirmed/pending playlists, bookmark journals, legacy Firebase owner re-key across all local stores, tombstones, acknowledgement/replay, owner isolation, aggregate-only manifests, and consistent snapshot/delta boundaries.

**State boundary:** the specification is complete; client implementation, fixtures, CI execution, and all PL/BM/OWN/SNAP/DELTA test results remain pending. The work is owned by the Flutter repository because the affected SQLite and SharedPreferences merge code lives there. No Flutter repository change is included in this Backend commit. Phase12A remains IN_PROGRESS; Phase12B/12C and Phase13B stay gated exactly as defined above.

## Phase12A — Legacy Firebase session exchange contract (28 November 2026)

A Backend design draft now documents the client-expected `POST /api/v1/auth/firebase/exchange` contract, a dedicated Firebase Secure Token verifier, unique Firebase UID mapping, account-conflict handling, session/device policy, and the local owner-rekey retry boundary. See `phases/PHASE-12A-FIREBASE-SESSION-EXCHANGE-CONTRACT.md`.

This remains **design only**. The route and Firebase UID persistence do not exist in Backend; Firebase project/source approval, UID-to-account policy, revocation policy, and client owner-rekey state machine remain unresolved. No provider integration or app-repository change is authorized by this document.

## Phase12A — Private media object inventory and integrity (28 November 2026)

The private media design handoff is documented in `phases/PHASE-12A-PRIVATE-MEDIA-OBJECT-MIGRATION-AND-INTEGRITY.md`. It treats `user_media` metadata and private object bytes as separate migration entities, requires byte-level SHA-256/size read-back, exact owner/key reconciliation, private destination visibility, source retention, and an approved DB/object/queue snapshot-delta boundary.

**لقطة تاريخية كما كانت في 28 نوفمبر 2026، قبل تنفيذ الشريحة في 29 نوفمبر:** **Not implemented:** no media inventory/manifest or copy verifier exists yet; no actual disk/bucket has been inspected; no object bytes were read or copied. The current default in repository configuration is local private storage, but deployment configuration is unknown. Phase12A remains IN_PROGRESS; Phase12B/12C and Phase13B remain gated.

## 40. Phase12A Backend — متابعة قبول سجل حذف وسائط الحساب (29 نوفمبر 2026)

- تمت إضافة اختبار قبول إلى `tests/Feature/UserMediaTest.php` في الالتزام `7676cf651891a40258bdcb83ce380b66ef6ddd91`: ملفان اصطناعيان يرفعان إلى حساب اختباري؛ عند حذف الحساب يجب تسجيل upsert/upsert/delete/delete revisions 1–4، مع إزالة صفوف metadata وجدولة مهمتي cleanup.
- بوابات SHA الموحد: Docker #711 وAuthentication #333 وSecurity #457 وPint #455 — SUCCESS. Docker سجل SQLite Feature 178/1,957؛ PostgreSQL 33/587 (S3-specific tests تخطيت في هذا job فقط)؛ S3Mock منفصل 2/15.
- هذه تغطية قبول إضافية لسلوك Backend الموجود، وليست نقل وسائط إلى وجهة فعلية ولا إغلاق Phase12A.
- يبقى Firebase exchange تصميمًا فقط حتى حسم سياسة الهوية/ربط الحساب وProject/Tenant والتحقق من الإلغاء؛ لا تنشئ route أو migration بافتراض.

## 42. Phase06 follow-up — public playlist sharing Backend slice (29 November 2026)

The original Phase06 sync scope remains COMPLETE. A subsequent contract follow-up implemented the public/private sharing surface without reopening or rewriting the historical Phase06 completion report:

- `PUT /api/v1/playlists/{playlist}/sharing` — Sanctum-authenticated, owner-scoped visibility change.
- `GET /api/v1/shared-lists/{code}` — public read of explicitly public lists only.
- `user_playlists.is_public` defaults to false; `share_code` is nullable and unique. The share code is retained while private so the same link can be re-enabled.
- Visibility changes are appended to the playlist change stream and advance the playlist sync revision; the URL base is configurable separately from the API hostname through `RAVEN23_PUBLIC_PLAYLIST_URL_BASE`.
- The API manifest and prose contract now contain 41 route/method/auth records. SQLite, PostgreSQL, and API contract tests cover the new behavior.

Playlist import remains a separate missing contract: preview/start, status, cancel, and commit routes for external sources are not implemented. No TMDB/IMDb integration or source provider was selected. Phase12A therefore remains IN_PROGRESS; confirmed local playlist merge, bookmark journals, owner re-key and Firebase exchange acceptance remain open. This work does not authorize Phase12B/12C or Phase13B.


## Phase12–13 — Backend-only scope boundary and owner instruction (30 November 2026)

The Backend-only audit is recorded in `phases/reports/PHASE-12-13-BACKEND-ONLY-SCOPE-AUDIT-2026-11-30.md`. This repository remains the only permitted work target until the owner explicitly reopens another repository.

- Backend branch policy remains `main` only; no secondary branch is permitted.
- Decision D-054 prohibits any interaction with `m5ham3ds/RAVEN23`, including read-only inspection, until a new explicit owner instruction.
- Do not mark Phase12A COMPLETE while client-local merge, bookmark-journal, snapshot/delta, or owner-rekey acceptance remains untested.
- Firebase exchange and playlist import remain decision/contract gated; do not invent identity or import behavior.
- Phase12B/12C and Phase13B remain externally gated under D-050/D-051. CI synthetic evidence does not substitute for real source/target rehearsal or production operations.
- This boundary does not change provider selection timing. No provider is selected before the unified post-plan review.


## D-055 — سجل خطة AWS Free Plan السابقة — 1 ديسمبر 2026

تم تنفيذ Stage0 وStage1 وStage2 من خطة `PROVIDER-INDEPENDENT-AWS-FREE-TRIAL-EXECUTION-PLAN.md`، وتبقى أدلتها محفوظة وقابلة لإعادة الاستخدام ضمن اختبارات portability المحايدة. لكن D-056 حدّد Render + Neon + Cloudflare R2 كمرشح معماري حالي، وأوقف AWS-first Stage3–Stage9 كمسار نشط. لا تبدأ AWS preflight أو modules أو resources أو staging إلا بعد إعادة تحديد النطاق وموافقة منفصلة. لا يغير ذلك D-054 أو شروط Phase12/13.

## D-056/D-057 — التوجيه الحالي

Render + Neon + R2 مرشح اقتصادي للتقييم لا ارتباط دائم. يجب أن يكون كل مزود قابلاً للاستبدال منفرداً أو مع بقية المزودين دون تعديل Domain/API. راجع `DECISIONS.md` و`PROVIDER-PORTABILITY-AND-INDEPENDENT-SWAP-PLAN.md`.


## 50. Phase12 PostgreSQL 18 legacy rehearsal accepted and Render–Neon identity matched — 3 December 2026

- Fixed the CI rehearsal's stdin forwarding on `main` in `c3c885dd6c1df526882aa6de735135df366070df`.
- Exact-SHA CI gates: Docker #737, Security #483, Authentication #359 and Pint #481 all SUCCESS. The PostgreSQL 18 rehearsal applied 17 pending migrations on synthetic legacy data, preserved the orphan historical ledger row and account/token/session/cache/queue fixtures, and passed the second idempotent migration run.
- Trusted main release evidence completed 17/17 steps, including signed provenance, SBOM and immutable manifest verification.
- The owner-supplied Render connection hostname matches the existing Neon project/endpoint/database in `aws-us-west-2`; this is endpoint identity evidence, not a live login or production data validation.
- The provided role is named `neondb_owner`; keep the ordinary API role least-privileged and separate from the one-off migration role. The supplied credential must be rotated because it was exposed in conversation. Confirm the `-pooler` connection mode because endpoint metadata currently reports pooler disabled.
- Render auto-deploy remains off, no deploy/config/secret changes were made, and no live database migration was run.
- Phase12A remains IN_PROGRESS; Phase12B/12C remain externally/owner gated, and Phase13B remains gated. A verified real backup/restore, row-level integrity comparison and explicit migration approval are still required before production migration. Client-local device/guest merge and Firebase owner re-key remain outside the permitted Backend-only repository scope.


## 51. CI #738 — latest documentation SHA accepted; no phase transition is unblocked — 3 December 2026

- Exact `main` SHA `ac4d262e6652894e96cc6edb13085aabc8131e28`: Docker #738, Security #484, Authentication #360, Pint #482 all SUCCESS.
- Docker validation: 32/32; trusted-main release evidence: 16/16. Signed SLSA provenance, SBOM, immutable release manifest and rollback evidence are verified.
- GitHub branch inventory contains `main` only; no open pull requests.
- Phase12A backend-owned Neon PostgreSQL 18 rehearsal is accepted: 17 pending migrations, synthetic data retention, historical ledger preservation and idempotent second run. Render endpoint identity matches Neon project `raven23-database` by metadata only; no live authentication, SQL, backup or production migration was done.
- Phase13A is already a reviewed provider-neutral design baseline. The next unsatisfied phase gates are not currently executable inside Backend alone: Phase12A client-local device/guest merge and owner re-key remain blocked by D-054; Firebase and import behavior require owner decisions; 12B/12C and 13B require real backup/restore, source/target and operational approval.
- Therefore no new phase was marked COMPLETE or started. Continue on `main` only when one of those gates is explicitly reopened; do not interact with `m5ham3ds/RAVEN23`, rotate secrets, alter Neon roles/pooler, deploy Render, or run production migrations without the specific authorization and safe procedure.


## 52. Phase12A client guest-transfer slice accepted; remaining snapshot/identity gates stay open — 3 December 2026

Owner scope was reopened narrowly for m5ham3ds/RAVEN23 playlist transfer, guest merge, bookmark journals, legacy Firebase local owner re-key, and related tests. App commit a5520b2a562c28ea76134a54ddc570cd518322f8 passed CI #340 (516 Flutter tests, 25 Android contract cases, ARM64 APK build and audit). The accepted code slice copies confirmed playlists/items and source/share metadata, deduplicates pending operation IDs, merges bookmark known/deletion journals, performs local owner re-key across library/playlist/Wellness stores, and retries a failed Firebase owner-move callback using a durable marker.

This is partial Phase12A acceptance only. The outstanding criteria are source/ACK/unchanged-snapshot cleanup, same-ID/different-content conflict records, partial-ACK/process-death/write-after-snapshot cases, explicit stale-cursor invalidation, a global write barrier, aggregate-only snapshot manifest validation, and durable high-water delta replay. The Backend Firebase exchange endpoint and owner/revocation policy are also not accepted; app bridge tests use synthetic exchange responses.

Backend HEAD 6e9a1082114d29cf92c22d30c762870e3485eab1 passed Docker #739, Security #485, Authentication #361 and Pint #483. No Backend runtime/API/migration files were changed. Phase12A remains IN_PROGRESS; 12B/12C and 13B remain gated. D-054 remains closed outside the exact limited application scope explicitly reopened by the owner. No production backup, live migration, deployment, provider mutation, or cutover occurred.


## 11. مزامنة المشروع وتقييم الجاهزية — 8 ديسمبر 2026

- المصدر الحالي على `main`: `3511b279a1f39a3adc4901e018fae5c819f8172d`؛ Docker #745 وSecurity #491 وAuthentication #367 وPint #489 نجحت على SHA نفسه. انظر تقرير المزامنة الشامل في `phases/reports/PHASES-FULL-PROJECT-AND-READINESS-SYNC-2026-12-08.md`.
- حالات المراحل لا تتغير بهذه المزامنة: 00–03 و05–07 COMPLETE؛ 04 PARTIAL؛ 08/09/10/12/13 IN_PROGRESS؛ 11 PAUSED/DEFERRED؛ 14/15 PROPOSED / ENTRY BLOCKED.
- لا يزال عقد API عند 41 route records، وآخر تغيير schema/API معروف هو عقد مشاركة القوائم على `00f809bbad92c6a0709e159802cd8db0bd0c05b5`. لا تضف endpoint أو migration لتلبية توقعات العميل دون contract review ومعايير اختبار.
- Backend جاهز للتطوير والاختبارات المحلية/المعزولة، وليس إطلاقاً مستضافاً معتمداً؛ موانع التشغيل والتخزين والـdelivery وBootstrap/messages وقاعدة Neon موثقة في تقرير 8 ديسمبر.
- D-054 وD-050/D-051 وD-056/D-057 وسياسة main-only تظل نافذة دون تغيير.


## 12. خطة إغلاق العوائق الحرجة والمرتفعة والمتوسطة قبل النشر — 9 ديسمبر 2026

تم توحيد النواقص في خطة تنفيذ P0/P1/P2 وبوابات النشر:
- `PRELAUNCH-REMEDIATION-PLAN.md` — الأقسام A–H، معايير الخروج، checklist وشروط التأجيل.
- `reports/PRELAUNCH-BACKEND-READINESS-AND-PRIORITY-PLAN-2026-12-09.md` — تقرير المزامنة وتصنيف المخاطر.
- أُغلق القسم A على SHA `740d21825a7918853908af63a479d64f9e14eeb7`. أُقبلت شريحة القسم B المحايدة وشريحة القسم C الاصطناعية على SHA `05f7af0f3f1254f488bca87fe95f4f3cc2a5cf4e`؛ Docker #759 / Security #505 / Authentication #381 / Pint #503 كلها SUCCESS. تفاصيل التمارين وحدودها في تقرير `PRELAUNCH-SECTION-C-DATABASE-MIGRATION-INTEGRITY-2026-12-10.md`. بدأ القسم D داخل Backend لمراجعة snapshot/delta/ACK/conflict/cursor safety؛ قرارات Firebase/provider الحقيقية وNeon production تظل مؤجلة/محمية.
- لا يتغير D-054 أو main-only أو D-050/D-051 أو D-056/D-057. لا اختيار مزود أو موارد أو deploy أو بيانات إنتاج ضمن خطة الكود الحالية.

## 13. قبول القسمين B/C وبدء القسم D — 10 ديسمبر 2026

- آخر SHA كامل اجتاز البوابات الأربع: 05f7af0f3f1254f488bca87fe95f4f3cc2a5cf4e (Docker #759, Security #505, Authentication #381, Pint #503)، مع نجاح trusted-main signing job.
- القسم B مقبول على مستوى Backend-neutral فقط؛ لا Firebase exchange أو UID migration أو auto-link أو mail provider delivery.
- القسم C الاصطناعي مقبول على مستوى CI؛ PostgreSQL 18 legacy rehearsal وencrypted backup/restore وfull-schema restore جميعها PASS. لا يدل ذلك على استعادة/ترحيل Neon الحقيقية.
- المرحلة النشطة التالية: Section D — Sync, Snapshot & Contracts، Backend فقط. Phase12A تبقى IN_PROGRESS، و12B/12C و13B gated.

## 14. Section D — Sync, Snapshot & Contracts audit — 10 December 2026

The Backend-only audit is recorded in `phases/reports/PRELAUNCH-SECTION-D-SYNC-SNAPSHOT-CONTRACT-AUDIT-2026-12-10.md`.

- Existing per-domain sync behavior is documented and backed by Feature/PostgreSQL tests: bookmark operations/tombstones; playlist operation log and snapshot revision; preferences revision/receipts; recently-watched timestamp conflict/tombstones; Wellness change journal and signed snapshot cursor; private-media journal.
- No global multi-store write barrier, six-store snapshot epoch, aggregate manifest validator, or durable per-device ACK exists in Backend. Client-local requirements remain blocked by D-054.
- Cursor contract mismatch and recently-watched retention/pagination issues are documented. No new runtime code, endpoint, or migration has been added.
- Section D remains IN_PROGRESS. D1 is owner-approved under D-058. D2 now has owner/domain/revision-window guards for v1 numeric cursors and adversarial SQLite/PostgreSQL tests; the new commit's CI must pass before D2 is accepted. D3's 90-day boundary and PostgreSQL ACK/compaction regression tests passed on the previous fully verified SHA. D4 static audit is complete; bounded-pull runtime remains separate and requires a stable snapshot strategy.


## 15. Section D2 — Cursor safety readiness — 10 December 2026

The D2 static audit is documented in `phases/reports/PRELAUNCH-SECTION-D2-CURSOR-SAFETY-READINESS-2026-12-10.md`.

- Bookmark and Playlist queries filter by the authenticated owner, but the integer `next_cursor` is not cryptographically or logically bound to the owner/domain/revision window.
- A foreign/high cursor can suppress eligible changes belonging to the current owner; this is a completeness risk, not evidence of cross-owner row disclosure.
- Existing normal pagination and owner-isolation suites pass. Dedicated adversarial cursor-reuse tests are still required.
- D1 is approved by owner decision D-058. The D2 v1 guard returns HTTP 409 cursor_invalid with requires_full_sync=true for unknown, foreign-owner, wrong-entity and out-of-window cursor values. Valid v1 pagination remains unchanged. Signed opaque v2 cursors remain the solution to numeric-origin ambiguity. Device-local barrier/manifest work remains outside Backend under D-054.


## 16. Section E1 وG1 — Notification Outbox readiness and provider-neutral operations telemetry — 10 December 2026

- Section E1 / Phase08M audit complete: encrypted transactional outbox, HMAC idempotency, relay/retry/dead-letter and safe aggregate status confirmed. Retention/redaction, stale subscription policy, fan-out limits and kill-switch pause/cancel semantics remain WAITING_POLICY; external Mail/Push remains disabled.
- Section G1 static audit found the previous status command exposed outbox state but not queue depth, worker heartbeat or actual alerting.
- G1 implementation adds configured driver-reported queue sizes to `notifications:outbox-status --json` through Laravel's queue abstraction and tests mail/push/default aggregation plus redaction. The `reported_size` field follows each queue driver's size semantics; database queue size includes reserved rows.
- Exact code SHA `92aeb491b47e0b7dcd53f30b0e38691e7523374e`: Docker #787, Security #533, Authentication #409 and Pint #531 all SUCCESS; signed rollback/release evidence completed.
- Phase13A remains a provider-neutral design/measurement slice; worker heartbeat, queue latency, alert destinations/thresholds and Phase13B production operations are not accepted.


## 17. Section G2 — Worker heartbeat and queue-latency readiness — 10 December 2026

- Static audit report: `reports/PRELAUNCH-SECTION-G2-WORKER-HEARTBEAT-LATENCY-READINESS-2026-12-10.md`.
- Laravel 13.46 lifecycle events support provider-neutral worker and job-attempt instrumentation; the current worker launcher has no unique per-process identity.
- Heartbeat listeners must fail open and return `null` from `Looping`; graceful-stop events do not cover forced termination.
- The current status command reports driver-reported queue size only. Job attempt duration is measurable; enqueue-to-attempt age is not pure ready-queue wait when delays/retries apply.
- G2 runtime implementation remains WAITING_OWNER pending heartbeat cadence, worker-record retention/cleanup and stale classification. No runtime/schema change in the audit.
- Phase13A remains design/measurement only; Phase13B remains gated by Phase12 and owner/provider decisions.


## 18. Section D3 — deterministic retention-boundary and PostgreSQL compaction regression coverage — 13 December 2026

- The D3 retention-floor/device-checkpoint implementation is present on the current Backend line. This change adds tests, not a new sync contract or migration.
- Feature coverage freezes Laravel's millisecond clock and proves strict retention semantics: the tombstone survives at exactly 90 days and is eligible one millisecond later only when an active device has acknowledged its revision.
- PostgreSQL integration coverage verifies a real full snapshot includes the aged tombstone, an explicit device ACK reaches revision 7, and a subsequent pull safely compacts the tombstone and advances `minimum_retained_revision` to 7 under the restricted application role.
- The controller and both test clock helpers now use Carbon's epoch-millisecond value so the exact boundary can be tested deterministically. API payloads, route shapes, schema and retention constants are unchanged.
- The four gates were green on the parent baseline `7eacf567fd736046e2d8c60c3443e504dd928c0c`; CI for the new test commit is pending and must be recorded after completion.
- D3 is not declared fully closed: pending client-operation preservation, stale-device recovery and device lifecycle acceptance still require the approved D1 semantics. D1 remains draft/not approved; D2 and D4 contract-changing runtime work remain gated. D4's static audit is already complete.


## 19. D1 owner approval and D2 v1 cursor guard — 13 December 2026

- D1 was explicitly approved by the owner as the implementation baseline and the operational choices were recorded under D-058: opt-in v2, v1 valid-request compatibility, Sanctum/device identity, 90-day inactivity expiry for ACK-retention, tombstone/ACK rules and full-resync-before-upload.
- Bookmark incremental pages now validate a non-zero cursor against the authenticated owner and requested revision window.
- Playlist item pages validate that the cursor identifies the latest item-change row for the owner within the pinned revision window; playlist entity IDs are rejected.
- Invalid cursors return HTTP 409 with cursor_invalid and requires_full_sync=true; no successful empty page is returned.
- SQLite Feature and PostgreSQL Integration adversarial tests cover foreign-owner, unknown/high, wrong Playlist entity, out-of-window and valid initial cursors.
- Numeric v1 cursor ambiguity under coincidental valid-ID collision remains documented. A signed owner/domain/device/snapshot-bound v2 cursor is still needed; no claim is made that D2 has cryptographic provenance.
- Previous verified baseline 7c1f1b868a5122215e2ee9d9347d4b56a763a56b passed all four gates and included D3 regression coverage: 192 Feature / 2,120 assertions and 36 PostgreSQL / 628 assertions (two optional skips). CI for the D2 guard commit is pending.
- D4 remains separate; its static audit is complete and implementation waits on a stable bounded-snapshot mechanism. D-054 remains unchanged.

## 24. Phase12A — Section D4 bounded RecentlyWatched pull accepted — 14 December 2026

D4 is CI-accepted on backend main SHA `63de2a07e94c907905bb7e341884f6bca6170876`. Docker #816, Security #562, Authentication #438 and Pint #560 all passed on that exact SHA. Docker's trusted-main signing job also passed, producing signed SLSA provenance and SBOM attestations for the current and rollback images and a signed immutable release manifest.

The synthetic Neon-shaped PostgreSQL 18 rehearsal now accounts for all 27 current migration files: 19 pending migrations are applied to the unchanged 9-row legacy fixture; the historical orphan ledger row is preserved, resulting in 28 total migration rows and an idempotent second pass. Encrypted backup/restore, full-schema restore, PostgreSQL integration, S3Mock and isolated rollback also passed.

D4 completion does not close Phase12A overall. The next D5 device-wide barrier/manifest/delta acceptance belongs to the Flutter application's local stores and remains blocked by D-054. Firebase identity policy and 12B/12C source/target migration approvals also remain outstanding. No live database, production data, deployment, provider mutation or application repository access occurred.


## 25. Phase13 — real worker lifecycle checks and G4 profile validation accepted — 16 December 2026

- **Accepted code SHA:** `8173147ef5994ed6b2424f8bf48afc838d840bae`; Docker #861, Security #607, Authentication #483 and Pint #605 all SUCCESS on that exact SHA. Trusted-main signing also passed.
- Synthetic database queue tests now exercise Laravel's daemon worker lifecycle with `--stop-when-empty`. They verify a successful synthetic job, a terminal failed synthetic job, heartbeat counters, attempt telemetry and aggregate-only status output. No live sender or user payload is involved.
- Added `queue:capacity-profile:validate {path} --json`. It validates the G4 schema and owner-approved profile requirements, enforces the immutable safety boundary, rejects repository path traversal, and reports that no benchmark was started or authorized. Tests include a blank draft, incomplete approved profile, safety tampering and mix-total mismatch.
- CI evidence on this SHA: SQLite Feature 220/2,437 assertions; PostgreSQL 44/732 (two optional S3 skips); S3Mock 2/13; Authentication SQLite 27/231 and PostgreSQL 4/99. Trivy/Gitleaks passed; production image scan Clean.
- PostgreSQL 18 synthetic migration rehearsal, encrypted/full-schema backup/restore and isolated loopback rollback passed. Signed SLSA/SBOM for current and rollback images and the immutable release manifest were uploaded in release bundle artifact `16955195575`.
- **G4 disposition:** profile validation and static preparation are accepted; the actual capacity run is deferred until a disposable non-production Backend environment exists and the service has been started long enough to establish a measured baseline. Do not ask the owner to invent queue arrival rates, concurrency, SLOs or budget while no service environment exists. No load/benchmark run, provider, secret, production database, deployment or application-repository change occurred.


## 26. Phase16 — Flutter client integration and API contract reconciliation — 21 December 2026

- أعاد المالك فتح مستودع التطبيق للتكامل المباشر؛ D-054 superseded فيما يخص الوصول فقط، كما يسجل D-061. كلا المستودعين على main دون فروع.
- app main عند بداية المراجعة: 69129e97862af2bc1b6255d960acd300926079c3؛ CI #384 لم يكن قد اكتمل. Backend main: 763ce00f4c247afc7a5221a8e3e43e55a305a749 مع نجاح البوابات الأربع.
- manifest الحالي يحوي 42 route/method/auth records. مصدر التطبيق يتضمن email/password وGoogle وguest، والـBackend يملك المسارات المقابلة؛ توجد مقابلات UI ناقصة لـreset/verify/deep link وresend-email وsigned-in device management.
- mismatch كلمة المرور: واجهة Flutter تسمح بسبعة أحرف والخادم يفرض ثمانية. كما أن Hosted Ads/config/bootstrap/announcements routes غير موجودة ويجب ألا يطلبها التطبيق افتراضياً.
- Firebase legacy exchange غير موجود؛ لا تستبدل verifier Google به ولا تربط الحسابات بمجرد تطابق البريد. لا نقل أو حذف بيانات حتى قبول Phase12A/65C.
- لا اختيار مزود، أو staging، أو deploy، أو production DB، أو secrets. التفاصيل في PHASE-16-FLUTTER-CLIENT-INTEGRATION.md والتقرير.
- Phase16 IN_PROGRESS؛ نجاح mocks/CI لا يثبت live E2E أو جاهزية Production.


### Phase16 implementation checkpoint — 21 December 2026

App main commit `b738d43a2be11d8d380eb6c57abcc9a5ce3bf5c5` implements the client-side 16E device-session list and revoke operations against the existing owner-scoped Backend endpoints. It includes a localized account entry, explicit response-field mapping, no-store/owner-scoped requests, confirmation before revocation, and local session clearing when the current token is revoked. Repository and widget tests are included in the Android CI suite. App CI #390 is pending/running; this subphase remains CI-PENDING until all Android gates succeed.

The smoke and opt-in migration E2E tests were corrected to call the implemented `health` and `billing/plans` routes instead of unimplemented bootstrap/ads/active-message paths. This does not open Phase14/15 or add those endpoints.

Backend source main `a481b52b6ae5cc085d98889498bc42d52e7f7b89` has Docker #881, Security #627, Authentication #503 and Pint #625 all SUCCESS. No Backend runtime/schema change was needed for this client integration. Phase16 remains IN_PROGRESS pending Android CI, reset/verification deep links and email delivery, Google live E2E, multi-device sync E2E and a disposable non-production staging target.


### App-side 16E verification update — 21 December 2026

App main now contains device-session integration commits `b738d43`, test setup repair `27a5191`, and bounded widget-test pumping `32292eb`. CI #390 failed due to a SharedPreferences mock initialization order; #391 passed format/Analyze and 554 tests but timed out in the new widget test's unbounded `pumpAndSettle`. CI #392 validates the bounded-pump repair. 16E remains CI-PENDING until the full app Android and ARM64 APK gates succeed. Backend source and runtime are unchanged.


### Phase16 / App 66F verification update — 21 December 2026

App main `56cd9e73196258739a6b8a20d964e825e60adda1` passed Android CI #402 (33/33 steps). The app now uses the existing Recently Watched v2 device-bound snapshot/page/ACK contract; its cursor persists only after local snapshot application and server ACK. Pending rows replay after a full pull ACK, and tombstone timestamp ties follow the Laravel server-wins rule. The focused suite includes Recently Watched, Bookmark Sync, Wellness, Playlist and owner-transfer coverage.

The run passed 76 Flutter test files / 571 tests, 25 Android JVM contract cases, ARM64 release-flavor APK build, and size/ABI/signing audit. The APK was 45.04 MiB, package `com.m5ham3ds.raven23`, native ABI `arm64-v8a` only; OAuth signing SHA-1 matched. This accepts automated client/contract verification only; Phase16 remains IN_PROGRESS pending disposable Staging and physical-device E2E, live Google OAuth, mail delivery and Firebase exchange policy. No Backend runtime/API/schema/database changes were required.

## Phase16 16G1 checkpoint — 21 December 2026

The Flutter app's real HTTP E2E passed on `790dc28b922f109288e9797bbd109c597411ec0f` via [workflow #9](https://github.com/m5ham3ds/RAVEN23/actions/runs/50732531622), against Backend main `ffb20470cb02e03476ba5c5bbe06c979d530b575`. The CI run used a disposable PostgreSQL service and a local Laravel HTTP server, not a cloud staging environment. The test covers registration, device token replacement on re-login, authenticated profile, device list, Recently Watched v2 snapshot/ACK, cursor persistence and logout.

Per D-062, no separate Cloud Staging environment is required for this integration slice. 16G2 physical-phone verification remains open because it requires the published API endpoint to run the compatible Backend version. No Render deployment or production DB operation is included.


### Phase16 16G1 expanded HTTP verification — 21 December 2026

App main `cbc4e689f1c6b201241bc2639d21456956551faf` passed [Laravel HTTP Integration #14](https://github.com/m5ham3ds/RAVEN23/actions/runs/50830822360) against Backend main `484479641e382fe17a368ba82c58fa525a7317ba`. Both real HTTP tests passed using a per-run PostgreSQL service and a local Laravel server. Evidence now includes guest upgrade with old-token rejection, a secondary Sanctum device session revoked without affecting the primary session, then revoke-all invalidating the primary token. No Backend runtime changes, cloud staging or production resources were involved. 16G2 physical-phone verification remains open.

## Website link integration — 25 December 2026

Implement the static RAVEN23W site and narrow public TMDB metadata read routes. Keep API credentials server-side, limit CORS to the exact Pages origin, preserve public-list revocation semantics, and require an independently verified signing SHA-256 before publishing Android App Links association data. This slice must not create paid resources.


## Cross-device account state — 25 December 2026

- Existing bookmark, recently-watched/playback progress, custom playlist and wellness/Viewing Insights sync engines are already present; the current APK build was disabling them through `RAVEN23_AUTH_ONLY=true`. App source now changes that flag to false and schedules a sync after interactive authentication.
- A backend account-state snapshot contract is being added for search history, manga progress and portable app preferences. Clients must use its optimistic revisions and merge conflicts; never replace a newer server snapshot with a stale device copy.
- Device-local credentials, source IDs, imported files and storage paths remain outside the cloud sync contract.


## Phase 17 — Public bilingual media search API

Add a provider-neutral, read-only Laravel endpoint for the RAVEN23W public website. Search TMDB in English and Arabic, merge movie/TV records, filter suggestions so at least one normalized query token occurs in the localized or original title, normalize Arabic spelling forms, and offer bounded typo correction using cached TMDB title vocabulary. Project only public title-card fields, keep TMDB credentials server-side, validate inputs, throttle requests and reuse the existing TMDB cache. No new database schema, paid service, account data or app runtime change. Backend CI passed on main SHA `649cc48ffd5b6cf287c83908fad989ecc66a36c1` (Docker #51711927119, Authentication #51711927130, Pint #51711927116, Security #51711927122). Remaining acceptance requires exact-origin CORS verification, a separately authorized Render deployment and website browser/device checks.


## Phase 17 deployment boundary — CORS and production release

Before the public website can call the new endpoint from a browser, the existing Render runtime must explicitly allow the exact origin `https://raven23w.github.io` via `CORS_ALLOWED_ORIGINS`. Do not use `*`. The existing `TMDB_API_KEY` remains in Laravel runtime configuration and must never be added to the website. No environment variable, Render deployment, production database or secret is modified by this phase without explicit owner approval.


## Phase 17 live-search rate-limit remediation — 25 December 2026

Render request logs confirmed a burst problem rather than missing TMDB configuration/CORS: 100 requests were observed in one minute, 99 HTTP 429 and one HTTP 200. The public route budget is now 60/minute; the browser uses 650ms debounce, 1.3s minimum spacing, a 2-minute/30-entry query cache, Arabic IME composition handling and localized Retry-After feedback. Backend main SHA `27fb64fdcb3a33a47bc39f8f6e66d20b7ed155fc` passed Docker #51723394414, Authentication #51723394468, Pint #51723394380 and Security #51723394356; Render deploy `dep-dcmut9lckfvc7389hr20` is LIVE. Exact Pages CORS origin was observed in response headers. A fresh user search request after the latest deployment remains the final live-acceptance check.


## Phase 18 — Server-rendered social share previews — 25 December 2026

Replace JavaScript-only dynamic metadata for newly generated media-share URLs with initial HTML from Laravel. Support movie, series, season and episode URLs, emit Open Graph/Twitter fields and TMDB artwork, and keep the visible web fallback on the official Pages media route so Android App Links still work. Update the official site root preview to a JPEG Open Graph asset. A Render-hosted preview URL is the no-new-cost option while the project has no custom domain; the hostname remains visible until a project-owned domain is configured. Automated tests and real WhatsApp acceptance are required.


## Phase19 — Unified RAVEN23 identity and ADMIN authentication

The main RAVEN23 `users` identity is canonical for email/password and verified Google identity across the product. ADMIN authorization is a separate `admin_memberships` grant, protected by mandatory TOTP and a distinct revocable admin-session store; an ordinary Sanctum token never authorizes an admin request. The first owner is assigned by a one-time guarded server CLI command after deployment/migration. See `PHASE-19-UNIFIED-USER-IDENTITY-AND-ADMIN-AUTH.md`. Production migration, deploy, owner bootstrap and Android Google OAuth signing registration remain external gates.
