# جرد عقد API بين تطبيق RAVEN23 وRAVEN23-BACKEND

**آخر مزامنة المصدر:** 21 ديسمبر 2026
**Backend main head عند تحديث هذا الجرد:** a3a9bbdccdb4b26d86d1268c4b7bd6f690c99e02 (توثيق؛ آخر كود متحقق 013448688e3816d3edc4dd3f7f0836942e4a99d7). CI بعد تحديثات الوثائق الأخيرة: Auth #501 SUCCESS، Pint #623 SUCCESS، Security #625 SUCCESS؛ Docker #879 كان قيد التنفيذ عند آخر فحص.
**API manifest:** 9a71792808e21634f4c4cb115ce9fbda1c1e09d6 — 42 route/method/auth records.
**Android reference:** m5ham3ds/RAVEN23@69129e97862af2bc1b6255d960acd300926079c3؛ CI #384 كان قيد التنفيذ وقت المزامنة.
**الحالة:** جرد source-level محدث لهذه اللقطة؛ التكامل الحي على staging/هاتف حقيقي لم يُقبل بعد.
## 1. قاعدة العنوان والعقد العام

- يضبط تطبيق Flutter عنوان Laravel عبر LARAVEL_API_URL أو --dart-define=LARAVEL_API_URL.
- AppEnvironment.normalizeLaravelApiUrl يضيف /api/v1/ عند الحاجة.
- LaravelApi يتوقع JSON object فيه success: bool في أعلى مستوى.
- AuthInterceptor يرسل Bearer token إلى عنوان Laravel المصرح فقط، ويتحقق من sessionOwner وsyncOwner لمنع نقل طلب بين حسابين بعد تبديل الجلسة.
- لا تخلط LARAVEL_API_URL مع RAVEN23_API_URL: الأخير يخدم واجهات scraper/source مستقلة.

## 2. المسارات الموجودة في Backend الحالي

المصدر المرجعي: `routes/api.php` مع `contracts/api-v1.json` على SHA `9a71792808e21634f4c4cb115ce9fbda1c1e09d6`. يحتوي manifest الحالي 42 سجلًا للطريقة والمسار وحدود المصادقة. `/up` مسار Laravel liveness من bootstrap وليس ضمن manifest v1.

| الطريقة | المسار | المصادقة | الغرض |
|---|---|---|---|
| GET | /api/v1/health | عام أو signed وفق middleware | API health and schema readiness summary |
| GET | /api/v1/billing/plans | عام أو signed وفق middleware | Public catalog; purchases stay disabled until commercial approval |
| GET | /api/v1/shared-lists/{code} | عام أو signed وفق middleware | Read an explicitly public playlist by its share code |
| GET | /api/v1/user/media/{owner}/{media}/temporary | عام أو signed وفق middleware | Signed short-lived media URL; signed middleware is required |
| POST | /api/v1/auth/register | عام أو signed وفق middleware | Create account and initial Sanctum session |
| POST | /api/v1/auth/login | عام أو signed وفق middleware | Password login and Sanctum session |
| POST | /api/v1/auth/google | عام أو signed وفق middleware | Verified Google login and Sanctum session |
| POST | /api/v1/auth/guest | عام أو signed وفق middleware | Create guest account and session |
| POST | /api/v1/auth/forgot-password | عام أو signed وفق middleware | Non-enumerating password recovery request |
| POST | /api/v1/auth/reset-password | عام أو signed وفق middleware | One-time password reset |
| POST | /api/v1/auth/verify-email | عام أو signed وفق middleware | One-time email verification |
| GET | /api/v1/users/check-username | عام أو signed وفق middleware | Username availability |
| POST | /api/v1/auth/logout | Bearer / Sanctum | Revoke the current Sanctum token |
| POST | /api/v1/devices/register | Bearer / Sanctum | Register authenticated FCM installation |
| POST | /api/v1/push/subscriptions | Bearer / Sanctum | Register authenticated OneSignal subscription |
| DELETE | /api/v1/push/subscriptions/{subscriptionId} | Bearer / Sanctum | Remove an owned OneSignal subscription |
| POST | /api/v1/auth/email/verification-notification | Bearer / Sanctum | Request verification notification |
| GET | /api/v1/user/devices | Bearer / Sanctum | List the authenticated account's device sessions |
| DELETE | /api/v1/user/devices | Bearer / Sanctum | Revoke all device sessions for the authenticated account |
| DELETE | /api/v1/user/devices/{tokenId} | Bearer / Sanctum | Revoke one owned device session |
| GET | /api/v1/user/media/{media} | Bearer / Sanctum | Read owned private media metadata/content |
| POST | /api/v1/user/media | Bearer / Sanctum | Create private media record |
| DELETE | /api/v1/user/media/{media} | Bearer / Sanctum | Delete owned private media record |
| GET | /api/v1/user/entitlements | Bearer / Sanctum | Read server-calculated entitlements |
| GET | /api/v1/wallet | Bearer / Sanctum | Read authenticated account wallet |
| GET | /api/v1/wallet/transactions | Bearer / Sanctum | Read owner-scoped cursor-paginated wallet ledger |
| GET | /api/v1/user/profile | Bearer / Sanctum | Read authenticated account profile |
| PUT | /api/v1/user/profile | Bearer / Sanctum | Update allowed profile fields |
| GET | /api/v1/user/preferences | Bearer / Sanctum | Read authenticated account preferences |
| PUT | /api/v1/user/preferences | Bearer / Sanctum | Update authenticated account preferences |
| GET | /api/v1/user/data-export | Bearer / Sanctum | Export the authenticated account's server-held data |
| POST | /api/v1/user/change-email | Bearer / Sanctum | Request account email change |
| POST | /api/v1/user/change-password | Bearer / Sanctum | Change account password |
| DELETE | /api/v1/user/account | Bearer / Sanctum | Delete authenticated account with wallet-credit acknowledgement rule |
| POST | /api/v1/sync/bookmarks | Bearer / Sanctum | Bookmark full/delta synchronization |
| DELETE | /api/v1/sync/bookmarks/{type}/{id} | Bearer / Sanctum | Delete one owned bookmark |
| POST | /api/v1/sync/recently-watched | Bearer / Sanctum | Recently-watched synchronization; opt-in v2 bounded materialized snapshot paging |
| POST | /api/v1/sync/recently-watched/ack | Bearer / Sanctum | Acknowledge a device-applied RecentlyWatched v2 snapshot or delta revision |
| PUT | /api/v1/playlists/{playlist}/sharing | Bearer / Sanctum | Owner-scoped public/private playlist visibility and share-link management |
| POST | /api/v1/sync/playlists | Bearer / Sanctum | Playlist synchronization |
| POST | /api/v1/sync/preferences | Bearer / Sanctum | Preference revision synchronization |
| POST | /api/v1/sync/wellness | Bearer / Sanctum | Wellness session and daily-summary synchronization |

