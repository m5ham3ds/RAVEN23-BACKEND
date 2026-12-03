# خطة الاستقلال عن مزودي الخدمات — AWS Free Plan كأول هدف اختبار مؤقت

**التاريخ:** 1 ديسمبر 2026  
**المستودع:** m5ham3ds/RAVEN23-BACKEND فقط — **الفرع:** main فقط  
**الحالة الحالية (3 ديسمبر 2026):** سجل تاريخي لخطة D-055. D-056/D-057 حددا Render + Neon + Cloudflare R2 مرشحاً اقتصادياً حالياً مع إلزام الاستبدال المستقل؛ لذلك AWS-first Stage3–Stage9 متوقفة وليست الخطوة التالية النشطة. أدلة Stage0–Stage2 المحايدة تبقى قابلة لإعادة الاستخدام. لا تبدأ أي خطوة AWS لاحقة دون إعادة تحديد النطاق وموافقة منفصلة.  
**القرار الأصلي:** D-055. المرجع: Phase11 وعقود infra/opentofu/contracts وPhase12 وPhase13.

## 1. القرار والنتيجة المطلوبة

يبقى RAVEN23 Backend مستقلاً معمارياً عن كل مزود. AWS Free Plan هو أول بيئة اختبار وStaging مؤقتة فقط، وليس اختيار إنتاج دائم أو قيداً على Laravel أو API أو البيانات. يجب إثبات إمكانية الخروج إلى PostgreSQL وS3-compatible target مستقلين مع تشغيل نفس OCI image ودون تعديل Domain/API.

يعتمد المالك: الاستقلال عن المزود شرط دائم؛ AWS Free Plan هدف مؤقت أول؛ Oracle مستبعد؛ Render ليس وجهة مستقبلية والخدمة الحالية انتقالية فقط؛ لا ترقية مدفوعة ولا موارد مدفوعة أو تتجاوز Free Plan؛ main هو الفرع الوحيد؛ D-054 يمنع أي تعامل مع مستودع RAVEN23 الأساسي.

هذه الموافقة لا تعني إنشاء حساب أو إدخال بطاقة/OTP/أسرار، ولا تفعيل Advanced Features أو Paid Plan، ولا إنشاء موارد أو تشغيل tofu apply، ولا نقل بيانات حقيقية أو تغيير DNS أو إيقاف Render أو تنفيذ production cutover. مزودات البريد وPush والدفع وDNS والمراقبة النهائية تظل قرارات منفصلة.

## 2. ثوابت قابلية النقل

| المجال | العقد الثابت | شرط الخروج |
|---|---|---|
| Runtime | OCI image، Laravel 13/PHP 8.4/FrankenPHP-Caddy | نفس image digest على OCI host آخر |
| Health | /up و/ready و/api/v1/health | نفس دلالات liveness/readiness |
| Database | PostgreSQL عبر DB_URL وDB_MIGRATION_URL وTLS | pg_dump/pg_restore ومطابقة schema/sequences/roles/data |
| DB roles | app role محدود، وmigration role منفصل | لا superuser ولا migration credentials في web/queue |
| Private media | PrivateObjectStorage وLaravel Filesystem وRAVEN23_PRIVATE_STORAGE_DISK | ملفات private؛ S3-compatible adapter واختبارات SHA-256/ownership |
| Object config | RAVEN23_OBJECT_STORAGE_* | أسماء محايدة؛ AWS_* aliases توافق خلفي فقط |
| Queue/cache/session | Laravel drivers؛ database baseline | لا اعتماد Domain على Redis/SQS/DynamoDB |
| Mail/Push | Laravel Mail وPushNotificationTransport | transports قابلة للاستبدال؛ Push وmail outbound يظلان معطلين |
| Secrets/identity | runtime secret injection وOIDC قصير العمر عند السماح | لا مفاتيح دائمة أو أسرار في Git/images/logs |
| Telemetry | structured logs/metrics/health contracts | CloudWatch exporter فقط وليس Domain dependency |
| Registry | OCI image + immutable digest | ECR/GHCR أو غيرهما دون ربط release manifest بمزود |
| IaC state | OpenTofu state منفصل عن بيانات التطبيق | backup/restore/state migration مستقل ومشفّر |

كل Adapter يثبت contract acceptance وprovider-exit acceptance. لا يضاف SDK أو resource identifier خاص بمزود إلى Domain أو public API.

## 3. AWS كأول Adapter محتمل

