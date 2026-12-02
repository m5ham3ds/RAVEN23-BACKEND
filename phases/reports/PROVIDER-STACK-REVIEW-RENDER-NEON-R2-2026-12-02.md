# تقرير فحص التصميم الاقتصادي متعدد المزودين — Render + Neon + Cloudflare R2

- **تاريخ الفحص:** 2026-12-02
- **المستودع:** \`m5ham3ds/RAVEN23-BACKEND\` فقط
- **الفرع:** \`main\` فقط
- **رأس المستودع وقت الفحص:** \`f6c96979d9e157e0e8d9bb9d18976762a4f1f991\`
- **الخدمة الحالية:** Render service \`RAVEN23-BACKEND\`، منطقة Oregon، الخطة Free
- **حالة التقرير:** **CONDITIONAL PASS — اعتماد معماري مرشح، مع بوابات تقنية وتشغيلية قبل Staging أو Production**
- **نطاق التقرير:** فحص وتوثيق فقط؛ لم يتم إنشاء موارد أو تغيير حسابات أو أسرار أو نشر أي إصدار.

## 1. النتيجة التنفيذية

التصميم المرشح هو:

| الوظيفة | المزود | الحكم |
|---|---|---|
| Laravel API / Docker runtime | Render | مناسب كمنصة تشغيل، لكن Free للاختبار فقط؛ الإنتاج يحتاج خدمة مدفوعة واختبار سعة |
| PostgreSQL | Neon | مناسب مبدئياً بفضل PostgreSQL القياسي وconnection pooling؛ حدود الخطة المجانية تتطلب قياساً |
| Private object storage | Cloudflare R2 | اقتصادي ومناسب من ناحية التخزين ونقل البيانات، لكن محوّل الملفات الحالي يحتاج معالجة ACL قبل تكامل R2 |
| portability | OCI + PostgreSQL + Contracts + S3 API | أساس جيد؛ يجب أن تبقى تفاصيل كل مزود داخل adapters/configuration |

**القرار:** اعتماد Render + Neon + R2 كهدف معماري مرشح للمضي في التصميم والاختبار، وليس إعلاناً بأن التكامل جاهز أو بأن النظام قادر حالياً على 1,000 مستخدم متزامن.

أهم النتائج التي تؤثر في القرار:

1. Render Free غير مناسب لتشغيل إنتاجي يعتمد عليه: ينام بعد 15 دقيقة من الخمول، وملفاته المحلية مؤقتة، وRender تنص على عدم استخدام الخطة المجانية لتطبيقات الإنتاج. كما قد تعلّق خدمة Free ذات حركة الخروج العالية إلى قاعدة بيانات أو API أو Object Storage خارجي.
2. Neon Free يوفر 100 CU-hour لكل مشروع شهرياً و1GB تخزين وفق تحديث Neon المنشور في 2 أكتوبر 2026. هذا مناسب للتجربة/البداية منخفضة النشاط، لكنه لا يضمن بقاء قاعدة البيانات فعالة مع حركة دائمة.
3. R2 يقدم 10GB-month و1 مليون Class A و10 ملايين Class B مجاناً على Standard، ولا يفرض رسوماً على Egress. لكن S3 compatibility ليست كاملة.
4. تكامل R2 الحالي يواجه تعارضاً مع ACL: التطبيق يفرض \`visibility=private\` عبر Flysystem AWS S3 adapter، بينما R2 لا يدعم ACL في \`PutObject\`. لا يجوز اعتبار R2 متصلاً حتى يُعالج ذلك ويجتاز اختباراً حقيقياً.
5. تنزيل ملفات المستخدم حالياً يجلب الملف كاملاً إلى ذاكرة عملية Laravel ثم يرسله عبر API. حد المرفق 10MiB؛ 100 تنزيل متزامن بحجم الحد الأعلى قد يعني نحو 1GiB من بايتات الملفات المحملة في الذاكرة وحدها، قبل احتساب PHP/framework وبقية الطلبات. يجب تحسين مسار media قبل التوسع.
6. بيانات Render الحالية لا تتضمن قياسات HTTP latency/request-count أو CPU usable للفترة المدققة؛ لذلك لا توجد أدلة تشغيلية تسمح بإعلان سعة 1,000 مستخدم.

## 2. حدود الفحص وحماية الإنتاج

تم الاقتصار على مستودع Backend والفرع \`main\`. لم يتم فتح أو قراءة مستودع التطبيق الأساسي \`m5ham3ds/RAVEN23\`.

لم تتم قراءة قيم Environment Variables السرية أو DB URLs أو API tokens. لم يتم الاتصال بقاعدة بيانات الإنتاج، ولم تُقرأ بيانات مستخدمين أو ملفاتهم. لم يتم إنشاء bucket أو database أو service، ولم تُنشأ مفاتيح أو أسرار، ولم تُرقَّ خدمة Render إلى خطة مدفوعة، ولم يُفعّل Auto Deploy أو يُنفذ Deploy يدوي.

تمت مراجعة إعدادات Render الوصفية ومقاييسها وسجل Deploys فقط، إلى جانب ملفات المصدر والوثائق ذات الصلة.

## 3. ما يثبته المستودع الحالي

### 3.1 قاعدة البيانات والتشغيل

- التطبيق مبني على Laravel 13 وPHP 8.4 ويعمل داخل OCI/Docker image باستخدام FrankenPHP/Caddy.
- PostgreSQL هو عقد البيانات القياسي؛ لا يعتمد منطق المجال على Neon-specific SDK أو Render-specific runtime.
- \`DB_URL\` مخصص لدور التطبيق محدود الصلاحيات، و\`DB_MIGRATION_URL\` منفصل لمهمة migration معزولة. لا يجوز حقن صلاحية migration في خدمة الويب أو العامل.
- قيم الإنتاج البعيدة تتطلب TLS وفق حارس \`config/database.php\`.
- \`CACHE_STORE\` و\`SESSION_DRIVER\` و\`QUEUE_CONNECTION\` افتراضياً تستخدم قاعدة البيانات؛ Redis/SQS وغيرها خيارات وليست متطلبات ثابتة.
- يجب استخدام Neon pooled connection URL لخدمة API بعد اختباره، مع إبقاء اتصال migration مباشراً ومنفصلاً. Neon يستخدم PgBouncer transaction mode؛ حد الاتصالات العميلة في pooler ليس مقياساً لمعدل المعاملات أو سعة API.

### 3.2 طبقة تخزين الملفات

- واجهة \`PrivateObjectStorage\` تفصل عمليات \`put/get/exists/delete/listObjects\` عن مزود التخزين.
- \`AppServiceProvider\` يحقن \`FilesystemPrivateObjectStorage\` عبر \`RAVEN23_PRIVATE_STORAGE_DISK\`.
- إعدادات \`RAVEN23_OBJECT_STORAGE_*\` ذات أولوية على أسماء \`AWS_*\` القديمة.
- القرص الافتراضي للملفات الخاصة في \`.env.example\` هو \`private_media\` المحلي. وجود إعداد S3 لا يثبت أن الخدمة الحالية تستخدم S3 أو R2؛ قيمة البيئة الفعلية لم تُقرأ.
- اختبارات التخزين المحلية واختبارات S3-compatible موجودة، لكنها لا تثبت أن R2 الحقيقي قد اجتازها.
- اختبارات التكامل تضبط \`getVisibility()\` وتتحقق من private visibility. هذا التفصيل مهم عند مقارنة S3 بـR2.

### 3.3 مسار ملفات المستخدم

في \`UserMediaController\`:

- رفع Avatar محدود بـ5MiB، والمرفق محدود بـ10MiB.
- يتم جلب الملف كاملاً عبر \`$file->get()\` قبل التخزين.
- مسار التنزيل يستخدم \`PrivateObjectStorage::get()\` الذي يرجع محتوى الملف كسلسلة، ثم يرسل البايتات من استجابة Laravel.
- \`temporary_download_url\` الحالي هو Laravel temporary signed route، وليس R2 presigned URL.
- التحقق من مالك الملف قائم في Controller؛ يجب الحفاظ على ذلك عند تحسين التسليم المباشر.

هذا التصميم صالح من ناحية حدود الملفات الحالية، لكنه يزيد ذاكرة API واستهلاك خروج Render مع تزامن عمليات الرفع والتنزيل. المطلوب لاحقاً هو streaming أو تحويل مؤقت آمن إلى رابط تنزيل قصير العمر صادر بعد التحقق من توقيع Laravel وملكية الملف. يجب اختبار توافق أي Redirect مع عقد Android الحالي قبل تغييره؛ ولم يُفحص تطبيق Android في هذا العمل بسبب حدود المستودع.

## 4. فحص خدمة Render الحالية

### 4.1 الحالة المقروءة

| الخاصية | القيمة المقروءة |
|---|---|
| اسم الخدمة | RAVEN23-BACKEND |
| الخطة | Free |
| المنطقة | Oregon |
| المصدر | GitHub repository: RAVEN23-BACKEND |
| الفرع | main |
| Runtime | Docker، Dockerfile \`./Dockerfile\` |
| عدد النسخ | 1 |
| Auto Deploy | Off |
| Health Check Path | غير مضبوط في بيانات الخدمة المقروءة |
| عنوان الخدمة | \`https://raven23-backend.onrender.com\` |
| آخر إصدار Live ظاهر | commit \`c66e00390e0ce6ddaa2a3f3580b85303ee6d0795\` بتاريخ 30 نوفمبر 2026 |

رأس مستودع main وقت الفحص هو \`f6c96979d9e157e0e8d9bb9d18976762a4f1f991\`. مقارنة هذا الرأس بآخر إصدار Live أظهرت أن الالتزامين اللاحقين غيّرا وثائق/عقود بنية تحتية ووثائق المراحل والتقارير فقط، ولم يظهرا تغييرات على ملفات التطبيق أو Docker runtime. لم يحدث Deploy؛ Auto Deploy ما زال Off.

### 4.2 قيود Free المؤثرة

وفق وثائق Render الرسمية:

- الخطة المجانية موجهة للاختبار والمشاريع الشخصية، وتقول Render صراحة ألا تستخدمها لتطبيقات الإنتاج.
- الخدمة تنام بعد 15 دقيقة دون inbound traffic، وقد يستغرق الاستيقاظ نحو دقيقة.
- نظام الملفات محلي ومؤقت، وتضيع التغييرات عند restart/redeploy/spin-down. لا يمكن ربط Persistent Disk بخدمة Free.
- 750 ساعة Free هي حصة على مستوى Workspace لكل شهر، وليست ضماناً مستقلاً لكل خدمة.
- Render قد توقف خدمة Free التي تنشئ حجماً غير معتاد من الحركة إلى الإنترنت العام، وتذكر الأمثلة قواعد البيانات الخارجية وAPIs وObject Storage.

هذا التحذير يمس التصميم المقترح مباشرة لأن Render سيتصل بـNeon وبـR2. لذلك Render Free يصلح للتجارب والتحقق الأولي، ولا أعتمده كتشغيل إنتاجي أو كضمان لاستقبال 1,000 مستخدم.

### 4.3 تكلفة compute المنشورة

الأسعار الحالية الظاهرة في صفحة Render الرسمية لخدمات Web/Workers:

| الخطة | الموارد | السعر المنشور |
|---|---:|---:|
| Free | 0.1 CPU / 512MB RAM | $0 |
| 0.5c-512mb | 0.5 CPU / 512MB RAM | نحو $7 شهرياً |
| 1c-2g | 1 CPU / 2GB RAM | نحو $25 شهرياً |

هذه أسعار compute فقط، وليست ميزانية تشغيل كاملة. إذا كان API يحتاج خدمة Web مستقلة وعاملاً دائماً منفصلاً، فالعامل يضيف تكلفة compute أخرى. مثال حسابي توضيحي لخدمة API على 1c-2g مع عامل صغير 0.5c-512mb يقارب $32 شهرياً قبل أي خدمات أو حدود استخدام أخرى؛ ولا يعني هذا أن هذه الموارد ثبتت كفايتها للحمل.

**توصية Render:** لا ترقية الآن. عند فتح بوابة التشغيل لاحقاً، ابدأ باختبار خدمة API مدفوعة على 1c-2g، واختبر العامل منفصلاً، ثم قِس CPU/RAM/P95/throughput قبل تحديد عدد النسخ أو زيادة الموارد. عيّن Health Check بعد مراجعة سلوك \`/ready\`، ولا تغيّر الخدمة الحالية أثناء الفحص.

## 5. فحص Neon

### 5.1 حدود Free المتحقق منها

تحديث Neon المؤرخ 2 أكتوبر 2026 يذكر:

- 100 مشروع على الخطة المجانية.
- 100 CU-hour لكل مشروع شهرياً.
- 1GB PostgreSQL storage لكل مشروع.
- Autoscaling يصل إلى 2 CU (نحو 8GB RAM).
- 10 branches لكل مشروع.
- نافذة Instant Restore مدتها 6 ساعات.

100 CU-hour تكفي لتشغيل compute بحجم 0.25 CU نحو 400 ساعة شهرياً فقط. وبذلك فإن استخداماً مستمراً طوال الشهر لنفس compute يتجاوز هذه الحصة؛ الاستفادة من scale-to-zero وفترات الخمول مهمة. بلوغ بعض حدود الخطة المجانية قد يوقف compute حتى فترة الفوترة التالية أو الترقية، لذلك لا تتعامل مع Free على أنه سعة مضمونة.

تذكر صفحة Neon FAQ الرسمية أيضاً 5GB شهرياً من Public Network Transfer، لكن صفحة FAQ المعروضة أقدم من تحديث التخزين في 2 أكتوبر؛ لذلك أضع هذا الحد كقيمة تستلزم التأكيد من لوحة المشروع قبل وضع توقعات الاستهلاك.

### 5.2 المنطقة والاتصالات

- Render الحالي في Oregon.
- Neon يدعم \`aws-us-west-2\` (Oregon)، وهو مرشح منطقي لتقليل تأخير الاتصال بين API وقاعدة البيانات.
- منطقة Neon الحالية لم تُقرأ؛ لا أفترض أنها Oregon.
- Neon يوضح أن منطقة المشروع ثابتة بعد إنشائه. الانتقال يتطلب مشروعاً جديداً ثم نقل قاعدة البيانات؛ لذلك يجب قراءة المنطقة الحالية قبل أي قرار نقل.
- استخدم pooled hostname الذي يتضمن \`-pooler\` لاتصالات API الكثيرة؛ وأبقِ migration على direct connection مستقل وفق فصل \`DB_URL\` و\`DB_MIGRATION_URL\` الموجود بالمشروع.

**توصية Neon:** إبقاء PostgreSQL محايدة للمزود، وقياس CU-hours/storage/network transfer، وتفعيل اتصال API عبر pooler بعد مراجعة transaction-mode compatibility. لا تنقل قاعدة الإنتاج أو تبدل أسرارها في هذه المرحلة.

## 6. فحص Cloudflare R2

### 6.1 التكلفة

R2 Standard يعلن:

| المورد | الحصة المجانية الشهرية | السعر بعد الحصة |
|---|---:|---:|
| التخزين | 10GB-month | $0.015 لكل GB-month |
| Class A | 1 مليون عملية | $4.50 لكل مليون |
| Class B | 10 ملايين عملية | $0.36 لكل مليون |
| Egress إلى الإنترنت | مجاني | مجاني |

أمثلة تخزين تقريبية قبل العمليات:
- 20GB-month إجمالي: نحو $0.15 على 10GB فوق الحصة.
- 100GB-month إجمالي: نحو $1.35 على 90GB فوق الحصة.

هذه أمثلة للتخزين وحده؛ لا تشمل أي عمليات فوق الحصة أو خدمات Cloudflare الأخرى. Class A تشمل عمليات تغيير/إنشاء مثل PUT وبعض عمليات listing، وClass B تشمل عمليات القراءة مثل GET/HEAD. Infrequent Access له رسوم retrieval، لذلك Standard هو الاختيار الأبسط لوسائط تطبيق تُقرأ بانتظام حتى نملك قياسات حقيقية.

### 6.2 توافق S3

R2 يقدم S3-compatible API، لكن وثائق Cloudflare تسجل عمليات/ميزات غير مدعومة؛ المنطقة في S3 API تكون \`auto\`. من الأمثلة غير المدعومة: ACL، وObject Lock، وObject tagging، وبعض خصائص AWS KMS.

**مانع التكامل المكتشف في الكود الحالي:**

1. \`FilesystemPrivateObjectStorage::put()\` يمرر دائماً \`visibility => private\`.
2. محوّل \`league/flysystem-aws-s3-v3\` يحول هذه القيمة إلى ACL في طلب الرفع، حسب تنفيذ Flysystem.
3. Cloudflare R2 يعلن أن \`x-amz-acl\` غير مدعوم في \`PutObject\`.
4. اختبار التكامل الحالي يستدعي \`getVisibility()\`، ومحوّل AWS S3 يقرأ ACL؛ وهذا لا يتوافق مع نهج R2 الذي لا يوفر API ACL المطابق.

لذلك لا أعتبر الإعداد الحالي \`driver=s3\` دليلاً على جاهزية R2. **يلزم تنفيذ adapter أو strategy مخصصة لـR2 لا ترسل ACL ولا تعتمد على GetObjectAcl**، مع الإبقاء على حماية الملفات عبر private bucket وسياسات وصول حساب R2 وصلاحيات API token محدودة. يجب أن تفشل الاختبارات إذا أصبحت الملفات عامة أو أمكن الوصول إليها دون تفويض.

### 6.3 تسليم الوسائط

R2 يدعم Presigned URLs لعمليات GET وHEAD وPUT وDELETE، بمدة من ثانية إلى 7 أيام؛ وPOST HTML-form غير مدعوم. يمكن دراسة أن يتحقق Laravel من رابط التوقيع وملكية الملف ثم يصدر رابط GET قصير العمر، بحيث تنتقل بايتات الملف من R2 مباشرة بدلاً من مرورها عبر Render. هذا يتطلب تعديل Backend فقط، واختبارات Security/expiry/owner-scope، والتحقق من توافق Redirect مع عميل Android قبل اعتماده.

**توصية R2:** اعتماد معماري مشروط، وعدم إنشاء Bucket أو token قبل إعداد adapter واختبارات compatibility. لا تستخدم public bucket ولا public-read ACL.

## 7. هل التصميم يستطيع استيعاب 1,000 مستخدم؟

يجب الفصل بين:
- 1,000 حساب مسجل.
- 1,000 مستخدم نشط شهرياً.
- 1,000 طلب متزامن أو 1,000 مستخدم ينفذون عمليات ثقيلة في اللحظة نفسها.

الأول هدف معقول مبدئياً. الثاني والثالث يعتمدان على نمط الاستخدام وحجم الملفات والاستعلامات وعدد الطلبات لكل مستخدم؛ ولا يمكن إثباتهما من حدود الخطط أو عدد الاتصالات في pooler.

**ما ينقصنا لإثبات السعة:**

- قياسات API على موارد تشغيل ثابتة: throughput، P50/P95/P99، error rate، CPU، RAM، وعدد النسخ.
- قياس Neon CU-hour وstorage/network transfer وconnection pool saturation.
- قياس Queue backlog، retry rate، وزمن إنهاء المهام.
- قياس R2 Class A/B ووقت رفع/قراءة الملفات.
- اختبار حسابات اصطناعية وبيانات اصطناعية في Staging مستقل، لا على Render الحالي ولا على قاعدة الإنتاج.
- اختبار media download متزامن بعد معالجة buffering/streaming أو direct signed GET.

لا توجد في Render metrics التي قرأناها بيانات HTTP request count أو latency أو CPU usable للفترة المطلوبة، لذا لا نملك baseline سعة من الخدمة الحية. لم نشغّل Load Test على خدمة المستخدم الحالية حتى لا نؤثر في مستخدمين أو بيانات حقيقية.

## 8. التصميم المستهدف المقترح بعد إغلاق الموانع

1. تطبيق Android يواصل الاتصال بعنوان API ثابت؛ لا يتصل بـNeon أو R2 مباشرة بمفاتيح.
2. Render يشغّل OCI image للـLaravel API على خطة مدفوعة عند الانتقال إلى تشغيل إنتاجي، مع عامل queue مستقل عند الحاجة.
3. Neon يوفر PostgreSQL؛ API يستخدم pooled \`DB_URL\` ودوراً محدوداً، ومهمة migration المنفصلة تستخدم direct \`DB_MIGRATION_URL\`.
4. R2 يخزن ملفات المستخدمين في bucket خاص، عبر R2-specific storage adapter لا يعتمد على ACL.
5. يحافظ Laravel على التحقق من ملكية الملف وتوقيع الرابط قبل إصدار تنزيل قصير العمر من R2 أو stream آمن.
6. تبقى mail وPush وPayment وDNS/monitoring providers قرارات مستقلة، ولا تُفعل افتراضياً بسبب هذا الاختيار.
7. يبقى Docker/PostgreSQL/Contracts هو أساس الخروج إلى مزود آخر. لا توجد أسماء Render/Neon/R2 في منطق Domain أو API.

## 9. بوابات ما قبل Staging أو Production

| البوابة | معيار القبول |
|---|---|
| Render | اختيار خدمة مدفوعة منفصلة عن Free الحالي؛ تحديد الموارد من قياس؛ Health Check؛ worker؛ autoscaling/rollback plan |
| Neon | التحقق من المنطقة الفعلية؛ quota/billing limits؛ pooled app URL؛ direct migration URL؛ TLS؛ app role وmigration role |
| R2 | adapter لا يرسل ACL؛ bucket خاص؛ token محدود؛ اختبار PUT/GET/HEAD/LIST/DELETE؛ signed URL؛ CORS عند الحاجة؛ integrity checksum |
| User Media | streaming أو direct signed GET؛ owner-scope؛ منع public access؛ اختبار انتهاء الروابط ورفض الوصول غير المصرح |
| Recovery | backup مستقل ومشفّر؛ restore إلى بيئة معزولة؛ إثبات بيانات ومخطط؛ خطة rollback |
| Load | workload profile متفق عليه؛ حمل اصطناعي متدرج؛ P95/error/CPU/RAM/DB/queue/storage ضمن حدود متفق عليها |
| Cost | Budget/alert/spend controls، ومراقبة usage قبل رفع الحدود أو اختيار خطة أعلى |

لا تصبح أي بوابة PASS لمجرد نجاح اختبارات محلية أو S3Mock أو CI.

## 10. ما تم وما لم يتم

**تم:**
- مراجعة مستودع Backend وقراراته ووثائق التخزين والـruntime.
- قراءة metadata لخدمة Render الحالية ومقاييسها وسجل Deploys دون تعديل.
- مراجعة حدود Render وNeon وR2 المنشورة ومطابقة سلوك Flysystem الحالي مع R2 S3 API.
- إعداد هذا التقرير على الفرع الوحيد \`main\`.

**لم يتم:**
- لم تُقرأ أسرار Render/Neon/R2 أو قيم DB URLs.
- لم يتم التأكد من منطقة Neon الفعلية أو استهلاك المشروع الحالي.
- لم يتم إنشاء R2 Bucket أو API token أو Render/Neon resource.
- لم يتم تفعيل R2 أو تغيير adapter أو متغيرات البيئة.
- لم تتم ترقية Render أو تفعيل Auto Deploy أو تشغيل Deploy.
- لم يتم نقل/قراءة/نسخ بيانات إنتاج أو اختبار ضغط على خدمة حية.
- لم يتم فتح أو تعديل مستودع RAVEN23 Flutter.
- لم تتغير حالة أي Phase إلى COMPLETE بسبب هذا التقرير.

## 11. المصادر الرسمية

- Render Free instances: https://render.com/docs/free
- Render compute plans: https://render.com/docs/compute-plans
- Render pricing: https://render.com/pricing
- Neon Free plan update (2026-10-02): https://neon.com/blog/neon-free-plan-1-gb-per-project
- Neon Free quota FAQ: https://github.com/neondatabase/website/blob/main/content/faqs/free-plan-limits-and-quotas.md
- Neon connection pooling: https://neon.com/docs/connect/connection-pooling
- Neon regions: https://neon.com/docs/introduction/regions
- Cloudflare R2 pricing: https://developers.cloudflare.com/r2/pricing/
- Cloudflare R2 S3 API compatibility: https://developers.cloudflare.com/r2/api/s3/api/
- Cloudflare R2 Presigned URLs: https://developers.cloudflare.com/r2/api/s3/presigned-urls/
- Flysystem S3 adapter: https://github.com/thephpleague/flysystem-aws-s3-v3/blob/3.x/AwsS3V3Adapter.php
- Flysystem S3 visibility converter: https://github.com/thephpleague/flysystem-aws-s3-v3/blob/3.x/PortableVisibilityConverter.php

## 12. الملفات الداخلية التي تمت مراجعتها

- \`phases/DECISIONS.md\` — D-050 إلى D-055.
- \`phases/USER_RULES_AND_CONSTRAINTS.md\`.
- \`phases/MASTER_PLAN.md\` و\`phases/README.md\`.
- \`phases/reports/PROVIDER-INDEPENDENCE-STAGE1-AUDIT-2026-12-01.md\`.
- \`phases/PHASE-12A-PRIVATE-MEDIA-OBJECT-MIGRATION-AND-INTEGRITY.md\`.
- \`app/Contracts/Storage/PrivateObjectStorage.php\`.
- \`app/Services/Storage/FilesystemPrivateObjectStorage.php\`.
- \`app/Providers/AppServiceProvider.php\`.
- \`app/Http/Controllers/Api/UserMediaController.php\`.
- \`config/filesystems.php\` و\`config/database.php\` و\`.env.example\`.
- \`tests/Feature/PrivateObjectStorageTest.php\` و\`tests/Integration/S3PrivateObjectStorageTest.php\`.
- \`composer.json\` و\`infra/opentofu/contracts/PLATFORM-MODULE-CONTRACTS.md\`.

---
**الخلاصة:** Render + Neon + R2 هو الاختيار المعماري المرشح حالياً من ناحية تقسيم المسؤوليات والتكلفة وقابلية النقل. لكن التشغيل الإنتاجي المجاني على Render غير مقبول، وتكامل R2 يحتاج معالجة ACL، وتنزيل الملفات يحتاج تقليل مرور البيانات والذاكرة عبر API. لا يوجد دليل حتى الآن على 1,000 مستخدم متزامن؛ يجب إثبات السعة باختبار Staging معزول.