### User media

- الصور: JPEG/PNG/WebP بحد أقصى 5 MiB وأبعاد لا تتجاوز 4096×4096.
- المرفقات: PDF/TXT بحد أقصى 10 MiB.
- object keys تُنشأ على الخادم، وتبقى الملفات على private disk؛ download responses تستخدم private/no-store وnosniff.
- `temporary_download_url` رابط signed قصير العمر للاستخدام دون Bearer header؛ `download_url` يتطلب Bearer وملكية المستخدم.
- `RAVEN23_USER_MEDIA_QUOTA_BYTES=0` يعني عدم وضع حصة؛ أي قيمة موجبة تفرض quota واحدة مجمعة للصور والمرفقات لكل حساب.
- `media:cleanup-orphans` dry-run افتراضيًا؛ الحذف المجدول يبقى معطلاً إلا بعد تفعيل `RAVEN23_PRIVATE_MEDIA_ORPHAN_CLEANUP_ENABLED` صراحةً.

## 3. عقد المصادقة كما يستهلكه تطبيق Flutter

المصادر الأساسية: lib/data/repositories/auth_repository.dart، lib/data/sources/laravel_api.dart، lib/data/models/auth_requests.dart، lib/data/models/auth_session.dart، lib/services/raven23_auth_service.dart، lib/presentation/session/session_view_model.dart.

| طلب / وظيفة العميل | Backend الحالي | نتيجة المقارنة |
|---|---|---|
| POST auth/guest | موجود | ينشئ مستخدم ضيف خادميًا ويصدر Sanctum token؛ التطبيق يحفظ guest:<id> والرمز ويختبر الاستعادة والترقية. |
| POST auth/register | موجود | العميل يرسل name/email/username/password/profile_id وبيانات الجهاز وguest_token عند وجوده؛ الخادم يفرض كلمة مرور لا تقل عن 8 أحرف ويمكنه ترقية حساب ضيف مملوك. |
| POST auth/login | موجود | email/password وبيانات الجهاز وguest_token الاختياري؛ الخادم يصدر جلسة Sanctum. |
| POST auth/google | موجود | العميل يرسل Google ID token من Google Sign-In المستقل؛ Backend يتحقق من التوقيع والجمهور والـclaims ويمنع takeover الصامت للحساب الموجود. اختبار Google الحقيقي على Android لم يثبت بعد. |
| POST auth/firebase/exchange | غير موجود | تستخدمه آلية جلسة Firebase القديمة عند تفعيلها صراحةً؛ لا يجوز استعمال Google verifier بدل Firebase Secure Token verifier. |
| GET/PUT user/profile | موجود | يتوقع العميل success envelope وكائن user؛ الحقول الأساسية متوافقة من القراءة الساكنة. |
| POST user/change-email | موجود | يطلب current_password، ويمسح حالة التحقق عند تغير البريد ويصدر مسار إعادة تحقق؛ تسليم الرسالة متوقف. |
| POST user/change-password | موجود | الخادم يفرض min:8 ويلغي جميع Sanctum tokens؛ شاشة Flutter حاليًا تتحقق من 7 أحرف فقط. |
| POST auth/logout | موجود | يلغي token الحالي؛ العميل يمسح الجلسة المحلية. |
| DELETE user/account | موجود | يرفض الحذف بـ422 عند وجود رصيد موجب دون acknowledge_wallet_credit=true؛ التطبيق يعرض إقرارًا ثم يعيد الطلب. |
| POST auth/forgot-password | موجود، لكنه fail-closed | يرجع 503 حاليًا لأن RAVEN23_AUTH_MAIL_ENABLED=false؛ لا يوجد إرسال خارجي مثبت. |
| POST auth/reset-password | موجود | one-time token flow موجود ويقبل كلمة مرور min:8؛ لا يمكن إتمام الرحلة حتى يصل token صالح، وواجهة reset/deep-link غير مكتملة في Flutter. |
| POST auth/email/verification-notification | موجود، لكنه يرجع 503 عند تعطيل البريد | التطبيق لا يملك wrapper وواجهة مكتملين لإعادة إرسال التحقق. |
| POST auth/verify-email | موجود | يقبل user_id وone-time token ويمنع replay/expiry؛ ربط الرابط العميق داخل Flutter غير مكتمل. |
| GET/DELETE user/devices وDELETE user/devices/{tokenId} | موجود | يوفر الخادم listing وإلغاء جلسة واحدة أو الجميع؛ Flutter لا يملك شاشة/Repository لإدارة Sanctum devices. |
| GET users/check-username | موجود | العميل يقرأ available:boolean. |

### حدود البريد والتحقق

- اختبارات Backend تثبت hashing/expiry/replay والحماية من enumeration وoutbox عبر اختبارات محلية؛ لا تثبت تسليم رسالة حقيقية.
- MAIL_MAILER=log وRAVEN23_AUTH_MAIL_ENABLED=false يمنعان الاستعادة والتحقق الفعليين.
- لا يُختَر مزود أو action URL أو تفعيل إرسال خارجي في هذه المرحلة بسبب D-050/D-051. يجب توثيق deep-link contract واختباره محليًا أولًا.
- لا تخلط is_verified مع شارة الحساب الإدارية؛ في App model توجد isAccountVerified منفصلة عن حالة البريد.