المنتجات المرشحة فقط — لا شيء مختار أو منشأ: EC2/ECS للحوسبة؛ ECR أو GHCR للصورة؛ RDS PostgreSQL أو PostgreSQL مستقل؛ S3 private bucket؛ Laravel database queue/cache أولاً؛ SSM/Secrets Manager بعد فحص الكلفة والميزات؛ IAM/STS/GitHub OIDC إن سمحت الخطة؛ CloudWatch عبر exporter؛ DNS/TLS مستقل ولا تغيير قبل موافقة.

**Free Plan preflight إلزامي:** وثائق AWS التي راجعناها في 1 ديسمبر 2026 تصف رصيداً أولياً 100 USD وإمكانية كسب حتى 100 USD إضافية خلال فترة تصل إلى 6 أشهر؛ تنتهي الخطة عند انقضاء 6 أشهر أو نفاد الرصيد أيهما أسبق. عند الانتهاء تُعلّق الحسابات/المشاريع ويُحتفظ بالمحتوى 90 يوماً. تتضمن قائمة الخدمات المدعومة مجموعة من EC2/ECS/ECR/RDS/S3/VPC/IAM/STS/Secrets Manager/CloudWatch/Budgets، لكن يجب تأكيد كل feature في الحساب والمنطقة الفعلية. توجد قيود على Multi-Region/Cross-Region وبعض صلاحيات IAM المتقدمة؛ لا نفترض إمكان OIDC/least privilege قبل الاختبار. الميزانية والتنبيهات ليست hard spending cap.

إذا طلب التسجيل بطاقة أو حجز تحقق مالي أو ترقية أو Advanced Features، أو تعذر IAM/OIDC الآمن، نتوقف ونطلب قراراً؛ لا التفاف بمفاتيح دائمة ولا Paid Plan. لا نفترض أهلية الحساب أو المنطقة.

المصادر الرسمية:  
- https://aws.amazon.com/free/  
- https://aws.amazon.com/free/free-tier-faqs/  
- https://docs.aws.amazon.com/us_en/awsaccountbilling/latest/aboutv2/free-tier-plans.html  
- https://docs.aws.amazon.com/accounts/latest/reference/supported-services-sign-up-new.html  
- https://docs.aws.amazon.com/accounts/latest/reference/sign-up-for-aws.html  
- https://docs.aws.amazon.com/accounts/latest/reference/project-regions.html

## 4. مراحل التنفيذ وبوابات الخروج

### Stage 0 — Baseline and change safety
التحقق من main فقط، baseline/CI، D-054، وعدم حدوث نشر غير مقصود. يجب إيقاف Render Auto-Deploy دون إيقاف الخدمة القديمة.  
**التحقق 1 ديسمبر 2026:** Render autoDeploy=no وautoDeployTrigger=off؛ الخدمة ما زالت not_suspended وعلى Free plan؛ main عند c66e003 والفرع الوحيد main. **Stage 0 PASS.**

### Stage 1 — Core portability audit

**الحالة: PASS — 1 ديسمبر 2026 — تدقيق commit `f836452`.**

تم فحص 54 ملفاً في `app/` مع إعدادات التشغيل وDocker وCI وOpenTofu. لم يظهر ارتباط بمزود الاستضافة داخل Domain/API أو Services؛ التخزين مربوط بعقد `PrivateObjectStorage`، وDB يستخدم PostgreSQL/DB_URL قياسياً، والـruntime صورة OCI محمولة. تفاصيل الجرد والمراجع في `phases/reports/PROVIDER-INDEPENDENCE-STAGE1-AUDIT-2026-12-01.md`.

**المتابعات الملزمة قبل تفعيل مزود:** إعدادات SQS/DynamoDB/SES الاختيارية تقرأ أسماء AWS_*؛ لا تفعّل بمفاتيح طويلة العمر. إعداد S3 يفضل RAVEN23_OBJECT_STORAGE_* ويحتفظ بـAWS_* fallback للتوافق. `DB_MIGRATION_URL` يجب تمريره إلى `DB_URL` فقط داخل مهمة Artisan منفصلة؛ لا يوجد release migration workflow فعلي بعد. هذه قيود تشغيل/Adapters، وليست تسرباً إلى Domain/API.

**الخروج:** coupling inventory موثق، حدود Adapter واضحة، ولا provider leakage في منطق Domain/API. Stage1 مكتملة.

### Stage 2 — Portable adapter test harness

