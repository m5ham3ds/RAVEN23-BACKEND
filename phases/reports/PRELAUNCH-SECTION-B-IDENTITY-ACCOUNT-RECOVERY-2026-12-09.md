# تقرير تقدم القسم B — الهوية واستعادة الحساب

**التاريخ:** 9 ديسمبر 2026  
**المستودع:** `m5ham3ds/RAVEN23-BACKEND`  
**الفرع:** `main` فقط  
**الحالة:** ACCEPTED — Backend-neutral code/CI slice accepted on 10 December 2026; Firebase exchange/provider-dependent identity policy remains DEFERRED_BY_OWNER.

## 1. ما تم تدقيقه قبل التنفيذ

- Email/password registration/login وemail verification وpassword recovery وdevice/session revocation موجودة ومغطاة باختبارات SQLite وPostgreSQL.
- Notifications تستخدم encrypted transactional outbox، وتدعم retry/dead-letter وlocal array mail sink؛ هذا لا يثبت SMTP delivery.
- Google verifier مخصص لـGoogle ID tokens ويتحقق من audience عبر Google client؛ لا يجوز إعادة استخدامه لـFirebase Secure Token.
- Google account flow يرفض الاستيلاء الصامت على حساب password، ويمنع التخلص من guest account الذي لا يزال يملك private media.
- `POST /api/v1/auth/firebase/exchange` غير موجود؛ عقد Firebase exchange يبقى design-only إلى حين قرارات الهوية المطلوبة.

## 2. تحسينات Backend المسموح بها دون مزود خارجي

- تشديد `authMailReady()` لقبول HTTPS أو `raven23://` فقط مع host، ورفض URLs التي تحتوي userinfo أو fragment أو محارف تحكم/مسافات.
- معالجة فشل اعتماد Google verification كفشل مؤقت قابل لإعادة المحاولة: HTTP 503 مع `Retry-After: 30`، مع logging آمن لا يتضمن token أو email أو identity claims.
- إضافة اختبارات regression تثبت أن mail disabled أو action URL غير آمن لا ينشئ outbox أو verification token ولا يرسل queue job.
- إضافة اختبار لقبول deep-link صحيح، وتعارض Google subject/email، وتجاهل أي UID/email/google_id يرسله العميل لصالح claims التي يعيدها verifier الموثوق.

## 3. القرارات والاختبارات الخارجية المؤجلة

وفق D-050/D-051 و`PHASE-12A-FIREBASE-SESSION-EXCHANGE-CONTRACT.md` لا ينفذ الآن:
- اختيار Firebase project/tenant أو اعتماد Firebase كمصدر هوية legacy.
- بناء UID mapping schema أو migration أو exchange route.
- تحديد unknown-user create/link policy أو email-match behavior.
- اختيار آلية disabled/revoked user checks أو credentials الخاصة بها.
- تفعيل مزود بريد أو تغيير Google OAuth client IDs أو اختبار Android حقيقي.
- إرسال mail أو ربط staging بمزود خارجي.

لا يوجد email auto-linking، ولا guest/account merge جديد، ولا Firebase SDK أو credentials أو secrets.

## 4. بوابة القبول

تم استيفاء بوابة القسم B للجزء المحايد على SHA `05f7af0f3f1254f488bca87fe95f4f3cc2a5cf4e`: Docker #759 وSecurity #505 وAuthentication #381 وPint #503 كلها SUCCESS على الالتزام نفسه. لا يغير ذلك حالة Phase04 العامة PARTIAL أو البنود Firebase/Google Android/mail provider الحقيقية التي تظل WAITING_EXTERNAL/DEFERRED_BY_OWNER.


## تصحيح نتيجة CI الأولية — fixture isolation

- فشل Authentication run #373 في اختبار `auth_mail_fails_closed_when_disabled_or_action_url_is_unsafe` لأن مصفوفة الروابط كانت تنفذ عدة عمليات تسجيل من IP واحد، فتداخلت مع حد التسجيل الحالي وأعادت HTTP 429.
- بقية AuthLifecycleTest اجتازت (26 passed / 221 assertions)، بما فيها اختبارات Google الجديدة وdeep-link الصحيح.
- التعديل النهائي خفّض طلبات التسجيل الفعلية في الاختبار إلى حالتين فقط، ويختبر باقي صيغ الروابط مباشرة عبر validator نفسه. لم يتم تغيير حدود rate-limit في التطبيق أو الإعداد الافتراضي.
- إعادة CI على الالتزام الإصلاحي مطلوبة قبل قبول القسم B.


## تصحيح تحقق التنسيق — 9 ديسمبر 2026

- تشغيل Docker #753 نجح في بناء بيئة الإنتاج وتشغيل 188 Feature tests / 2062 assertions واختباري S3Mock / 13 assertions؛ لكنه توقف عند خطوة Pint الداخلية.
- Pint #497 حدد ملف `AuthLifecycleTest.php` فقط، بسبب قاعدة `class_definition` واستخدام أسماء fully-qualified داخل الملف.
- جرى تصحيح صياغة anonymous class وإضافة imports صريحة لـ`AuthController` و`ReflectionMethod` و`RuntimeException` لتتوافق مع أسلوب Laravel Pint. لم يتغير سلوك التطبيق أو rate-limit.
- يلزم إعادة Docker/Pint وSecurity/Authentication على SHA الإصلاح قبل قبول القسم B.

## إغلاق شريحة Backend-neutral — 10 ديسمبر 2026

- SHA: 05f7af0f3f1254f488bca87fe95f4f3cc2a5cf4e.
- Docker #759: [run](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/48420690219) — SUCCESS.
- Security #505: [run](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/48420690142) — SUCCESS.
- Authentication #381: [run](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/48420690336) — SUCCESS.
- Pint #503: [run](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/48420690349) — SUCCESS.
- SQLite Feature suite: 188 passed / 2,070 assertions. Authentication run tested SQLite and restricted-role PostgreSQL lifecycle successfully.
- اختبار verifier يسمح بإعادة الاستخدام في تسجيل الدخول المتكرر؛ اختبار outage يثبت 503/no session. التغييرات لم تعدل rate-limit ولا منطق الجلسات.
- المقبول: auth action URL fail-closed، retryable Google verification dependency outage، verified-claims/identity conflict guards واختبارات regression.
- المؤجل: Firebase exchange/UID mapping/account-link policy، Google Android E2E، mail provider/delivery، secrets وstaging. لا OAuth config/provider change ولا رسائل حقيقية.
- تقارير section C مستقلة في PRELAUNCH-SECTION-C-DATABASE-MIGRATION-INTEGRITY-2026-12-10.md؛ القسم D هو المسار النشط التالي.