### هوية Google مقابل Firebase

Google Sign-In المعتاد يرسل Google ID token إلى POST /auth/google، وهو منفصل عن Firebase Authentication. حسابات Firebase القديمة تحتاج Secure Token verifier وربط UID إلى Laravel owner وسياسة تعارض معتمدة؛ Phase12A/65C ما زالت غير مغلقة. لا حذف للـlegacy SDK أو owner namespaces أو بيانات SQLite/journals قبل قبول هذه البوابات.

## 4. مسارات يتوقعها كود العميل وحالتها في Backend الحالي

| المجال | المسارات المتوقعة من العميل | وضع Backend على main |
|---|---|---|
| Auth/session | register, login, google, guest, logout, profile | موجودة ومختبرة بعقود SQLite/PostgreSQL؛ Google live Android E2E غير مثبت. |
| Email recovery/verification | forgot/reset/verify/resend | المسارات الخادمية موجودة؛ التسليم الخارجي معطل، وFlutter reset/deep-link/resend UI غير مكتمل. |
| Account devices | GET/DELETE user/devices | متوفر في Backend owner-scoped؛ لا توجد إدارة كاملة من واجهة Flutter حتى الآن. |
| Bootstrap/config | GET config/bootstrap مع ETag | غير موجود؛ Phase14 محجوبة. |
| Hosted Ads | GET ads، POST ads/{id}/impression، POST ads/{id}/click | غير موجود؛ App commit 69129e9 عطّل ads في MigrationFlags الافتراضي، لكن HostedAdsRepository كان لا يزال يهيأ في main.dart ويجب تعطيل الجلب الفعلي. |
| Announcements | GET messages/active وGET push/messages/{id} | غير موجود — Phase15 ENTRY BLOCKED؛ لا sender أو provider مختار. |
| Bookmarks | POST sync/bookmarks، DELETE sync/bookmarks/{type}/{id} | موجود ومختبر على SQLite/PostgreSQL. |
| RecentlyWatched | POST sync/recently-watched وPOST sync/recently-watched/ack | موجود؛ bounded pull/materialized snapshots وACK مقبولة في Backend. |
| Playlists | POST sync/playlists، PUT playlists/{id}/sharing، GET shared-lists/{code} | موجود ومختبر؛ owner-scoped وقراءة public-only. |
| Preferences/Wellness | POST sync/preferences، POST sync/wellness | موجودة ومختبرة؛ يجب مطابقة DTO العميل بصورة مستقلة. |
| Device subscriptions | POST devices/register، POST/DELETE push/subscriptions | endpoints لتسجيل tokens/الاشتراكات فقط؛ لا delivery/sender ولا اختيار FCM/OneSignal. |
| Private user media | GET/POST/DELETE user/media وsigned temporary URL | موجود؛ local private disk واختبارات S3Mock لا تثبت bucket حقيقية. |
| Billing/entitlements | GET billing/plans، GET user/entitlements، GET wallet، GET wallet/transactions | مسارات القراءة موجودة؛ purchases_enabled=false وكتالوج الخطط لا يفعل شراء أو top-ups. |
| Wallet top-ups/payment | POST wallet/topups، reconcile، payment، provider callbacks | غير موجودة؛ لا مزود دفع أو مشتريات. |
| Playlist imports | preview/start/status/cancel/commit | غير موجودة. |
| Flix AI | flix-ai usage/conversations/messages | يتطلب contract audit مستقلًا؛ لا تعتبره مفعلاً في Backend دون route مثبتة. |

### وضع تشغيل Flutter بعد آخر تعديل مرصود

- AppRuntime.firebaseEnabled معطل افتراضيًا.
- MigrationFlags.fromRuntime() في App main 69129e9 يعيد auth,sync في المسار العادي؛ Hosted Ads ليس ضمن مجموعة التشغيل الافتراضية.
- Firebase explicit opt-in ما زال يسمح ببعض adapters الانتقالية؛ لا يعني ذلك قبول Firebase كهوية Google ولا اكتمال legacy exchange.
- إيقاف flag لا يغلق وحده كل مستهلك؛ HostedAdsRepository.instance.configure(...) كان يتم دائمًا في main.dart. يجب إيقاف التهيئة والجلب نفسه واختبار عدم صدور HTTP request.
- LARAVEL_API_URL منفصل عن RAVEN23_API_URL الذي يخدم scraper/source APIs. عنوان debug الافتراضي 10.0.2.2 مخصص لمحاكي Android وليس هاتفًا فعليًا.

## 5. اختبارات العقد الموجودة في تطبيق RAVEN23