**الحالة: PASS — مجموعة الاختبارات الحالية تحقق baseline المحايد على CI.**

الأدلة التي تم قبولها:
- local private storage: binding وput/get/exists/delete/list ورفض object keys غير الصالحة.
- S3-compatible adapter: S3Mock منفصل، private visibility، CRUD/list، واختبار migration verifier على بيانات اصطناعية مع SHA-256.
- PostgreSQL: أدوار app/migration منفصلة؛ عملية migrate تستخدم دور المهاجر ثم اختبارات التطبيق تستخدم دور app. لا تُمرر بيانات دور migration إلى web/queue.
- queue/cache baseline من نوع database؛ اختبارات outbox/worker/retry/idempotency. البريد محلي عبر array/log، وPush عبر fake مع تعطيل الإرسال الحقيقي.
- OCI image build، non-root/readiness، rollback، SBOM/provenance/signing؛ وحواجز OpenTofu تمنع الموارد وapply.

**حدود الإثبات:** S3Mock لا يثبت تشغيل AWS S3 الحقيقي؛ fakes لا تثبت SES أو FCM/OneSignal الحقيقية؛ لا يثبت وجود Secret Manager أو CloudWatch integration. هذه تبقى ضمن Stage4/5 أو قرارات Phase08/13 المستقلة.

**الخروج:** contract harness موجود ومثبت على CI؛ Stage2 مكتملة دون AWS credentials أو موارد.

### Stage 3 — AWS account eligibility preflight (موقوفة بعد D-056)
هذه المرحلة كانت الخطوة التالية في خطة D-055 الأصلية. D-056 أعاد تحديد المرشح الاقتصادي الحالي إلى Render + Neon + Cloudflare R2، لذلك لا تنفذ AWS eligibility preflight حالياً. يمكن إعادة فتحها فقط بتوجيه مالك جديد ومحدد؛ ولا تنشئ المرحلة موارد بذاتها.

### Stage 4 — AWS adapter and OpenTofu modules (plan only)
بعد نجاح Stage 3، أنشئ AWS-specific modules معزولة عن العقود المحايدة (network/compute/database/object storage/secrets/identity/monitoring/registry). ثبت provider versions بعد المراجعة؛ fmt/init/validate/security/guardrails وplan فقط. لا apply، ولا state/secrets/tfvars/plans في Git. افحص تكاليف NAT/LB/IPv4/snapshots/logs قبل أي مورد. ثبّت image digest.  
**الخروج:** modules تحقق العقود، validation/guardrails ناجحة، plan قابل للمراجعة وتقدير الكلفة داخل شروط الخطة.

### Stage 5 — Isolated AWS staging
لا يبدأ إلا بعد Stage 3/4، وإغلاق Phase10B، وموافقة منفصلة تحدد الموارد والمنطقة والحد الأقصى للرصيد والمدة وخطة الإيقاف. بيانات اصطناعية فقط؛ DB private وroles منفصلة وTLS؛ bucket private؛ لا mail/Push/purchases/webhooks. نشر نفس image digest المتحقق، وفحص health/auth/API/DB/storage/queue/log redaction/resource limits.  
**الخروج:** staging smoke/evidence/credits/security/image provenance ناجحة. لا بيانات إنتاج.

### Stage 6 — Portability and recovery drill
نسخ DB مشفر ثم restore خارج AWS؛ مطابقة migration ledger/schema/constraints/sequences/roles/row counts/keys/digests/ownership/timezone. نقل ملفات اصطناعية إلى S3Mock/MinIO/هدف مستقل مع byte length وSHA-256 وprivate visibility. اختبار queue drain/replay وبدء نفس image على الهدف الثاني بتغيير الإعدادات فقط. نسخ IaC state منفصل عن DB/media. لا حذف للمصدر قبل تحقق وموافقة.  
**الخروج:** DB/media invariants متطابقة، نفس image وAPI يعملان خارج AWS، وrollback مجرب.

### Stage 7 — Operations, backup, DR and cost
تحديد SLI/SLO/RPO/RTO من قياسات وموافقة؛ مراقبة الصحة والأخطاء والاتصالات والصفوف والنسخ والـcredits والانتهاء؛ نسخ واستعادة دورية واختبارها؛ runbooks محايدة.  
**الخروج:** alerts/backup/restore/cost reports مجربة وقيم التشغيل معتمدة لا TBD.

