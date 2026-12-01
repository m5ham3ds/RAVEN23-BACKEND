# تقرير تدقيق قابلية النقل — Stage 1

**التاريخ:** 1 ديسمبر 2026  
**المستودع:** \`m5ham3ds/RAVEN23-BACKEND\` فقط  
**الفرع:** \`main\` فقط  
**الشجرة المدققة:** \`f836452cb52d54f7ea1f058519c5c1c4a26afc3d\`  
**النتيجة:** <badge>PASS</badge> — مع بقايا إعدادات اختيارية وخطوات تشغيل يجب إغلاقها قبل أي تفعيل سحابي.

## 1. النطاق والمنهج

تمت مراجعة ملفات التطبيق الـ54 في شجرة \`app/\`، وموفري الخدمات والعقود، وملفات \`bootstrap/\` و\`config/\`، و\`.env.example\` و\`composer.json\` وDockerfile وملفات entrypoint/queue worker، وملفات CI ذات الصلة، واختبارات التخزين والإشعارات وقاعدة البيانات، وعقود OpenTofu وحواجزه.

لم تتم قراءة قيم أسرار أو إعدادات سرية من مزود تشغيل. ولم يتم الاتصال بـAWS أو إنشاء موارد أو تعديل خدمة Render. البحث شمل Backend فقط؛ لم يتم فتح أو فحص مستودع التطبيق الأساسي.

## 2. نتيجة التدقيق حسب الطبقة

| الطبقة | ما وجدناه | نتيجة النقل |
|---|---|---|
| Domain/API | لا توجد استدعاءات AWS SDK أو Render/Neon في خدمات المجال أو واجهات API التي تمت مراجعتها. التخزين والإشعارات يمران عبر Contracts وLaravel abstractions. | PASS |
| Runtime/Image | Dockerfile يبني OCI image مثبتة digest، FrankenPHP/Caddy، مستخدم غير root، وبيئة HTTP/port عامة؛ لا Render/Neon startup logic. | PASS |
| Health | API health response ثابت؛ لا يعرض hostname أو Render/Neon instance identity. | PASS |
| Database | PostgreSQL قياسي عبر DB_URL أو DB_HOST/DB_PORT؛ TLS guard لقاعدة بعيدة في production. لا اسم Neon في اتصال Laravel. | PASS |
| Migration identity | عقد التشغيل يفصل DB_URL للتطبيق عن DB_MIGRATION_URL لمهمة الترحيل. Laravel config يقرأ DB_URL في العملية الحالية؛ مهمة الترحيل يجب أن تمرر قيمة DB_MIGRATION_URL إلى DB_URL داخل بيئة المهمة المنفصلة فقط. اختبارات CI تستخدم DB_URL بدور migrator ثم بدور app، كل على حدة. | PASS على نمط الفصل في CI؛ إجراء release الفعلي ما زال مطلوباً قبل staging |
| Private storage | PrivateObjectStorage وFilesystemPrivateObjectStorage؛ AppServiceProvider يربط الواجهة بالقرص المحدد عبر RAVEN23_PRIVATE_STORAGE_DISK، والافتراضي private_media محلي. | PASS |
| Object adapter | RAVEN23_OBJECT_STORAGE_* هي الأولوية، مع AWS_* fallback للتوافق القديم. Flysystem S3 adapter موجود، واختبارات S3Mock تستخدم البيئة المحايدة. | PASS مع إزالة الاعتماد على المفاتيح الثابتة قبل التفعيل |
| Queue/Cache | الافتراضي database في بيئة التشغيل وLaravel abstractions. توجد تهيئات اختيارية SQS وDynamoDB/Redis. | PASS في baseline؛ المسارات الاختيارية لا تُفعّل حالياً |
| Mail/Push | Mail default هو log في بيئة المثال، بريد المصادقة معطل؛ Push مربوط بـDisabledPushNotificationTransport وRAVEN23_PUSH_ENABLED=false وprovider=none. توجد عقود وfakes دون إرسال خارجي. | PASS في baseline؛ مزودات حقيقية مؤجلة |
| IaC/State | infra/opentofu لا يعرّف provider/resource/module/backend/cloud أو required_providers؛ state/plan/credentials غير موجودة في الشجرة. الحارس يرفض هذه الإضافات وapply. | PASS |
| CI/Delivery | workflows الحالية للتحقق والاختبار والأمن والأدلة؛ لا workflow نشر إلى Render أو AWS. image digest/SBOM/provenance والتراجع تُختبر دون registry push أو deploy. | PASS |

## 3. بقايا محددة يجب عدم إخفائها

1. توجد أسماء AWS مباشرة داخل تهيئة Laravel الاختيارية فقط: queue SQS وcache DynamoDB وmailer SES تستخدم AWS_ACCESS_KEY_ID/AWS_SECRET_ACCESS_KEY/AWS_DEFAULT_REGION؛ وتهيئة S3 تحتفظ بـAWS_* كـfallback خلف RAVEN23_OBJECT_STORAGE_*. لا يوجد ما يثبت تفعيل هذه الخدمات في بيئة التشغيل. لا يجوز تفعيلها للتجربة مع مفاتيح دائمة؛ يجب استخدام AWS workload identity/credential provider قصير العمر عند اعتماد AWS، أو إبقاء database queue/cache وmail disabled.
2. \`DB_MIGRATION_URL\` غير مقروء مباشرة في \`config/database.php\`؛ هذا مقصود في نمط فصل العملية: مشغل release يجب أن يضعه في \`DB_URL\` لعملية Artisan المعزولة فقط، ولا يمرره إلى web أو queue. CI يثبت فصل أدوار PostgreSQL لكنه ليس بديلاً عن إنشاء إجراء migration release عند الانتقال إلى staging.
3. \`Render\` و\`Neon\` يظهران في التاريخ والتوثيق وبعض تعليقات التوافق فقط؛ لا توجد وظيفة startup أو Domain مرتبطة بهما. Render Auto-Deploy متوقف، والخدمة القديمة لا تزال عاملة ولا ينبغي إيقافها قبل cutover معتمد.

هذه نقاط متابعة في Stage4/5 أو في قرارات الخدمات المستقلة، ولا تنقض حدود Domain/API المحايدة التي تم تدقيقها.

## 4. خريطة أدلة الاختبار الموجودة

- \`tests/Feature/PrivateObjectStorageTest.php\`: اختبار local private disk للربط، put/get/exists/delete/list، وصحة object keys.
- \`tests/Integration/S3PrivateObjectStorageTest.php\`: اختبار S3-compatible على S3Mock للـCRUD والخصوصية والقائمة، ثم نسخ/قراءة ملف اصطناعي والتحقق من سلامة manifest.
- \`tests/Feature/QueuedNotificationsTest.php\` و\`PushSubscriptionTest.php\`: database queue، array mailer، push transport fakes، outbox encryption/idempotency/retry/disable switches، دون مزود إرسال خارجي.
- \`tests/Feature/DatabaseMigrationRehearsalTest.php\` وDocker/Auth workflows: تطبيق migrations على snapshots اختبار، وأدوار PostgreSQL منفصلة للتطبيق والترحيل.
- \`infra/opentofu/tests/test-guardrail-provider-neutral.sh\`: رفض provider/resource/data/module/backend/cloud/lock/state/plan/tfvars/apply قبل الموافقة.
- Docker workflow: image غير root، smoke/readiness، restore، rollback rehearsal، SHA-bound provenance وSBOM وتوقيعات؛ لا deploy أو registry push.
- التزام التدقيق الذي نُفذت عليه البوابات: Docker #723 (31/31 + signing/evidence 17/17)، Authentication #345، Security #469، Pint #467 — جميعها SUCCESS.

## 5. قرار Stage 1

**PASS.** لا حاجة إلى إعادة كتابة Domain أو API أو تغيير قاعدة البيانات لتحقيق portability. الحدود الحالية مناسبة: OCI، PostgreSQL قياسي، private storage contract، Laravel queue/cache/mail، وOpenTofu provider-neutral.

يشترط قبل تفعيل AWS: إثبات حساب Free Plan والمنطقة والخدمات وIAM/OIDC في Stage3؛ عدم استخدام مفاتيح طويلة العمر؛ وكتابة/اختبار أمر migration المنفصل الذي يمرر DB_MIGRATION_URL إلى DB_URL للعملية وحدها.

## 6. التالي

Stage 2 — تثبيت وقبول portable adapter test harness على CI؛ بعدها Stage 3 — فحص أهلية حساب AWS Free Plan والمنطقة والصلاحيات بقيادة المالك، دون إنشاء موارد. نجاح Stage 1 أو 2 لا يعني نشر AWS أو قبول الإنتاج.
