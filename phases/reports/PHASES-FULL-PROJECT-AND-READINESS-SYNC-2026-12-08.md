# التقرير الشامل لمزامنة RAVEN23 Backend وتقييم الجاهزية — 8 ديسمبر 2026

- **المستودع:** `m5ham3ds/RAVEN23-BACKEND`
- **الفرع الوحيد:** `main`
- **رأس المصدر الذي تمت مراجعته:** `3511b279a1f39a3adc4901e018fae5c819f8172d`
- **آخر التزام لعقد التطبيق/API والـschema المعروف:** `00f809bbad92c6a0709e159802cd8db0bd0c05b5`؛ لا توجد بعده تغييرات وظيفية في المسارات أو migrations وفق مقارنة ملفات المصدر.
- **النطاق:** Backend فقط، وفق D-054. لا يتضمن هذا التقرير فحص مستودع تطبيق Android أو تشغيله.

## 1. النتيجة التنفيذية

المشروع لم يعد Laravel scaffold أو API تجريبياً. هو Backend فعلي مبني على Laravel 13 / PHP 8.4، مع Sanctum للمصادقة، PostgreSQL، مزامنة بيانات المستخدم، قوائم ومشاركة عامة/خاصة، مخزن ملفات خاص، queue/outbox، سجل استحقاقات ومحفظة داخلي، صورة Docker محمولة واختبارات SQLite وPostgreSQL.

لكن **لا يصح وصفه الآن بأنه جاهز للإطلاق العام أو للاستخدام الشخصي اليومي عبر خدمة مستضافة مؤكدة**. جاهزية المصدر والاختبارات قوية، أما التشغيل الفعلي فيظل مقيداً بقاعدة الإنتاج ومخططها، ومزود تخزين دائم ومتوافق، وتسليم البريد، وإثبات Google OAuth على جهاز حقيقي، والنشر والنسخ الاحتياطي والاستعادة. كما أن بعض واجهات المنتج المطلوبة لم تُنفذ بعد.

**التوصيف الدقيق:** Backend متقدم ومختبر آلياً، صالح لاستمرار التطوير والتجربة المحلية/المعزولة، لكنه غير مقبول بعد كخدمة إنتاجية موثوقة أو كخلفية تشغيل يومي معتمدة.

## 2. مزامنة المستودع ونتائج CI

### رأس المستودع والفروع

- `main` عند `3511b279a1f39a3adc4901e018fae5c819f8172d`، برسالة `docs(phase12a): refresh app owner-rekey and Firebase exchange audit` بتاريخ 6 ديسمبر 2026.
- GitHub يعيد فرعاً واحداً فقط: `main`؛ ولا توجد Pull Requests مفتوحة.
- حماية الفرع ما زالت `protected=false`؛ إعداد branch protection وrequired checks مؤجل يدوياً بقرار المالك في Phase10B.
- شجرة Git recursive أعادت `truncated=false`.

### بوابات CI الأربع على الالتزام نفسه