### Stage 8 — Production readiness/cutover (قرار منفصل)
يتطلب إكمال Phase12 ومعالجة ما يخص التطبيق فقط بعد إعادة فتح D-054، Phase12B rehearsal، Phase10B protection، Phase11D/E/F، خطة delta/backup/reconciliation/rollback وقراراً مباشراً يحدد الهدف والوقت والبيانات. لا تمنح موافقة AWS test إذناً بتحويل الإنتاج.

### Stage 9 — Trial expiry/provider exit
سجل بدء/انتهاء Free Plan والرصيد؛ ابدأ exit review قبل 45 يوماً على الأقل من الموعد الأقرب؛ صدّر DB/objects/required key metadata/IaC state/release bundle إلى موقع مستقل ثم restore test. لا Upgrade للحفاظ على الوصول ولا حذف تلقائي؛ ابق المصدر حتى قبول الوجهة وفترة rollback.

## 5. ضوابط NO-GO والأمان والبيانات

- لا AWS Paid Plan/upgrade/paid-only feature أو Marketplace مدفوع.
- لا بيانات مستخدمين/إنتاج في trial؛ synthetic data فقط.
- لا static AWS access keys؛ إذا لم يسمح OIDC/least privilege نتوقف ولا نضعف الأمن.
- لا أسرار في Git أو Docker أو artifacts أو logs.
- budget alerts ليست hard cap؛ لا تتجاوز حدود Free Plan.
- لا Oracle ولا Render كهدف مستقبلي؛ Render القديم يبقى حتى cutover معتمد، ولا نوقفه الآن.
- D-054 نافذ؛ لا فتح أو قراءة أو بحث أو تعديل أو CI لمستودع RAVEN23 الأساسي.
- main فقط؛ لا فروع أو PR/test branches.
- NO-GO عند تكلفة/خدمة/منطقة غير متاحة، أو IAM غير آمن، أو فشل restore/checksum/ownership، أو أي تغيير إنتاج/بيانات/DNS بلا موافقة.

## 6. ارتباط المراحل القائمة

Phase04 تظل PARTIAL حتى OAuth/mail staging؛ Phase08 تظل IN_PROGRESS حتى storage/mail/Push/retention acceptance؛ Phase09 تظل IN_PROGRESS وpurchases_enabled=false وplans=[]؛ Phase10B شرط قبل نشر staging؛ Phase11 تبقى IN_PROGRESS/PAUSED عند بوابات الموارد والتكامل، ولا يُستأنف AWS-first Stage3–Stage9 بعد D-056 دون توجيه جديد. Phase12A تبقى IN_PROGRESS بسبب app-owned/Firebase/import blockers وفق D-054؛ Phase12B/12C وPhase13B تنتظر المصدر/الوجهة والموافقة. لا تغير الخطة حالة أي مرحلة تلقائياً.

## 7. CI والقبول

كل Gate مرتبط بـSHA على main: Docker Validation وAuthentication Regression وSecurity وPint؛ IaC fmt/init/validate/guardrails بعد Stage3؛ portability يتطلب image digest وAPI manifest وDB invariants وobject SHA-256. نجاح mock أو synthetic restore لا يثبت AWS staging أو production.

## 8. قرار D-055

الاستقلال عن المزود شرط معماري. AWS Free Plan أول هدف مؤقت للاختبار وStaging فقط. يفتح D-055 تحضير واختبار AWS Adapter وفق المراحل أعلاه فقط؛ تبقى البريد وPush والدفع وDNS والـregion/SKU/resources النهائية وكل عملية apply/staging/production والموافقات المالية مستقلة. يضيق هذا القرار استثناء D-050/D-051 إلى مسار AWS التجريبي وحده، ولا يغير D-054 أو main-only أو Phase10B/12/13. Oracle مستبعد وRender legacy-only.

## 9. الحالة بعد D-056/D-057

Stage1 وStage2 مكتملتان على baseline الموثق، وتبقيان أدلة عامة على portability. لم تعد Stage3 هي المهمة التالية: D-056 يحدد Render + Neon + Cloudflare R2 كمرشح اقتصادي حالي للتقييم، وD-057 يفرض أن كل مزود قابل للاستبدال منفرداً أو مع الجميع. AWS-specific Stage3–Stage9 متوقفة حتى إعادة فتحها بتوجيه صريح. راجع `PROVIDER-PORTABILITY-AND-INDEPENDENT-SWAP-PLAN.md`. لا تعني أي من هذه الوثائق إنشاء AWS أو غيره من الموارد أو تشغيل Deploy.
