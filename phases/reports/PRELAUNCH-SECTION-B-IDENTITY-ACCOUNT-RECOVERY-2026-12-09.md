# تقرير تقدم القسم B — الهوية واستعادة الحساب

**التاريخ:** 9 ديسمبر 2026  
**المستودع:** `m5ham3ds/RAVEN23-BACKEND`  
**الفرع:** `main` فقط  
**الحالة:** IN_PROGRESS — تنفيذ محايد قيد التحقق؛ Firebase exchange مؤجل بقرار المالك.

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

يلزم نجاح Docker وSecurity وAuthentication وPint على SHA واحد بعد التغييرات. تبقى حالة القسم B IN_PROGRESS حتى انتهاء المراجعة والاختبارات على الالتزام النهائي، وتظل أجزاء Firebase/Google Android/mail provider الحقيقية WAITING_EXTERNAL/DEFERRED_BY_OWNER.


## تصحيح نتيجة CI الأولية — fixture isolation

- فشل أول Authentication run #373 في اختبار `auth_mail_fails_closed_when_disabled_or_action_url_is_unsafe` بسبب أن الاختبار نفّذ أكثر من خمس عمليات تسجيل من IP واحد، ففعّل سقف التسجيل الإنتاجي الاختباري وأعاد HTTP 429.
- بقية AuthLifecycleTest اجتازت (26 passed / 221 assertions)، بما فيها اختبارات Google الخمسة وحالة deep-link الصحيحة.
- تم رفع حد التسجيل داخل fixture هذا الاختبار فقط إلى 20 طلباً، لعزل فحص action URL عن سياسة rate-limit. لم يتم تغيير حدود rate-limit في التطبيق أو الإعداد الافتراضي.
- ستعاد بوابات CI الأربع على الالتزام الإصلاحي قبل قبول القسم B.