- integration/laravel_foundation_smoke_test.dart اختبار اختياري عبر LARAVEL_SMOKE_URL، ويتوقع config/bootstrap وads وmessages/active و401 عند طلب profile دون token.
- test/integration/laravel_migration_e2e_test.dart اختبار opt-in فقط؛ يتطلب RAVEN23_E2E_API_URL وRAVEN23_E2E_ALLOW_WRITES=true، ويذكر صراحة أنه يجب تشغيله على local/disposable staging لا production. يغطي حسابًا اصطناعيًا وجهازين ومفضلة وwatch progress وclock skew وwellness وETag للإعدادات/الإعلانات وتسجيل الجهاز والخروج وحذف الحساب.
- اختبارات recently_watched_sync_test.dart وsync_checkpoint_test.dart تختبر منطق العميل المحلي (tombstones, revisions, cursors) ولا تثبت وجود مسارات الخادم.
- openapi.json في جذر تطبيق RAVEN23 يصف Scraper API v2 بمسارات /api/v2/*؛ ليس OpenAPI لخدمة Laravel account/backend ولا يجوز استخدامه كدليل على وجود مسارات Laravel.

## 6. المصادر

- Backend routes: https://github.com/m5ham3ds/RAVEN23-BACKEND/blob/main/routes/api.php
- Backend controller: https://github.com/m5ham3ds/RAVEN23-BACKEND/blob/main/app/Http/Controllers/Api/AuthController.php
- Flutter repositories: https://github.com/m5ham3ds/RAVEN23/tree/main/lib/data/repositories
- Flutter API source: https://github.com/m5ham3ds/RAVEN23/tree/main/lib/data/sources
- Flutter migration plan: https://github.com/m5ham3ds/RAVEN23/blob/main/docs/flutter_laravel_migration_phases.md
- Firebase migration PRD: https://github.com/m5ham3ds/RAVEN23/blob/main/docs/migration_prd_firebase_to_laravel.md

## 7. تحقق ثابت تم — اختبارات التكامل مؤجلة إلى staging

تم حصر ملفات Laravel repositories في Flutter ومصادر sync/network المعروفة، وفصل Scraper/TMDB عن Laravel. التوثيق يغطي الاستدعاءات الثابتة والـpaths الديناميكية التي ظهرت في repositories.

الأمور التالية ليست نواقص في جرد source، وإنما اختبارات تشغيل لاحقة:
- تشغيل العقد end-to-end على disposable staging بعد تنفيذ routes المطلوبة؛ لا توجد staging URL مثبتة حاليًا.
- Google OAuth الحقيقي على Android، وإرسال verification/reset email؛ هذه تتبع المرحلة 04.
- Push/OneSignal وS3-compatible integration ما زالا ضمن Phase08؛ private local upload/metadata/authorization/cleanup اجتازت اختبارات SQLite وPostgreSQL، لكن لم يتم اختبار bucket أو مزود سحابي حقيقي.
- Billing provider/webhooks؛ تتبع المرحلة 09 بعد اعتماد قواعد المنتج والمزود.
- مقارنة client build production الفعلي مع SHA الإصدار قبل النشر.
- عدم الوصول إلى قاعدة Neon الإنتاجية أو قراءة بياناتها كان مقصودًا وفق قواعد حماية البيانات؛ جرد المخطط الموجود هنا source-level فقط.

## 8. تفاصيل payloads التي أمكن استخلاصها من Flutter contract

هذه الحقول متوقعة من كود العميل و/أو وثيقة هجرة Flutter؛ لا تعني أن Backend الحالي ينفذها.

### المصادقة والحساب

- Register: name, email, username, password, profile_id (افتراضي 0)، photo_url في model العميل، guest_token عند ترقية guest. يضيف AuthRepository أيضًا device_id, device_name, platform وreplace_device_id عند الحاجة.
- Login: email, password, guest_token اختياري، وبيانات الجهاز.
- Google: id_token وguest_token اختياري، وبيانات الجهاز.
- Profile update: name, username, profile_id, photo_url.
- Change email: current_password, email.
- Change password: current_password, password.
- Session response: success, token, user؛ profile response: success, user.
- العميل يتوقع أن device-limit failure يمكن أن يحمل قائمة أجهزة/اختيار replace_device_id، لكن Backend الحالي لا يعرض signed-in devices ولا يفرض plan-based limit.

### Bookmarks

وثيقة migration PRD وعقد Flutter يذكران POST sync/bookmarks مع movies[], tvShows[] وdeleted_media[]. العميل يتوقع استجابة مدمجة تشمل movies وtvShows. حذف عنصر منفرد يتم عبر DELETE sync/bookmarks/{type}/{id}. تم تنفيذ controller والمخطط في migration 2026_11_23_000008؛ الرد يعيد union للمفضلة movie/tv ويظل owner-scoped.

### Recently watched / playback progress

- POST sync/recently-watched.
- العميل يرسل since_revision وmovies[] وepisodes[]؛ SyncTransport يضيف client_time_utc تلقائيًا.
- صف movie/episode يحمل بيانات content identity، elapsed، remaining، updated_at_utc، ويمكن أن يحمل deleted_at_utc للتombstone.
- الاستجابة المتوقعة server_revision, server_time_utc, movies[], episodes[] وقد يظهر requires_full_sync.
- العميل يعالج HTTP 422 clock_skew_detected مع server_time_utc، ويصحح timestamps المستقبلية ثم يعيد المحاولة مرة واحدة.
- العميل يجبر full pull عند فقد checkpoint أو عندما يصبح قديمًا؛ قاعدة البيانات لا يمكنها الاعتماد على clock الجهاز وحده.

### Wellness

- POST sync/wellness مع sessions[] وdaily[] وclient_time_utc.
- العميل يرسل مجموعات upload من 450 record قبل بدء paginated snapshot، ثم يقرأ مع since_revision/limit/cursor.
- الرد المتوقع يتضمن sessions[], daily[], server_revision, server_time_utc, has_more, next_cursor.
- client session يتضمن على الأقل id UUID، device_id، media_type، content_id، title، started_at_utc، ended_at_utc، timezone_offset_minutes، watched_ms، duration_ms، progress_end_ms، updated_at_utc.
- daily summary يستخدم local_day وsession_count وwatched_ms وupdated_at_utc.
- العميل ينفذ uploads قبل pagination؛ تكرار cursor أو فقدانه يعد خطأ format.

### Playlists

- POST sync/playlists منفذ بالكود على main مع operations[] وsince_revision وuntil_revision وcursor؛ الحد الأقصى 500 عملية/طلب.
- الرد: server_revision، full، results[]، playlists[]، items[]، next_cursor.
- العمليات: playlist.create/update/delete/reorder وitem.add/remove؛ operation IDs idempotent وbase_version يفرض conflict handling على update/reorder.
- snapshot يثبت حتى until_revision؛ playlists ترجع في الصفحة الأولى والعناصر تتصفح بالـcursor بما يوافق PlaylistSyncEngine.
- playlist imports: start preview ثم commit create/append ما زالت غير منفذة.
- sharing: `PUT /api/v1/playlists/{playlist}/sharing` و`GET /api/v1/shared-lists/{code}` منفذتان على `00f809b`; visibility تغيّر playlist revision وتصل عبر sync، والروابط الخاصة والعشوائية تعيد 404 متطابقًا.

### Device/push, config, ads, billing

- devices/register: fcm_token أو fcmToken، platform، app_version/appVersion.
- push/subscriptions: subscription_id عند OneSignal؛ DELETE push/subscriptions/{id}.
- config/bootstrap: JSON envelope success/data مع ETag/If-None-Match؛ يحتوي features وbranding وupdates وnetwork وads وbanners وoccasional_theme بحسب smoke test.
- ads: GET ads يعيد ads[]؛ impression/click أحداث POST منفصلة وتستخدم client-side noStore queue.
- Billing topup: amount_cents، idempotency_key، activate_plus اختياري وterms_version. الدفع يرسل pay_currency وemail_receipt. هذه عقود عميل فقط حتى تنفيذ domain والبوابة المالية.
- Billing reads: billing/plans، user/entitlements، wallet، wallet/transactions مع cursor، billing/coins. Wallet renewal يستخدم PUT/PATCH billing/subscription/wallet، والقسائم POST billing/coupons/redeem.

## 9. فروقات دقيقة بين payload العميل وBackend الحالي

- Register model في Flutter يحتوي photo_url، لكن Backend register validation لا يقبل photo_url ضمن بيانات التسجيل ولا يحفظه في مسار إنشاء الحساب أو ترقية guest. يمكن تحديث photo_url لاحقًا عبر PUT user/profile.
- Flutter يضيف device_id وdevice_name وplatform لطلبات تسجيل/دخول email وGoogle. Backend يستقبلها داخل session() عبر deviceMetadata. أما createGuest في AuthRepository فلا يضيف deviceFields حاليًا؛ لذلك قد لا تُسجل هوية جهاز جلسة guest من هذا المسار.
- replace_device_id متاح في login وGoogle من العميل، وBackend يقيده بعلاقة tokens للمستخدم نفسه. لا يوجد API يعرض device list حتى يتمكن المستخدم من اختيار الجهاز من القائمة.
- Forgot password client payload: email. Reset payload: email وtoken وpassword وpassword_confirmation. Backend الحالي يعيد 503 من الطريقتين ولا يقرأ هذه الحقول.
- Delete account client قد يرسل acknowledge_wallet_credit=true ويتوقع 409 مع code wallet_credit_remaining عند وجود رصيد. Backend الحالي يتحقق من أن الحقل boolean فقط، ثم يلغي tokens ويحذف الحساب؛ لا يوجد wallet balance check. هذا اختلاف مهم يجب حله قبل تفعيل wallet/account deletion في الإنتاج.
- Change email في Backend يغير email_verified_at إلى NULL وis_verified إلى false، لكن لا يرسل verification email حاليًا.
- التسجيل بالبريد يضبط is_verified=false وis_account_verified=false. Google يضبط is_verified=true مع email_verified_at عند نجاح تحقق token من Google.

## 10. قيد المزامنة المشترك

SyncTransport يضيف client_time_utc إلى كل POST sync payload ويطلب من الخادم server_revision وserver_time_utc. عند HTTP 422 مع error=clock_skew_detected، يسجل وقت الخادم ويصحح timestamps المستقبلية ثم يعيد المحاولة مرة واحدة. لذلك أي Backend sync implementation يجب أن يثبت:
- client/server timestamp units (milliseconds UTC في كود العميل).
- حدود clock skew ومعنى 422.
- revision monotonicity وfull-sync behavior.
- idempotency وowner isolation.
- no-store وعدم إعادة إرسال POST تلقائيًا بصورة قد تكرر كتابة المستخدم.

هذه متطلبات contract مستخرجة من مصدر العميل وليست capabilities موجودة في Backend الحالي.


## 11. تحقق Backend المحدث — 24 نوفمبر 2026

- SHA الحالي الموثق `f4a64407b3c5ca5b8de72def9e7e13009eca57d0`.
- CI الأربعة ناجحة؛ Docker: SQLite Feature 109 tests / 1,196 assertions، PostgreSQL Integration 15 tests / 295 assertions.
- لا توجد PRs مفتوحة والفرع الدائم الوحيد هو `main`.

## 12. Push registration contract — 24 نوفمبر 2026

- تم التحقق من العقد في lib/data/repositories/device_repository.dart في تطبيق Flutter.
- Backend routes الثلاثة موضوعة خلف Sanctum وrate limiter الخاص بإدارة الأجهزة.
- FCM token وOneSignal subscription ID لا يعادان في response ولا يستخدمان كقيم index نصية؛ token مشفر في model، وHMAC hash هو مفتاح idempotency والبحث.
- إعادة تسجيل الرمز نفسه تحدّث الحساب المرتبط به إلى الحساب الذي أرسل registration الحالي؛ DELETE OneSignal يتطلب المصادقة ويحدّث صف المالك الحالي فقط.
- التسجيل لا يرسل إشعارات ولا يثبت وصولها؛ provider sender/credentials/staging خارج هذا العقد الحالي.
- CI على SHA df390286cbe2170d4b18a96dad06835379091019: Docker [45320144852](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45320144852)، Auth [45320144671](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45320144671)، Pint [45320144645](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45320144645)، Security [45320144702](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45320144702) — كلها SUCCESS.


## 13. تحديث التحقق — 24 نوفمبر 2026، SHA `f0b9823c2ab5dba2ddcc9b92600abe6ac1476c19`

- Backend routes والجداول والاختبارات على هذا الرأس اجتازت بوابات CI الأربع: Docker [45326348001](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45326348001)، Auth [45326348002](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45326348002)، Pint [45326347992](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45326347992)، Security [45326348012](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45326348012).
- PostgreSQL integration suite تضم الآن اختبار ثلاث عمليات متزامنة مستقلة. فازت أحدث نسخة، وأعيد حساب daily summary بعد التداخل المتوازي.
- Push routes الثلاثة هي registration/storage فقط؛ لا تمثل إرسال إشعارات أو اختبار وصول من provider فعلي.
- Flutter `SyncRunner` يضيف bounded retries وin-memory telemetry على app SHA `027f51a`; full account/device-id rotation and production/staging verification are still separate acceptance items.


## 14. Phase09-09A — entitlement read contract (24 نوفمبر 2026)

- **Flutter consumer:** `lib/data/repositories/billing_repository.dart` يستدعي `GET user/entitlements` مع المصادقة وno-store. يتوقع الغلاف `success`، والكيان `entitlements` وفيه `ad_free`, `starts_at`, `expires_at`, `revision`، إضافة إلى `server_time` و`refresh_after_seconds`.
- **Flutter owner safety:** `PlusController` يربط النتيجة بمالك الحساب/نسخة الطلب، ويعتبر الوصول صالحًا فقط بعد تأكيد الخادم، قبل expiry، وضمن offline grace. لم يتم تغيير هذا السلوك أو نموذج Flutter.
- **Backend قبل 09A:** `routes/api.php` لم يحتوِ مسار entitlement أو أي controllers/models/migrations للفوترة؛ كانت هذه الواجهات client-only.
- **Backend بعد 09A:** `GET /api/v1/user/entitlements` أصبح ضمن `auth:sanctum`. يستخدم حساب الجلسة فقط ولا يقرأ user_id من الطلب. يعيد `ad_free=false` افتراضيًا، ولا يسمح بالمنح/الإلغاء عبر API عامة.
- **البيانات:** `user_entitlements` يمثل الحالة الحالية بمفتاح unique (`user_id`, `code`) وحقول starts_at/expires_at/revoked_at/revision/source. لا يحتوي حتى الآن على سجل أحداث append-only أو payment linkage.
- **العقود التالية ما زالت client-only:** `GET billing/plans`، `GET wallet`، `GET wallet/transactions`، `GET billing/coins`، `POST wallet/topups`، payment/reconcile/topup-link، wallet renewal PUT/PATCH، وcoupon redemption. لا تُنفذ قبل اعتماد قواعد المنتج/مزود الدفع ذات الصلة.
- **تعارض قائم:** حذف الحساب يتطلب في Flutter التعامل مع `wallet_credit_remaining` عند وجود رصيد؛ Backend الحالي لا يملك wallet ledger ولا يحسب هذا الشرط. يعالج ذلك قبل تمكين wallet/account deletion.


## 15. Phase09-09B — مجال سجل أحداث الاشتراك (لا HTTP route)

- أضيف `subscription_events` كسجل داخلي append-only؛ لا public endpoint لكتابة الأحداث أو عرضها.
- خدمة `SubscriptionEventLedger` تقبل فقط المصادر المعتمدة داخل المجال: internal/coupon/payment/administrative وأنواع grant/revoke/expire/refund/correction. الكلمات هنا تصنيف داخلي عام وليست اختيار مزود.
- idempotency مربوط بالمصدر والمفتاح؛ تطابق المحتوى يعيد الحدث نفسه، واختلافه يسبب conflict.
- SQLite/PostgreSQL triggers تمنع تعديل/حذف الحدث مباشرة، بينما حذف حساب المستخدم يسمح بتنفيذ cascade لمحو تاريخه.
- لا يغير 09B عقد Flutter ولا current entitlement projection؛ ربط الأحداث بالـprojection مؤجل إلى 09C.


## 16. Phase09-09C — الإسقاط الداخلي دون تغيير API

- 09C لا يضيف HTTP write route أو يغير response الخاص بـGET /api/v1/user/entitlements.
- SubscriptionEventLedger يسجل الحدث ويحدّث user_entitlements في transaction واحدة.
- aggregate_revision متزايد ضمن user/entitlement؛ event time الأقدم من last_event_occurred_at ينتج projection_status=stale ولا يغير read model.
- granted/corrected تنشئ أو تستعيد فترة الصلاحية؛ revoked/expired/refunded تسجل الإلغاء وتحفظ حدود الفترة التاريخية.
- event row immutable؛ applied/stale يتم تعيينها وقت الإدخال. لا client grant أو payment/webhook provider.


## 17. Phase09-09D — أمر انتهاء الاستحقاق دون HTTP API

- أضيف Artisan command `subscriptions:expire-due`؛ لا يضيف API route ولا يغير Flutter contract.
- الوضع الافتراضي يقرأ عدد المرشحين ضمن limit فقط. يكتب أحداث expired عند `--apply` فقط.
- ينشئ الحدث عبر SubscriptionEventLedger، ويستخدم occurred_at من expires_at، وidempotency key يتضمن entitlement ID/revision.
- يعتمد على projection_status=stale عند وجود event أحدث، فلا يسحب صلاحية حالية بسبب انتهاء قديم وصل متأخرًا.
- لا يوجد scheduling تلقائي لهذه العملية في 09D.


## 18. Phase09-09E — كتالوج خطط عام مغلق افتراضيًا

- Flutter calls `GET /api/v1/billing/plans` without authentication and parses `success`, `purchases_enabled`, `plans`, and optional wallet limits.
- Backend now serves the public route with throttle and returns `success=true`, `purchases_enabled=false`, `plans=[]`.
- The response omits wallet limits and any plan price/period/currency/terms. Flutter model defaults are not evidence of approved commercial values.
- Query parameters cannot open purchases or introduce plan values. There is no mutation endpoint, payment provider, wallet, checkout or webhook.
- The route restores the read contract only; purchase enablement awaits explicit approval of product terms.

## 20. المصدر الحالي الكامل لعقد API v1 — 27 نوفمبر 2026

- `contracts/api-v1.json` هو manifest الآلي الحالي، ويحتوي 39 سجل route/method/auth على SHA `7676cf651891a40258bdcb83ce380b66ef6ddd91`.
- `contracts/API-V1.md` يشرح الاستجابات المرئية، و`tests/Feature/ApiV1ContractTest.php` يقارن manifest بالـRouter ويختبر حدود المصادقة وأشكال الاستجابة؛ Docker #711 أكد نجاح اختباراته.
- `GET /up` هو liveness من Laravel bootstrap خارج API v1؛ readiness داخل `GET /api/v1/health`.
- لا يوجد route باسم `POST /api/v1/auth/firebase/exchange`; Firebase exchange ما زال design-only ولا يجوز استعمال Google verifier بدل Firebase Secure Token verifier.
- Playlist import endpoints ما زالت غير موجودة وتبقى فجوة Phase06؛ أمّا sharing endpoints فقد أضيفت واختُبرت على `00f809b`، مع migration `000021` وتحديث الـmanifest إلى 41 route. راجع تقرير `PHASE-06-PLAYLIST-SHARING-BACKEND-IMPLEMENTATION-2026-11-29.md`.

| Method | API path | Auth | Purpose |
|---|---|---|---|
| GET | `/health` | Public/signed | API health and schema readiness summary |
| GET | `/billing/plans` | Public/signed | Public catalog; purchases stay disabled until commercial approval |
| GET | `/user/media/{owner}/{media}/temporary` | Public/signed | Signed short-lived media URL; signed middleware is required |
| POST | `/auth/register` | Public/signed | Create account and initial Sanctum session |
| POST | `/auth/login` | Public/signed | Password login and Sanctum session |
| POST | `/auth/google` | Public/signed | Verified Google login and Sanctum session |
| POST | `/auth/guest` | Public/signed | Create guest account and session |
| POST | `/auth/forgot-password` | Public/signed | Non-enumerating password recovery request |
| POST | `/auth/reset-password` | Public/signed | One-time password reset |
| POST | `/auth/verify-email` | Public/signed | One-time email verification |
| GET | `/users/check-username` | Public/signed | Username availability |
| POST | `/auth/logout` | Bearer | Revoke the current Sanctum token |
| POST | `/devices/register` | Bearer | Register authenticated FCM installation |
| POST | `/push/subscriptions` | Bearer | Register authenticated OneSignal subscription |
| DELETE | `/push/subscriptions/{subscriptionId}` | Bearer | Remove an owned OneSignal subscription |
| POST | `/auth/email/verification-notification` | Bearer | Request verification notification |
| GET | `/user/devices` | Bearer | List the authenticated account's device sessions |
| DELETE | `/user/devices` | Bearer | Revoke all device sessions for the authenticated account |
| DELETE | `/user/devices/{tokenId}` | Bearer | Revoke one owned device session |
| GET | `/user/media/{media}` | Bearer | Read owned private media metadata/content |
| POST | `/user/media` | Bearer | Create private media record |
| DELETE | `/user/media/{media}` | Bearer | Delete owned private media record |
| GET | `/user/entitlements` | Bearer | Read server-calculated entitlements |
| GET | `/wallet` | Bearer | Read authenticated account wallet |
| GET | `/wallet/transactions` | Bearer | Read owner-scoped cursor-paginated wallet ledger |
| GET | `/user/profile` | Bearer | Read authenticated account profile |
| PUT | `/user/profile` | Bearer | Update allowed profile fields |
| GET | `/user/preferences` | Bearer | Read authenticated account preferences |
| PUT | `/user/preferences` | Bearer | Update authenticated account preferences |
| GET | `/user/data-export` | Bearer | Export the authenticated account's server-held data |
| POST | `/user/change-email` | Bearer | Request account email change |
| POST | `/user/change-password` | Bearer | Change account password |
| DELETE | `/user/account` | Bearer | Delete authenticated account with wallet-credit acknowledgement rule |
| POST | `/sync/bookmarks` | Bearer | Bookmark full/delta synchronization |
| DELETE | `/sync/bookmarks/{type}/{id}` | Bearer | Delete one owned bookmark |
| POST | `/sync/recently-watched` | Bearer | Recently-watched synchronization |
| POST | `/sync/playlists` | Bearer | Playlist synchronization |
| PUT | `/playlists/{playlist}/sharing` | Bearer | Owner-only public/private sharing and share-link management |
| GET | `/shared-lists/{code}` | Public | Read explicitly public playlists only |
| POST | `/sync/preferences` | Bearer | Preference revision synchronization |
| POST | `/sync/wellness` | Bearer | Wellness session and daily-summary synchronization |

### قراءة حالة المجالات الحالية

- Auth routes موجودة، لكن real Google Android OAuth وmail delivery staging غير مثبتين؛ mail provider selection مؤجل بموجب D-050.
- Push routes تسجل FCM/OneSignal installation tokens المشفرة فقط؛ وجودها لا يعني اعتماد مزود sender أو إثبات التسليم.
- Private media routes موجودة مع signed short-lived URL وowner authorization؛ storage default محلي، واختبار S3Mock لا يثبت bucket خارجي.
- Entitlements وwallet routes الحالية read-only؛ لا top-up/checkout/payment/webhook/renewal/coupon public routes.
- Billing plan catalog موجود لكنه مغلق افتراضيًا (`purchases_enabled=false`, `plans=[]`).

## 21. لقطة تاريخية لمراجعة عقد API قبل تنفيذ مشاركة القوائم — 29 نوفمبر 2026

- تمت مطابقة `routes/api.php` و`contracts/api-v1.json` واختبار `ApiV1ContractTest` في شجرة `7676cf651891a40258bdcb83ce380b66ef6ddd91`; كان manifest في هذه اللقطة التاريخية يحوي 39 route/method/auth records.
- الالتزام `7676cf6` أضاف تغطية اختبار حذف وسائط الحساب فقط؛ لم يضف routes أو request/response fields. أضيفت مسارات مشاركة القوائم لاحقًا في `00f809b`، وارتفع manifest الحالي إلى 41.
- Firebase exchange route غير موجود، وGoogle ID-token verifier ليس بديلًا عن Firebase Secure Token verifier. مواصفة Firebase تبقى design-only.
- Private-media migration journal داخلي وليس public API. تسجيل الأحداث على مسار الرفع/الحذف وحذف الحساب لا يضيف endpoint جديدًا.
- تقرأ هذه الوثيقة مع `contracts/api-v1.json` و`contracts/API-V1.md`؛ أي تغيير route مستقبلي يجب أن يحدّث الثلاثة واختبار ApiV1ContractTest.

## 22. عقد مشاركة القوائم — تنفيذ متحقق 29 نوفمبر 2026

- `PUT /api/v1/playlists/{playlist}/sharing` يتطلب Bearer token ومالك القائمة؛ body هو `{ "public": true|false }`.
- `GET /api/v1/shared-lists/{code}` لا يعيد إلا القوائم public. private code وunknown code يعيدان `404 list_not_found` نفسه مع `Cache-Control: no-store`.
- share code بصيغة `fq-[A-Z0-9]{10}` فريد ويظل محفوظًا عند إيقاف النشر؛ إعادة النشر تستعيد الرابط نفسه.
- `share_url` يعتمد `RAVEN23_PUBLIC_PLAYLIST_URL_BASE` المنفصل عن عنوان الـAPI، فلا يفرض ارتباط رابط التطبيق بمضيف Backend.
- التغييرات تزيد `user_sync_revisions` وتدخل `user_playlist_changes`؛ تظهر للعميل في sync delta/full snapshot.
- `contracts/api-v1.json` يطابق 41 route/method/auth record، و`contracts/API-V1.md` و`ApiV1ContractTest.php` متزامنان.
- Playlist import start/status/cancel/commit لا تزال غير موجودة؛ لا TMDB/IMDb source integration أو secrets أضيفت.


## 7. إعادة تحقق عقد Bootstrap — 6 ديسمبر 2026

تمت إعادة قراءة `routes/api.php` و`contracts/api-v1.json` وشجرة Backend على `main` SHA `8c7e32bc2cfd727c3f0b03565271300538d10f56` أثناء تهيئة RAVEN23 PHASE65A:

- لا توجد route باسم `GET /api/v1/config/bootstrap` ولا controller مقابلة.
- لا يوجد runtime-configuration model/migration/store في شجرة المصدر الحالية.
- `composer.json` لا يتضمن Filament أو dependency لإدارة إعدادات التطبيق.
- لذلك تبقى حالة Bootstrap **غير موجود**؛ لا يغير وجود `ConfigRepository` في تطبيق Flutter هذه الحقيقة.
- أنشئت مواصفة مقترحة `PHASE-14-RAVEN23-RUNTIME-CONFIGURATION-BOOTSTRAP-API.md` لتحديد العقد والمخزن وطريقة النشر المطلوبة. وهي تصميم فقط، ولا تُعد إثباتًا لتنفيذ endpoint.


## 7. إعادة تدقيق عقد الرسائل والإشعارات — 6 ديسمبر 2026

تمت إعادة قراءة `routes/api.php` و`contracts/api-v1.json` وشجرة Backend على `main` SHA `f17ddd4` أثناء Flutter PHASE65B:

- `POST /devices/register` موجود لتسجيل FCM token فقط؛ لا sender ولا delivery.
- `POST /push/subscriptions` و`DELETE /push/subscriptions/{subscriptionId}` موجودان لتسجيل/إلغاء OneSignal subscription UUID فقط؛ لا sender ولا delivery، ولا يوجد اختيار OneSignal.
- `GET /api/v1/messages/active` غير موجود.
- `GET /api/v1/push/messages/{id}` غير موجود.
- `NotificationOutboxService` حد outbound queue محايد؛ ليس catalog للرسائل ولا read API لمحتوى الإعلان.
- D-050/D-051 يحظران اختيار FCM/OneSignal أو تفعيل إرسال حقيقي قبل انتهاء خطة Backend بالكامل وموافقة المالك؛ تظل القيم `RAVEN23_PUSH_ENABLED=false` و`RAVEN23_PUSH_PROVIDER=none`.
- Flutter PHASE65B يعطل استطلاع الإعلانات افتراضياً إلى أن تُنفذ هذه العقود وتُقبل. مواصفة Phase15 تحدد العقد والقرارات المسبقة دون إضافة route أو migration أو sender.


## 8. مزامنة Backend الحالية — 8 ديسمبر 2026

تمت مطابقة المسارات الـ41 في `routes/api.php` مع manifest والاختبار التعاقدي على `3511b279a1f39a3adc4901e018fae5c819f8172d`. لم يضف هذا التحديث route جديداً. تظل endpoints التالية غير موجودة: `POST /auth/firebase/exchange`، playlist-import preview/start/status/cancel/commit، `GET /config/bootstrap)، ads catalog/impression/click، `GET /messages/active)، و`GET /push/messages/{id}`. مرجع التطبيق في أعلى المستند تاريخي ولا يمثل فحصاً حديثاً للتطبيق؛ D-054 يحصر هذا التدقيق في Backend.


## 9. إعادة المزامنة العابرة للمستودعين — 21 ديسمبر 2026

- أعاد المالك فتح مستودع RAVEN23 صراحةً؛ D-054 superseded للوصول إلى المستودع فقط حسب D-061. كل العمل على main فقط.
- App main عند المراجعة 69129e97862af2bc1b6255d960acd300926079c3، وCI #384 كان قيد التنفيذ. Backend main 2dddb8d062d9633ea887d12fbacbecaecb2cdf0e.
- manifest الحالي 9a71792808e21634f4c4cb115ce9fbda1c1e09d6 ويحتوي 42 سجلًا. هذا الجرد يصحح الرقم القديم 41.
- Auth register/login/Google/guest/profile/logout/change email/password/delete موجودة. Verify-email/resend-email/device-list/revoke routes موجودة في الخادم، لكن واجهات Flutter المقابلة غير مكتملة.
- forgot-password يرجع 503 حاليًا بسبب تعطيل البريد الخارجي؛ reset-password endpoint موجود ولا يكون قابلاً للاستخدام قبل وصول token صالح. Google live Android E2E غير مثبت.
- Google OAuth المعتاد منفصل عن Firebase legacy exchange؛ الأخير غير موجود ولا يجوز تنفيذه باستخدام Google verifier.
- Hosted Ads/config/bootstrap/announcements routes غير موجودة. يجب تعطيل مسار جلب الكتالوج فعليًا وليس migration flag وحده.
- Flutter change-password تسمح بسبعة أحرف بينما Backend يفرض ثمانية.
- لا staging URL أو live E2E؛ لم تُرسل رسائل بريد ولم تُستخدم بيانات حقيقية.
- النتيجة: source-level inventory محدث؛ Phase16 implementation IN_PROGRESS.