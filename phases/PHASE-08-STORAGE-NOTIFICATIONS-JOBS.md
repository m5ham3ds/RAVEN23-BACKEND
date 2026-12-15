# المرحلة 08 — تخزين الملفات والإشعارات والمهام الخلفية

**الحالة:** IN_PROGRESS — 08A–08L backend-neutral code/CI accepted؛ آخر exact-SHA CI revalidation على `099367ad85711b8990a842a943fc645b215c111c` (Docker #780, Security #526, Authentication #402, Pint #524 all SUCCESS). 08M static audit complete; تبقى real storage/mail/Push provider staging وnative delivery/idempotency وسياسات retention/cost مفتوحة؛ الإرسال الخارجي معطل ولا يوجد bucket حقيقي.  
**الاعتماديات:** 02 و03 و05 COMPLETE؛ Phase04 PARTIAL في تكامل البريد/Google الخارجي. تسمح الاعتمادية الحالية بتطوير queue abstraction وإبقاء الإرسال معطلاً إلى حين staging/provider approval.

## الهدف
إضافة خدمات الملفات والرسائل والمهام الخلفية عبر واجهات قابلة لاستبدال المزود.

## العمل
1. تعريف Storage interface واختيار مسار S3-compatible دون ربط domain logic بـ AWS SDK مباشرة.
2. تخزين صور الحساب والملفات الصغيرة فقط وفق سياسة أنواع/أحجام وMIME validation.
3. استخدام signed URLs أو upload authorization محدود العمر؛ منع جعل الحاويات عامة افتراضيًا.
4. حفظ metadata والملكية في PostgreSQL، أما bytes فتكون في object storage.
5. تعريف mail interface ورسائل verification/reset بقوالب قابلة للاختبار.
6. تعريف push notification adapter مع التحقق من توافق FCM مع تطبيق RAVEN23 قبل تفعيله.
7. إنشاء queue workers للمهام التي تحتاج معالجة خلفية، مع retries وdead-letter/failure tracking.
8. جعل كل jobs قابلة لإعادة المحاولة دون إرسال/تحديث مكرر.
9. حماية حذف الملفات من حذف ملف يخص مستخدمًا آخر، وتوفير orphan cleanup آمن.
10. وضع قواعد retention وlimits والتكلفة والتخزين المؤقت.

## معايير القبول
- storage يعمل عبر adapter اختباري وS3-compatible test/staging.
- صلاحيات الوصول للملفات خاصة ومحدودة.
- mail verification/reset يمكن اختباره باستخدام mail sink قبل تفعيل مزود حقيقي.
- Jobs retry-safe وتظهر أسباب الفشل دون كشف الأسرار.
- حذف/تصدير حساب المستخدم يتعامل مع الملفات وفق سياسة واضحة.
- لا تخزن ملفات الفيديو على قرص EC2.

## اعتماديات خارجية
اختيار مزود البريد/الإشعارات، credentials، domain/DNS وAWS account قد تبقى WAITING_EXTERNAL. لا تشترِ خدمة أو تنشئ موارد مدفوعة تلقائيًا.


## التنفيذ المثبت على main — 23 نوفمبر 2026

### شريحة 08A — Mail notifications وdatabase queue

- `EmailVerificationNotification` و`PasswordResetNotification` تطبقان `ShouldQueue` و`ShouldBeEncrypted`.
- توضع الرسائل على queue باسم `mail` وتُرسل بعد commit لتجنب إرسال رابط يشير إلى تغيير لم يُثبت في قاعدة البيانات.
- حدود المهمة: 5 attempts، وtimeout خاص بالإشعار 30 ثانية، و3 max exceptions، وfail-on-timeout؛ backoff `[10, 30, 90, 180]` ثانية، وretry deadline ثابت بعد 20 دقيقة من إنشاء الإشعار.
- يستخدم Laravel database queue الموجود بالفعل (`jobs`, `job_batches`, `failed_jobs`)؛ لم تُضف migration أو schema جديداً لهذه الشريحة.
- أضيف `docker/queue-worker.sh` كعملية منفصلة داخل صورة runtime. افتراضاته: queues `mail,default`، sleep 3s، tries 5، timeout 45s، max-time 3600s، memory 128MB.
- يرفض العامل `sync/null` ويشترط أن يكون `QUEUE_TIMEOUT < DB_QUEUE_RETRY_AFTER` عند استخدام database driver؛ القيم النموذجية 45 و90 ثانية.
- اختبارات `QueuedNotificationsTest` تفحص queue dispatch والتشفير وafter-commit وqueue name وbackoff والـretry deadline؛ كما تختبر rendering لقوالب البريد وتشغيل عامل قاعدة البيانات مرة واحدة عبر mailer محلي `array` وتسجيل الفشل النهائي في `failed_jobs`.
- Docker CI يفحص shell syntax ويشغّل حالات رفض timeout/retry_after المتعارضة وsync queue.

### CI proof على SHA `dd861fa9afd6f876ff300f65aae58a35b16f3112`

| Gate | Run | Result |
|---|---:|---|
| Docker Validation | [45204060525](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45204060525) | SUCCESS — 92 Feature / 1,046 assertions؛ 12 PostgreSQL / 265 assertions |
| Authentication Regression | [45204060572](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45204060572) | SUCCESS — 20 SQLite / 151 assertions؛ 4 PostgreSQL / 99 assertions |
| Pint Format | [45204060578](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45204060578) | SUCCESS |
| Security Scans | [45204060417](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45204060417) | SUCCESS؛ Gitleaks/Trivy، وصورة الإنتاج Clean في ملخص Trivy |

### حدود ما تم إثباته

- اختبارات dispatch تستخدم Laravel Queue fake، مع اختبار مستقل يشغّل `queue:work --once` على قاعدة البيانات ويرسل الرسالة إلى mailer محلي `array`؛ لم يُختبر SMTP خارجي.
- لم يُضبط provider أو domain/DNS أو credential؛ `RAVEN23_AUTH_MAIL_ENABLED=false` و`MAIL_MAILER=log` ما زالا كما هما.
- لم يُختبر توصيل البريد الحقيقي أو الرسائل في تطبيق Android.
- لم يُنفذ S3-compatible storage adapter أو private object authorization أو metadata/ownership API.
- لم يُنفذ FCM push adapter؛ يجب مطابقة عقد Flutter أولاً.
- لم تُغلق idempotency عند حالة SMTP accepted ثم worker crash؛ التوصيل الخارجي يبقى at-least-once ما لم يضف provider-specific idempotency/outbox.

### المتبقي في Phase08

1. تعريف Storage contract وS3-compatible test adapter دون ربط domain بـAWS SDK.
2. رفع صور الحساب والملفات الصغيرة بحدود size/MIME/content validation وتوقيع محدود العمر.
3. metadata/owner access في PostgreSQL، private bucket/container افتراضياً، وownership-safe delete/orphan cleanup.
4. Mail sink tests لقوالب الرسائل وrendered action URLs؛ ثم provider/staging integration بعد اختيار المزود والموافقة.
5. Push adapter بعد مطابقة FCM/OneSignal مع تطبيق RAVEN23، دون تفعيل مزود أو سر قبل الموافقة.
6. worker execution/retry/dead-letter integration test باستخدام fake provider، ثم قياس التشغيل.
7. سياسات retention وlimits والتكلفة وبيانات account export/delete للملفات.

**الحالة:** Phase08 IN_PROGRESS، وهذه الشريحة لا تعني أن التخزين أو push أو البريد الخارجي جاهز للإنتاج.


### شريحة 08B — عقد التخزين الخاص المستقل عن المزود

- أضيف عقد PrivateObjectStorage بعمليات put/get/exists/delete فقط؛ لا يسرّب تفاصيل AWS أو HTTP أو provider إلى منطق المجال.
- أضيف FilesystemPrivateObjectStorage فوق Illuminate Contracts Filesystem، ولذلك يمكن استخدامه مع Laravel local أو أي disk متوافق مثل S3 بعد تثبيت driver المطلوب.
- رُبط العقد في AppServiceProvider عبر RAVEN23_PRIVATE_STORAGE_DISK، والافتراضي disk منفصل private_media بمجلد خاص غير منشور وvisibility=private؛ بقي FILESYSTEM_DISK=local وعقد Flutter photo_url دون تغيير.
- يرفض adapter مفاتيح فارغة أو traversal (./..) أو فواصل مزدوجة أو محارف غير مسموح بها، ويفرض private visibility في الكتابة، ويرفع استثناءً عند فشل التخزين/القراءة/الحذف.
- أضيف PrivateObjectStorageTest لاختبار binding والكتابة والقراءة والوجود والحذف والرفض الآمن للمفاتيح غير الصالحة باستخدام Storage::fake.
- لا توجد حزمة league/flysystem-aws-s3-v3 أو AWS SDK في composer.lock حالياً؛ لذلك لم يتم تفعيل disk S3 أو إضافة مفاتيح/اعتمادات خارجية. هذا يثبت حدود العقد وسلوكه على adapter محلي اختباري فقط، وليس اختبار اتصال S3 حقيقي.

### ما لم يدخل بعد في 08B

- لا يوجد upload endpoint أو قبول ملفات من المستخدم حتى الآن.
- لا يوجد جدول metadata/ownership أو signed URL أو authorization للتنزيل.
- لا يوجد profile-photo migration أو تغيير إلى photo_url؛ الحقل القديم متوافق كما هو.
- لا يوجد S3 credentials أو bucket أو تكاليف أو موارد cloud تم إنشاؤها.


## آخر نقطة تنفيذ موثقة — 24 نوفمبر 2026

### 08C — رفع الملفات وmetadata والحصة الاختيارية

- أضيف `UserMedia` وmigration `2026_11_23_000014_create_user_media_table` مع UUID metadata وowner FK وchecksum SHA-256.
- `POST /api/v1/user/media` محمي بـSanctum. الصور المقبولة JPEG/PNG/WebP بحد 5 MiB وأبعاد أقصى 4096×4096؛ المرفقات PDF/TXT بحد 10 MiB. يتم التحقق من MIME من المحتوى، وتوليد object key على الخادم.
- `GET /api/v1/user/media/{media}` و`DELETE /api/v1/user/media/{media}` يفرضان ملكية المستخدم. تنزيل الصورة inline والمرفق attachment، مع private/no-store وnosniff.
- مسار temporary signed download هو `GET /api/v1/user/media/{owner}/{media}/temporary`; TTL الافتراضي 5 دقائق وبحد أقصى 15، ولا يحتاج Bearer لكنه يثبت توقيع الرابط ومالكه وانتهاء صلاحيته.
- حذف الملف وجدولة cleanup بعد حذف الحساب يستخدمان `DeletePrivateObjectJob` المشفر، بعد commit، مع retry/backoff؛ ويظل حذف metadata owner-scoped.
- export يتضمن metadata ورابط تنزيل محميًا ولا يكشف object keys. لم يُكسر عقد `photo_url` القديم ولم تُغيّر ملفات الفيديو إلى تخزين التطبيق.
- الحصة الاختيارية عبر `RAVEN23_USER_MEDIA_QUOTA_BYTES`؛ القيمة الافتراضية 0 تعني غير محدود. يتم قفل سجل الحساب داخل transaction قبل احتساب usage والكتابة حتى لا تتجاوز الرفعات المتزامنة الحصة عند تفعيلها.

### 08D — كشف الملفات اليتيمة وتنظيفها

- أضيف `PrivateObjectStorage::listObjects()` كـiterable streaming فوق Flysystem listing لتجنب تحميل قائمة التخزين بالكامل إلى الذاكرة.
- الأمر `php artisan media:cleanup-orphans` يعمل dry-run افتراضيًا ويعرض عدد العناصر المرشحة دون طباعة مسارات الملفات.
- `--apply` وحده غير كافٍ: يجب أيضًا تفعيل `RAVEN23_PRIVATE_MEDIA_ORPHAN_CLEANUP_ENABLED=true` صراحةً. عندها فقط تُرسل jobs للحذف؛ لا ينفذ الأمر حذف bytes مباشرة.
- لا يُفحص إلا المسار `users/{id}/media/{uuid}.{jpg|jpeg|png|webp|pdf|txt}`، وتُستبعد objects الأحدث من فترة السماح. الافتراضي 7 أيام والحد الأدنى يوم واحد.
- الحد الافتراضي 500 orphan لكل تشغيل، ويمكن تقليله أو زيادته حتى 5000. الاستعلام عن metadata يتم على دفعات 250 object.
- الجدولة اليومية 03:30 و`withoutOverlapping` تُسجل فقط إذا كان التفعيل الصريح صحيحًا؛ الإعداد الافتراضي في `.env.example` هو false.

### إثبات CI على SHA `f4a64407b3c5ca5b8de72def9e7e13009eca57d0`

| Gate | Run | النتيجة |
|---|---:|---|
| Docker Validation | [45288019564](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45288019564) | SUCCESS — SQLite Feature 109 tests / 1,196 assertions؛ PostgreSQL Integration 15 tests / 295 assertions |
| Authentication Regression | [45288019611](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45288019611) | SUCCESS |
| Pint Format | [45288020088](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45288020088) | SUCCESS |
| Security Scans | [45288019627](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45288019627) | SUCCESS — Gitleaks/Trivy وصورة الإنتاج؛ لا نتائج HIGH/CRITICAL قابلة للإصلاح |

### ما بقي مفتوحًا في Phase08

1. S3-compatible adapter/integration اختبار حقيقي على خدمة اختبار مؤقتة مثل MinIO أو staging؛ لم يُثبت اتصال S3 ولا تُوجد AWS credentials أو bucket.
2. اختيار مزود mail حقيقي وعنوان action/deep link وإجراء staging verification/reset. `RAVEN23_AUTH_MAIL_ENABLED=false` ما زال يمنع الإرسال الخارجي.
3. مطابقة Flutter push contract ثم إضافة adapter واختبارات FCM/OneSignal دون تفعيل أسرار أو provider غير معتمد.
4. تصميم outbox/idempotency لحالة قبول SMTP ثم تعطل worker، واختبار تسليم at-least-once.
5. اعتماد سياسة retention والسعة والتكلفة. الحصة ما زالت غير محدودة افتراضيًا، والتنظيف معطل افتراضيًا؛ لم تُحذف ملفات فعلية في CI.

**المرحلة 08 تبقى IN_PROGRESS.** نجاح هذه الشرائح لا يعني جاهزية S3 أو البريد أو push للإنتاج.


### 08E — Transactional notification outbox and idempotent recovery (24 November 2026)

- Added `notification_outbox` with UUID records, a unique HMAC-SHA-256 idempotency key, Laravel-Crypt encrypted JSON payload, notification type, delivery state, attempts, availability/dispatch/claim/sent timestamps, and a sanitized last-error class.
- Email verification token persistence and the matching outbox event now share one database transaction; queue dispatch is registered with `DB::afterCommit`. Password reset notifications are routed through the same outbox.
- Added encrypted `DeliverNotificationOutboxJob` with a 60-second claim lease, bounded attempts/backoff, terminal failure state, and safe skip behavior for already sent/failed records.
- Added the `notifications:outbox-dispatch` relay, scheduled every minute. It repairs pending events whose queue dispatch was lost and recovers expired processing claims while leaving active claims untouched.
- The tests cover duplicate business events, encrypted tokens, local mail sink delivery, crash/replay with a stable idempotency key, stale queue dispatch, expired-lease recovery, and active-claim exclusion on SQLite and PostgreSQL.
- The default mail transport adds `X-RAVEN23-Idempotency-Key`; generic SMTP is not required to deduplicate this header. Provider-enforced exactly-once delivery remains unavailable until a selected provider's native idempotency mechanism is integrated.

### S3-compatible integration evidence

- Composer locks `league/flysystem-aws-s3-v3` and its AWS SDK dependency.
- Docker CI runs the private storage contract through Laravel/Flysystem against a disposable Adobe S3Mock service and verifies put/get/private visibility/list/delete/idempotent delete. This is an emulator test, not a real provider staging test.

### CI proof — SHA `8f34a0b0b725eb6704149154e2558eed81bc497f`

| Gate | Run | Result |
|---|---:|---|
| Docker Validation | [45296772477](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45296772477) | SUCCESS — SQLite Feature 113/1,232; PostgreSQL Integration 18/311; S3Mock 1/8; runtime/least-privilege PASS |
| Authentication Regression | [45296772381](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45296772381) | SUCCESS — SQLite 20/172; PostgreSQL 4/99 |
| Pint Format | [45296772496](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45296772496) | SUCCESS |
| Security Scans | [45296772309](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45296772309) | SUCCESS — Gitleaks/Trivy/production image and fixable HIGH/CRITICAL gates PASS |

### Remaining Phase08 acceptance items

1. Real S3-compatible provider/staging verification with test credentials after provider selection; no bucket, AWS credentials or paid cloud resource exists.
2. External mail provider selection, provider-native idempotency support, action/deep-link staging verification; delivery remains disabled.
3. Flutter push contract review and an approved provider adapter/test; no FCM/OneSignal secret or external push has been used.
4. Retention, quota/capacity, cost and outbox audit-retention policy approval.

**Phase08 remains IN_PROGRESS.** The local emulator and fake mail transport do not establish production provider readiness.

### 08F — Push subscription registration and secure ownership (24 November 2026)

#### عقد Flutter الذي تمت مطابقته

- POST /api/v1/devices/register يستقبل fcm_token وplatform وapp_version.
- POST /api/v1/push/subscriptions يستقبل subscription_id (OneSignal UUID) وplatform وapp_version.
- DELETE /api/v1/push/subscriptions/{subscriptionId} يلغي اشتراك OneSignal الخاص بالحساب المصادق.
- تمت مطابقة الحقول والمسارات مع DeviceRepository في Flutter بدل اختراع عقد جديد.

#### التنفيذ والأمان

- migration 2026_11_24_000015_create_user_push_subscriptions_table.php تنشئ جدول user_push_subscriptions مع FK cascade إلى المستخدم وفهارس provider/token hash.
- UserPushSubscription يستخدم Laravel encrypted cast لحقل token؛ لا يخزن token في عمود index مكشوف.
- token_hash هو HMAC-SHA-256 مع provider namespace ومفتاح التطبيق، ويستخدم للبحث الفريد ومنع ازدواج تسجيل الرمز.
- التسجيل idempotent على (provider, token_hash)، ويحدّث owner الحالي عند تسجيل نفس token من حساب آخر؛ الإلغاء OneSignal owner-scoped وإعادته idempotent.
- اختبارات Feature وPostgreSQL تغطي التشفير، FCM/OneSignal registration، duplicate registration، نقل الملكية بين حسابين، منع الحساب السابق من الإلغاء، cascade عند حذف الحساب، ورفض token غير صالح أو طلب غير مصادق.

#### حدود الشريحة

- هذه الشريحة تضيف تسجيل/تخزين الاشتراكات فقط؛ لا تحتوي على sender adapter أو push delivery أو إثبات وصول إشعار إلى Android/TV.
- لم تتم إضافة FCM/OneSignal credentials أو تفعيل provider خارجي. الاختبارات تستخدم tokens اصطناعية.
- تبقى موافقة اختيار provider/credentials/staging شرطًا منفصلاً قبل إرسال Push حقيقي.

### CI proof — SHA df390286cbe2170d4b18a96dad06835379091019

| Gate | Run | Result |
|---|---:|---|
| Docker Validation | [45320144852](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45320144852) | SUCCESS — SQLite Feature 118/1,332; PostgreSQL Integration 21 passed/394 assertions, 1 skipped; S3Mock 1/8 |
| Authentication Regression | [45320144671](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45320144671) | SUCCESS |
| Pint Format | [45320144645](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45320144645) | SUCCESS |
| Security Scans | [45320144702](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45320144702) | SUCCESS |

### Remaining Phase08 acceptance items

1. Real S3-compatible provider/staging verification with approved test credentials; no bucket or paid resource created.
2. Select real mail provider and verify action/deep-link delivery; integrate provider-native idempotency before claiming exactly-once delivery. Mail remains disabled in sample config.
3. Select and approve push provider, add sender adapter and staging/device delivery tests; do not infer that subscription storage proves delivery.
4. Approve retention, quota/capacity, cost, and outbox audit-retention policy.

**Phase08 remains IN_PROGRESS.**


### Latest verification — SHA `f0b9823c2ab5dba2ddcc9b92600abe6ac1476c19`

- Backend CI الأربع ناجحة على هذا الرأس؛ Docker/PostgreSQL integration suite تضم Push subscription tests ضمن 22 اختبارًا ناجحًا و417 assertion.
- يثبت هذا التسجيل المشفر والـHMAC idempotency ونقل/حصر الملكية. لا يثبت sender أو وصول إشعار حقيقي؛ لا provider credentials أو production/staging delivery جرى استخدامها.


### 08G — Provider-neutral push outbox and safe queue contract (24 November 2026)

- أضيف `PushNotificationTransport` كعقد لا يعتمد على FCM أو OneSignal SDK؛ الـbinding الافتراضي هو `DisabledPushNotificationTransport`.
- أضيف `NotificationOutboxService::queuePush()` لإنشاء رسالة مشفرة لكل اشتراك مملوك للحساب الحالي، وبحسب provider مختار، مع HMAC idempotency key ثابت لكل (user, subscription, event).
- يضمّن encrypted payload provider وsubscription ID والرسالة؛ يضمن ذلك ألا تُحوّل الأحداث القديمة إلى مزود آخر عند تغيير الإعداد بعد enqueue.
- يرسل Outbox إلى queue منفصل `push`; عامل التشغيل الافتراضي يستمع إلى `mail,push,default`.
- أضيف worker guard: عند تفعيل `RAVEN23_PUSH_ENABLED` يجب أن تحتوي `QUEUE_WORKER_QUEUES` على `push` وإلا يخرج العامل بخطأ واضح. القيم الافتراضية `RAVEN23_PUSH_ENABLED=false` و`RAVEN23_PUSH_PROVIDER=none`.
- يتم التحقق وقت التنفيذ من أن الاشتراك ما زال موجودًا وتحت مالك الرسالة قبل استدعاء adapter؛ الاشتراك المحذوف لا يستقبل رسالة queued لاحقة.

### 08H — Read-only notification outbox health summary (24 November 2026)

- أضيف Artisan command: `php artisan notifications:outbox-status`، و`--json` لإخراج machine-readable.
- يعرض aggregate counts حسب النوع والحالة، pending due/scheduled، processing، expired claims، failed، sent، وعمر أقدم pending due.
- لا يعرض user IDs/emails، tokens، payload، idempotency keys أو error detail. Feature وPostgreSQL tests تؤكد aggregate counts واستبعاد الحقول الخاصة.

### 08I — Preserve due push events while delivery is disabled (24 November 2026)

- يفحص Outbox relay مفتاح `RAVEN23_PUSH_ENABLED` قبل إعادة جدولة أي `push_delivery` event.
- عند التعطيل لا يضيف job أخرى ولا يغيّر `last_dispatched_at` أو حالة السجل؛ يبقى الحدث pending حتى إعادة تفعيل معتمدة.
- يوجد Feature regression test يثبت توقف dispatch مع بقاء event محفوظًا وعدم تضاعف وظائف push في queue fake.

### Final CI evidence — Backend SHA `1d354f7e57ee3b5c03ee003f0fb2dbc1eff78ca3`

| Gate | Run | Result |
|---|---:|---|
| Docker Validation | [45411252479](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45411252479) | SUCCESS — SQLite Feature 125 / 1,382 assertions؛ PostgreSQL Integration 24 / 493 assertions، 1 optional skip؛ S3Mock 1 / 8 |
| Authentication Regression | [45411252843](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45411252843) | SUCCESS |
| Pint Format | [45411252483](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45411252483) | SUCCESS |
| Security Scans | [45411252485](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45411252485) | SUCCESS |

Docker strict Pint، queue-worker guards، PostgreSQL least-privilege، separate migration role، web liveness دون DB، readiness، non-root runtime وPHP asset blocking جميعها PASS.

### Phase08 remaining acceptance — WAITING_EXTERNAL

1. Real S3-compatible staging/provider verification بعد اختيار حساب ومفاتيح اختبار معتمدة؛ S3Mock لا يثبت اتصال مزود فعلي.
2. Mail provider selection، action/deep-link staging verification وprovider-native idempotency. الإرسال يبقى disabled حتى اعتماد المزود.
3. اختيار FCM أو OneSignal وتركيب sender adapter حقيقي واختبار وصول على Android/TV. لا credentials أو رسائل خارجية مستخدمة.
4. اعتماد retention، quota/capacity، cost وoutbox audit-retention policy.

**Phase08 remains IN_PROGRESS.** لا تتخطى Phase09؛ تبقى WAITING_EXTERNAL لقرارات الخطط والأسعار والاستحقاقات ومزود الدفع.


### 08J — تأجيل اختيار مزود Push بقرار المستخدم (24 نوفمبر 2026)

- تم إنشاء `phases/PUSH-PROVIDER-SELECTION-DEFERRED.md` تنفيذًا لتوجيه المستخدم: اختيار FCM أو OneSignal مؤجل إلى ما بعد اكتمال بقية نطاق Backend (09–13).
- لم يُعتمد أي مزود، وتبقى `RAVEN23_PUSH_ENABLED=false` والـbinding الافتراضي DisabledPushNotificationTransport.
- يُسمح باستمرار المراحل الخلفية المستقلة عن اختيار Push؛ لا تُعاد شرائح 08G–08I.
- Phase08 تبقى IN_PROGRESS لأن اختبار المزود الحقيقي وS3/mail staging وسياسات retention/cost لم تُغلق. يُستأنف قرار Push قبل تنفيذ sender adapter والتفعيل الفعلي.

### 08K — Database queue worker retry and terminal dead-letter proof (26 November 2026)

- أضيف `TransientFailingNotificationOutboxTransportFake` لاختبار فشل نقل متكرر دون FCM أو OneSignal أو SMTP حقيقي.
- يشغّل الاختبار Laravel database queue worker فعليًا عبر `queue:work --once`، وليس استدعاء الدالة مباشرة فقط.
- بعد أول وثاني failure يبقى سجل `notification_outbox` pending مع ارتفاع attempts، ويعاد تشغيل العامل بعد تجاوز backoff دون sleep فعلي في CI.
- بعد ثلاث استثناءات متتالية يصل السجل إلى `status=failed`، ويختفي job من queue وتُسجل terminal failure في `failed_jobs`.
- يتحقق الاختبار من ثبات HMAC idempotency key بين جميع المحاولات ومن عدم وجود token plaintext في failed job payload.
- focused suite: 16 tests / 119 assertions. Full Docker SQLite suite على SHA `1e79bb3591ca721fb824c4b498dbef5990c145aa`: 151 passed / 1,719 assertions؛ PostgreSQL 31 passed / 546 assertions مع optional skip واحد؛ S3Mock 1 / 8.
- اختبارات Auth: SQLite 20 / 172 وPostgreSQL 4 / 99. Pint وSecurity وDocker جميعها SUCCESS على SHA نفسه.
- لا يثبت الاختبار إرسال provider حقيقي أو exactly-once خارجي؛ إنه يثبت استعادة queue والفشل النهائي محليًا مع stable idempotency key. تظل Phase08 IN_PROGRESS إلى حين قرارات S3/mail/Push والاحتفاظ والتكلفة.

### معالجة advisories أثناء 08K

- كشف `composer audit` خمس advisories ضمن Symfony HTTP Kernel/Mailer/Routing والعائلة المرتبطة.
- تم تحديث `symfony/http-foundation`, `symfony/http-kernel`, `symfony/mailer`, `symfony/mime`, و`symfony/routing` إلى `v8.1.12` (مع تحديثات lock مرتبطة إضافية).
- أعاد `composer audit` النتيجة: no security vulnerability advisories found. Trivy production image summary: Clean؛ Gitleaks وSecurity workflow نجحا.

## قرار موحد لتأجيل اختيار مزودي Phase08 — 27 نوفمبر 2026

**الحالة:** IN_PROGRESS — جميع الأعمال المحايدة والاختبارات المحلية تستمر؛ اختيار مزود التخزين والبريد وPush والتكلفة/الاحتفاظ مؤجل إلى ما بعد الانتهاء النهائي من خطة تطوير Backend بالكامل (D-051) بموجب D-050.

- لا تختَر S3-compatible provider أو bucket/region/account أو mail provider أو Push provider (FCM/OneSignal) الآن.
- لا تضف sender adapter أو provider SDK أو credentials أو secrets أو bucket أو موارد مدفوعة أو ترسل رسالة/Push حقيقيًا.
- استمر في تطوير `PrivateObjectStorage` و`NotificationOutboxTransport` و`PushNotificationTransport` والعقود والـidempotency والـretry/dead-letter وسياسات الفشل التي لا تعتمد على مزود.
- استمر في الاختبارات على SQLite/PostgreSQL المؤقتة وS3Mock وfake transports؛ لا تقدمها كدليل على staging حقيقي.
- تبقى الافتراضات الآمنة: `RAVEN23_PRIVATE_STORAGE_DISK=local`، `RAVEN23_PUSH_ENABLED=false`، `RAVEN23_PUSH_PROVIDER=none`، وmail delivery disabled.
- تؤجل قرارات retention/quota/capacity/egress/cost النهائية حتى تتحدد متطلبات الخدمة ومزودها بعد أعمال التطوير.

لا تُغلق Phase08 قبل اختبار provider staging/device الحقيقي واعتماد السياسات. هذا التأجيل لا يمنع بناء بقية Backend ولا يوقف Phase09 أو 10 على مستوى الكود والـCI.

## D-051 — توقيت إعادة فتح القرار بعد نهاية الخطة كاملة

لا يُطلب اختيار أي مزود أو منطقة أو خطة أو تكلفة عند إنهاء هذه المرحلة منفردة. جميع اختيارات المزودين تُؤجل إلى ما بعد الانتهاء النهائي من خطة تطوير Backend بالكامل. حتى ذلك الوقت يستمر العمل المحايد الذي لا يحتاج مزودًا، وتبقى معايير القبول التي تستلزم مزودًا حقيقيًا أو staging/device delivery مؤجلة ولا تُسجل COMPLETE. راجع phases/DECISIONS.md (D-050 وD-051).


### 08L — Private media streaming and ACL-independent S3-compatible storage (9 December 2026)

**الحالة:** IN_PROGRESS — implementation submitted; exact-SHA CI acceptance pending.

- توسع عقد `PrivateObjectStorage` بعمليتي `putStream` و`getStream`، مع الحفاظ على `put/get` للتوافق مع manifest/migration verifier الحالي.
- يستخدم local private disk عمليات Flysystem writeStream/readStream مع `visibility=private`.
- أضيف `S3CompatiblePrivateObjectStorage` منفصل؛ لا يرسل `ACL` في PutObject ولا يستدعي GetObjectAcl/PutObjectAcl. تعتمد خصوصية المزود على سياسة bucket/account private وعلى owner-scoped API.
- تحول رفع UserMedia إلى فتح ملف الرفع كـstream وحساب SHA-256 عبر hash_file، بدلاً من قراءة الملف كاملاً في string.
- تحول التنزيل إلى StreamedResponse مع headers الحالية: private/no-store وnosniff وContent-Length من metadata.
- أضيفت اختبارات stream للقرص المحلي واختبار يثبت غياب ACL في طلب S3 adapter؛ تم تحديث اختبارات S3Mock/PostgreSQL حتى لا تستدعي GetObjectAcl.
- لا route أو migration أو API manifest change في هذه الشريحة؛ يبقى default private disk local، ولا تفعيل لسيرفر S3 تلقائي.
- هذه اختبارات تعاقدية ومحاكية فقط؛ لا تثبت أن أي bucket حقيقي private أو أن R2 staging تم اختباره. ذلك يبقى gated بقرار وموافقة منفصلين.


#### 08L — سجل التحقق الأولي وإجراء إصلاح CI (9 ديسمبر 2026)

- SHA التنفيذ الأول: c4ba7f614929b2c8dc121ae0d97f8bba53ac00d9.
- Docker #748: build واختبارات Feature (183/202 assertions) وS3Mock (2/13 assertions) نجحت؛ فشلت خطوة Pint فقط بسبب تنسيق PrivateObjectStorage.php وAppServiceProvider.php.
- Authentication #370 وSecurity #494: SUCCESS على SHA التنفيذ الأول.
- Pint #492: SUCCESS لكن المراجعة أثبتت أنه ينسّق نسخة مؤقتة ويرفع Artifact من دون --test على المصدر؛ لذلك لم يكن check مانعاً.
- الإجراء: اعتماد تنسيق Pint للملفين، وتحويل workflow Pint إلى فحص pint --test على الملفات المعدلة. لا تغيير في API أو migrations أو مزود التخزين الافتراضي.
- الحالة الحالية: IN_PROGRESS — waiting for exact-SHA CI after remediation. لا تُغلق 08L ولا القسم A قبل نجاح البوابات الأربع على SHA واحد.
- تظل خصوصية أي bucket حقيقي شرطاً مستقلاً لسياسة bucket/account الخاصة؛ لا يثبت S3Mock خصوصية مزود حقيقي.

#### 08L — قبول الكود وCI على SHA موحد (9 ديسمبر 2026)

- تم قبول streaming وS3-compatible no-ACL implementation على SHA `740d21825a7918853908af63a479d64f9e14eeb7`.
- Docker #750 وSecurity #496 وAuthentication #372 وPint #494 — جميعها SUCCESS على SHA نفسه؛ Docker trusted-main release evidence signing نجح.
- لا يثبت S3Mock خصوصية bucket حقيقي أو نجاح مزود خارجي. يبقى private bucket/account policy وprovider staging اختباراً مستقلاً بعد قرار D-050/D-051.
- Phase08 العامة تبقى IN_PROGRESS لبقاء mail/Push real delivery، provider staging، native delivery idempotency، وretention/quota/cost decisions.

### 08M — Notification outbox retention and provider readiness audit (10 December 2026)

- تقرير التدقيق: `phases/reports/PHASE-08M-NOTIFICATION-OUTBOX-RETENTION-AND-PROVIDER-READINESS-2026-12-10.md`.
- تم تأكيد الضوابط القائمة: encrypted payload/HMAC idempotency، transaction + afterCommit، periodic relay، 60s claim lease، bounded attempts/backoff، terminal failed state، encrypted jobs، owner-scoped Push subscription lookup، وaggregate status command بلا PII.
- لا يوجد cleanup/retention job للـnotification_outbox؛ payloads المشفرة تبقى بعد sent/failed. يلزم اعتماد retention windows وسياسة replay/redaction قبل migration أو cleanup implementation.
- `queuePush()` يجلب كل اشتراكات الحساب بـ`get()` ويولّد event/job لكل واحدة؛ لا max per-owner/provider ولا stale subscription expiry policy. يلزم اعتماد حدود وعدد الأجهزة ومدة اعتبارها stale.
- عند إيقاف Push، relay يوقف إعادة dispatch، لكن الوظيفة التي سبق وضعها في الطابور قد تعيد المحاولة ثم تصل إلى failed. الاختبارات لا تغطي نهاية دورة pause/re-enable للوظيفة الموجودة مسبقاً؛ يلزم قرار pause مقابل cancel ثم اختبار دورة كاملة.
- لا يوجد FCM/OneSignal sender adapter نشط: `DisabledPushNotificationTransport` هو binding الافتراضي. لا يكفي تفعيل env flag؛ تبقى القيم `false/none`.
- `authMailReady()` يتحقق من التفعيل وURL syntax ورفض log/array في production، لكنه لا يثبت credentials أو provider reachability/domain verification؛ sample mail remains disabled.
- header `X-RAVEN23-Idempotency-Key` يثبت ثبات المفتاح داخل backend retry، لا exactly-once مع generic SMTP. لا provider-native idempotency أو real mail/device delivery مثبتة.
- `notifications:outbox-status` يعرض aggregate values دون بيانات شخصية، لكن لا توجد alerting rules موثقة لـqueue lag/failed/oldest pending.
- E1 static audit complete؛ Phase08 تبقى IN_PROGRESS حتى قرارات D-050/D-051 وموافقة provider/staging وسياسات retention/fan-out/kill-switch. لم تتغير routes/controllers/schema/migrations أو إعدادات production، ولم يحدث أي إرسال خارجي.
- CI revalidation على SHA `099367ad85711b8990a842a943fc645b215c111c`: Docker #780، Security #526، Authentication #402، Pint #524 — كلها SUCCESS.


### 08N — Notification lifecycle policy and retention implementation accepted — 15 December 2026

- **Accepted SHA:** `d6b8a466803631e84e024062326fdf3214188448`; Docker #841 (32/32), Security #587, Authentication #463 and Pint #585 all SUCCESS on that exact SHA.
- Outbox lifecycle: sent payload redaction at 7 days; failed payload redaction at 30 days; audit row/idempotency retained; pending and processing records excluded from pruning.
- Replay is limited to failed, unredacted payloads within 30 days. Expired or redacted payloads cannot be replayed.
- Push subscriptions: maximum 10 active per user/provider; 90-day inactivity expiry; unknown legacy last_seen_at is preserved conservatively.
- Kill switch: pause, not cancel. A queued/processing Push job returns to pending and clears claim without consuming attempts; relay resumes after re-enable. The test preserves the same idempotency key.
- Bounded cleanup commands are scheduled through Laravel Scheduler. PostgreSQL and SQLite tests exercise policy boundaries.
- Provider boundary unchanged: `DisabledPushNotificationTransport` remains the default, `RAVEN23_PUSH_ENABLED=false`, provider `none`; Mail remains disabled. No real delivery, provider credentials, S3 bucket or production resources were touched.
- **Disposition:** E2 policy/runtime slice ACCEPTED; Phase08 remains IN_PROGRESS until real provider staging/device delivery, native idempotency and Bootstrap/Announcements contracts are separately approved and tested.