| البوابة | التشغيل | النتيجة |
|---|---:|---|
| Docker / Build and test portable Laravel runtime | [#745](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/47600039681) | SUCCESS — بناء الصورة، SQLite/PostgreSQL tests، S3Mock، أدوار DB، runtime، restore وrollback |
| Security Scans | [#491](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/47600039690) | SUCCESS |
| Authentication Regression | [#367](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/47600039639) | SUCCESS |
| Pint Format | [#489](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/47600039636) | SUCCESS |

تفاصيل Docker #745 من سجل الوظيفة:
- SQLite Feature: **181 اختباراً ناجحاً / 2,017 assertion**.
- PostgreSQL Integration: **34 اختباراً ناجحاً / 605 assertions**، مع تخطي اختبارين خاصين بـS3 في مجموعة PostgreSQL فقط.
- S3Mock منفصل: **اختباران ناجحان / 15 assertion**.
- تحقق PostgreSQL من فصل دور migration عن دور التطبيق، وأن دور التطبيق غير إداري ومقيد بعمليات CRUD والـsequences المطلوبة.
- تمرين PostgreSQL 18 بشكل مخطط Neon القديم نجح على بيانات اصطناعية: تطبيق 17 migration معلقة، والحفاظ على سجل migration تاريخي إضافي، والاحتفاظ ببيانات الحساب/الجلسة/الطابور الاصطناعية.
- النسخة الاحتياطية الاصطناعية المشفرة استُعيدت إلى قاعدة مؤقتة مستقلة، وطابقت بياناتها وقيودها وفهارسها.
- full-schema restore طابق migration ledger وتعريفات الجداول والفهارس والقيود وحالة sequences وعدادات الصفوف وبصمات المحتوى المجمعة.
- صورة FrankenPHP/Caddy اجتازت فحوص non-root وliveness/readiness ورفض تنفيذ ملفات PHP المرفوعة.
- اختبار rollback المعزول سجل HTTP 200 للنسخة الحالية، ثم 502 بعد إيقافها، ثم HTTP 200 بعد التحويل إلى النسخة السابقة. وظيفة توقيع release evidence نجحت أيضاً.

**حد الإثبات:** كل اختبارات قواعد البيانات والملفات والنسخ والاستعادة في هذا التشغيل كانت داخل بيئات CI مؤقتة وببيانات اصطناعية. لا تعادل فحصاً أو استعادة لقاعدة الإنتاج أو ملفات مستخدمين حقيقية، ولا تعني أن الصورة نُشرت إلى سجل OCI أو خادم إنتاج.

## 3. جرد الشجرة الفعلي

الأرقام التالية من Git tree عند `3511b279a1f39a3adc4901e018fae5c819f8172d` قبل إضافة هذا التقرير:

| العنصر | العدد |
|---|---:|
| Git blobs / الملفات المتتبعة | 292 |
| مجلدات Git في كل المستويات | 55 |
| ملفات `phases/` | 103 |
| تقارير `phases/reports/` | 60 |
| GitHub Actions workflows | 6 |
| Database migrations | 25 |
| اختبارات Feature | 26 |
| اختبارات Integration | 15 |
| Fixtures | 5 |
| ملفات PHP تحت app | 54 |
| ملفات PHP تحت config | 13 |
| مسارات API في manifest | 41 |

إضافة تقرير المزامنة هذا ترفع الإجمالي إلى **293 ملفاً متتبعاً، و104 ملفات تحت phases، و61 تقريراً**؛ ولا تغير أعداد migrations/workflows/tests لأنها إضافة توثيقية فقط.

## 4. الحالة الموحدة للمراحل

| المرحلة | الحكم الحالي | ما تحقق وما بقي |
|---|---|---|
| 00 — baseline inventory | COMPLETE | جرد المصدر والعقود وخط الأساس محفوظ. |
| 01 — Laravel project | COMPLETE | Laravel 13، Composer lock، مشروع قابل لإعادة البناء. |
| 02 — portable runtime | COMPLETE | OCI/Docker، FrankenPHP/Caddy، non-root، liveness/readiness وفحوص ملفات PHP العامة. |
| 03 — security foundation | COMPLETE على مستوى الكود وCI | rate limits، TLS guard، redacted logs، Gitleaks/Trivy، أدوار DB مقيدة؛ المراقبة التشغيلية الحية لاحقاً. |
| 04 — auth/accounts/devices | PARTIAL | Email/password/guest/Google verifier والجلسات والأجهزة منفذة آلياً؛ Google Android الحقيقي وإرسال البريد لم يجتازا staging حقيقياً. |
| 05 — user data foundation | COMPLETE | profile/preferences/devices/data export والأساس العلائقي واختبارات SQLite/PostgreSQL. |
| 06 — library/history/playlists | COMPLETE | bookmarks، recently watched، playlist sync والعمليات المتكررة الآمنة والتعارضات، ثم public/private sharing وshare code. استيراد القوائم الخارجية غير منفذ. |
| 07 — cross-device sync/offline | COMPLETE وفق أدلة الإغلاق | revisions/tombstones/cursors وreplay؛ PostgreSQL multi-worker/multi-device tests وdaily aggregates. لا يعني ذلك قبول كل حالات نقل ملكية الجهاز القديمة. |
| 08 — storage/notifications/jobs | IN_PROGRESS | private media وoutbox وqueue worker وretry/dead-letter وPush subscription registry موجودة؛ S3/mail/Push الخارجي وسياسة الاحتفاظ/التكلفة لم تعتمد. |
| 09 — subscriptions/entitlements | IN_PROGRESS؛ 09A–09F مكتملة برمجياً وCI | entitlement reads، append-only subscription ledger/projection، expiry flow، wallet read/internal ledger؛ الخطط والأسعار والدفع/top-up/webhooks غير مفعلة. |
| 10 — quality/release engineering | IN_PROGRESS؛ 10A و10C–10G مكتملة تقنياً | image provenance/SBOM/release manifest وrollback rehearsal؛ 10B لحماية main مؤجلة بقرار المالك. |
| 11 — portable infrastructure/deployment | PAUSED / DEFERRED_BY_OWNER | portability baseline وStage1/2 وOpenTofu guardrails و11B1 trust design؛ لا provider adapters مكتملة ولا provisioning/registry push/deploy، و11B2 و11D–11F محجوبة. |
| 12 — data mapping/migration | IN_PROGRESS في 12A | Backend private-media synthetic migration/integrity وNeon-shaped rehearsal ومشاركة القوائم مقبولة. 12A الكلية تبقى مفتوحة بسبب device/guest/local owner merge وFirebase identity exchange وimport contract. 12B real source/target rehearsal و12C cutover مؤجلتان. |
| 13 — operations/resilience | IN_PROGRESS في 13A فقط | runbooks وSLI/SLO/RPO/RTO/DR design baseline مراجع؛ dashboards/alerts/backups/restore drills الفعلية و13B تنتظر Phase12 والقرارات. |
| 14 — runtime configuration/bootstrap | PROPOSED / ENTRY BLOCKED | لا يوجد `GET /api/v1/config/bootstrap` أو runtime config store أو operator publication workflow معتمد. |
| 15 — announcements/private message reads | PROPOSED / ENTRY BLOCKED | لا يوجد `GET /api/v1/messages/active` أو `GET /api/v1/push/messages/{id}` أو announcement catalog؛ عقد المصدر والنشر والخصوصية لم يعتمد. |

التأجيل بسبب مزود خدمة لا يحول المرحلة إلى COMPLETE، ولا يوقف الأعمال الداخلية المستقلة التي يمكن اختبارها دون خدمة خارجية.

## 5. ما يستطيع Backend فعله الآن

### الحسابات والمصادقة والجلسات

- إنشاء حساب بريد/كلمة مرور وتسجيل الدخول به.
- إنشاء حساب ضيف خادمي وإصدار Sanctum token.
- التحقق من Google ID token خادمياً ثم إصدار جلسة؛ لكن اختبار claims المزيفة لا يثبت إعداد OAuth الحقيقي على Android.
- تسجيل الخروج وإلغاء الجلسة، واستبدال رمز التثبيت عند إعادة تسجيل الدخول من الجهاز نفسه.
- تخزين device ID/name/platform وعرض الأجهزة المسجلة وإلغاء جلسة جهاز واحد أو جميع الجلسات.
- قراءة وتحديث profile وusername وpreferences، تغيير البريد/كلمة المرور، تصدير بيانات الحساب، وحذف الحساب وفق حماية رصيد المحفظة.
- دمج guest account مع التسجيل/Google ضمن سياسة Backend الحالية، مع إبقاء حالات Firebase legacy منفصلة وغير معتمدة.

**ما لا يستطيع فعله بعد:** لا يوجد `POST /api/v1/auth/firebase/exchange` ولا mapping موثوق لـFirebase UID؛ لا auto-link آمن عبر البريد. كما أن إرسال verification/reset email معطل حتى اعتماد بريد وإعداد عنوان الإجراء، ولذلك مسارات طلب/استعادة كلمة المرور لا تمثل تدفقاً يومياً مكتملاً الآن.

### البيانات والمزامنة

- مزامنة مفضلة الأفلام والمسلسلات وإضافة/حذف العناصر مع revisions وidempotency.
- مزامنة سجل مشاهدة الأفلام والحلقات والتقدم الزمني مع tombstones وserver revisions وclock-skew guards.
- مزامنة قوائم المستخدم وعناصرها عبر عمليات مسجلة قابلة لإعادة التشغيل، مع version conflicts وpagination ثابتة.
- تغيير القائمة بين private/public وإصدار share code ثابت، وقراءة القوائم العامة فقط دون كشف هوية المالك.
- مزامنة تفضيلات الحساب.
- مزامنة جلسات Wellness/المشاهدة والملخصات اليومية مع owner scoping وcursors موقعة وreplay/conflict handling.
- تصدير بيانات الحساب التي يحتفظ بها الخادم بصيغة versioned export، مع استبعاد credentials/tokens.

### ملفات المستخدم

- حفظ metadata للصور الرمزية والمرفقات في PostgreSQL، مع مفاتيح object server-generated وحساب SHA-256 والحجم.
- أنواع الرفع محدودة: avatar صور JPG/PNG/WebP حتى 5MiB، والمرفقات PDF/TXT حتى 10MiB.
- تنزيل الملف والتحقق من ملكية الحساب؛ وروابط مؤقتة موقعة بمدة افتراضية 5 دقائق (حتى 15 دقيقة).
- حذف metadata وجدولة حذف object بعد commit، مع journal لأحداث الرفع/الحذف.
- بناء manifest اصطناعي ونقل objects بين adapters مع التحقق من SHA-256 والحجم وread-back، دون حذف المصدر.

**الحد الحالي المهم:** التخزين الخاص الافتراضي ما زال local disk. واجهة التخزين الحالية تقرأ/تكتب محتوى الملف كسلسلة كاملة؛ مسار التنزيل يحمّل الملف كاملاً في ذاكرة Laravel. كما أن استراتيجية `visibility=private` عبر Flysystem S3 ACL لا تتوافق كما هي مع R2 الذي لا يدعم ACL/GetObjectAcl. يلزم إصلاح adapter/خصوصية الملفات وإضافة streaming أو تسليم آمن قصير العمر قبل الاعتماد على object provider أو التوسع.

### الإشعارات والمهام

- outbox مشفر في قاعدة البيانات، مفاتيح idempotency، after-commit dispatch، retry/backoff، tracking للفشل وdead-letter status.
- queue worker مستقل قابل لإعادة التشغيل، مع فحوص تمنع إعدادات تشغيل غير آمنة.
- تخزين تسجيل FCM token أو OneSignal subscription مشفر ومربوط بمالك الحساب.

**لكن:** تسجيل token ليس تسليم إشعار. Push transport الافتراضي Disabled ولا يوجد sender أو إثبات delivery. البريد الخارجي غير مفعّل.

### الاشتراكات والمحفظة

- حساب استحقاق المستخدم على الخادم وقراءة حالة `ad_free`.
- سجل أحداث اشتراك append-only مع projection ومعالجة انتهاء.
- قراءة رصيد المحفظة والمعاملات، وسجل داخلي للـcredit/debit مع idempotency.
- منع حذف حساب لديه رصيد موجب ما لم يقر المستخدم صراحةً بفقده.

**لكن:** لا توجد باقات فعالة أو أسعار أو شراء أو top-up أو payment provider أو webhook. الكتالوج يعيد `purchases_enabled=false` و`plans=[]`.

### تشغيل الخدمة والفحوص

- health وreadiness منفصلان؛ liveness لا يحتاج DB، وreadiness يفحص DB والمخطط.
- Docker image مبنية بـFrankenPHP/Caddy وتعمل non-root.
- فحوص الأسرار والتبعيات والصورة، اختبارات PostgreSQL، signed release evidence، وrollback loopback معزول.

هذا يصف ما يثبته المصدر وCI، وليس ما إذا كانت النسخة الحالية منشورة ومهيأة فعلياً لخدمة مستخدمين.

## 6. أهم ما يمنع الاستخدام اليومي والإطلاق

1. **لا توجد موافقة/إثبات تشغيل للإصدار الحالي على خدمة حية.** آخر فحص موثق لخدمة Render ذكر أن Auto-Deploy متوقف والخدمة Free؛ لم يثبت نشر SHA `3511b279a1f39a3adc4901e018fae5c819f8172d`. لا أعتبر نجاح Docker CI بمثابة Deploy.
2. **مخطط Neon يحتاج HOLD قبل أي migration.** آخر فحص metadata/catalog للقراءة فقط بتاريخ 3 ديسمبر وجد 25 migration في Git مقابل 9 سجلات في ledger آنذاك: 17 migration حالية غير مسجلة وسجل تاريخي زائد واحد. تمرين PostgreSQL 18 الاصطناعي يثبت أن سيناريو مماثلاً يمكن ترحيله في CI، لكنه لا يثبت حالة بيانات Neon الحقيقية. يلزم تأكيد هوية قاعدة الوجهة، backup مشفر حقيقي واستعادة معزولة ومقارنة صفوف/قيود/sequence قبل أي migration، وبموافقة منفصلة.
3. **تخزين الملفات غير جاهز للإنتاج متعدد المزودات:** local private disk هو default، وR2 ACL mismatch وbuffering في الرفع والتنزيل لم يعالجا بعد.
4. **البريد وPush غير عاملين كتسليم خارجي:** لا verification/reset email delivery ولا FCM/OneSignal sender.
5. **واجهات يطلبها المنتج غير موجودة:** Bootstrap، ads catalog/events، announcements/message read، playlist import.
6. **المدفوعات غير موجودة كمنتج فعال:** wallet read/internal ledger لا يعني checkout أو شراء أو top-up.
7. **Firebase legacy exchange غير منفذ:** تصميمه فقط، ويحتاج قرار هوية/ربط/disabled-revoked-user policy واختبارات؛ لا تستخدم Google verifier له.
8. **حوكمة الإصدار:** main غير محمي، و10B مؤجلة. لا توجد OCI registry publication أو cloud deployment identity/flow مقبول.
9. **التعافي الفعلي غير مثبت:** backup/restore نجح على قواعد CI الاصطناعية فقط؛ لا RPO/RTO مقاس أو backup schedule/monitoring/alerts حقيقية.
10. **السعة غير مثبتة:** لا اختبار load على staging معزولة ولا قياسات P95/throughput تثبت سعة 1,000 مستخدم متزامن.

## 7. هل هو جاهز للاستخدام الشخصي؟

| نوع الاستخدام | الحكم |
|---|---|
| تطوير Backend محلياً وتشغيل Feature tests | **نعم**؛ هذا هو الاستخدام الأكثر جاهزية حالياً. |
| تجربة API على SQLite/PostgreSQL مؤقتة وبيانات اصطناعية | **نعم**؛ مع الالتزام بعدم توجيه الاختبارات إلى قاعدة إنتاج. |
| تشغيل يومي شخصي على خادم حي وربط بياناتك الحقيقية به | **ليس جاهزاً للاعتماد بعد**؛ لم يثبت نشر SHA الحالي، ومخاطر قاعدة البيانات والتخزين والبريد لا تزال مفتوحة. |
| إطلاق عام لمستخدمين متعددين | **لا**؛ يتطلب إغلاق بوابات التشغيل والأمن والاستعادة والسعة والتكاملات المطلوبة. |

وبما أن هذا التدقيق محصور في Backend بموجب D-054، فلم أفحص مستودع Android أو جهازاً أو اتصالاً من التطبيق إلى هذا الخادم في هذه المزامنة. لذلك لا أدّعي أن التكامل الطرفي الكامل بين آخر نسخة تطبيق وBackend قد اجتاز الاختبار. المقصود بعبارة «يعمل الآن» في هذا التقرير هو قدرات Backend المثبتة في المصدر والاختبارات.

## 8. القرارات النافذة وحدود المزامنة

- D-054: Backend فقط؛ لا قراءة أو تعديل لمستودع التطبيق حتى إعادة فتحه صراحة.
- main فقط؛ لا فروع إضافية.
- D-050/D-051: لا اختيار hosting/database/storage/mail/Push/payment/registry/secrets/monitoring/DNS/region/cost قبل إكمال خطة التطوير المحايدة.
- D-056: Render + Neon + Cloudflare R2 مرشح اقتصادي للتقييم، لا دليل جاهزية أو نشر.
- D-057: استبدال أي مزود منفرداً أو جميعها دون إعادة كتابة Domain/API.
- لا production database write، ولا migration، ولا deploy، ولا تغيير secret أو DNS أو resource أثناء هذه المزامنة.

## 9. الخطوة التقنية التالية المقترحة داخل Backend

الأكثر إلحاحاً هو إكمال مسار **private media portability**: عقد storage يسمح بالـstreaming، واستراتيجية خصوصية لا تعتمد على ACL غير المدعوم في R2، واختبارات تمنع التحول إلى public objects وتثبت owner-scope وchecksum وexpiry. بعدها تستمر الأعمال المحايدة للمزود، وتظل مراحل النشر والـprovider decisions والموافقات منفصلة.

## 10. المراجع الأساسية داخل المستودع

- `phases/STATUS.md` و`phases/MASTER_PLAN.md`
- `phases/FEATURE_MATRIX.md` و`phases/API_CONTRACT_INVENTORY.md`
- `phases/DATABASE_AND_DATA_INVENTORY.md` و`phases/WORKFLOW_INVENTORY.md`
- `phases/PROVIDER-PORTABILITY-AND-INDEPENDENT-SWAP-PLAN.md`
- `phases/reports/NEON-PRODUCTION-BRANCH-AND-SCHEMA-READINESS-2026-12-03.md`
- `phases/reports/PROVIDER-STACK-REVIEW-RENDER-NEON-R2-2026-12-02.md`
- `phases/reports/PHASE-12A-PRIVATE-MEDIA-SYNTHETIC-ACCEPTANCE-2026-11-29.md`
- `phases/reports/PHASE-13A-DESIGN-BASELINE-CLOSEOUT-2026-11-28.md`
- `phases/DECISIONS.md` (D-050 إلى D-057)

---

هذا التقرير يحدّث الفهرسة والحالة بناءً على Git/CI/source الموجودين؛ لا يعلن إغلاق مرحلة لم تستوف معاييرها ولا يحوّل اختبار CI الاصطناعي إلى إثبات إنتاجي.
