# مصفوفة ميزات RAVEN23 Backend — الموجود والجزئي والمفقود

**Latest fully CI-verified Backend main SHA:** `3511b279a1f39a3adc4901e018fae5c819f8172d` — Docker #745, Security #491, Authentication #367 and Pint #489 all SUCCESS on the exact same SHA. Latest API/schema implementation baseline: `00f809bbad92c6a0709e159802cd8db0bd0c05b5`; later commits through current main add CI rehearsal/validation and phase records, not API routes or migrations.
**Flutter reference SHA (historical only):** 6d12023e446db3d444716c3b407572a89cf545be — not re-validated in this sync; D-054 prohibits current app-repository access.
**الحالة:** COMPLETE كجرد source-level؛ آخر مزامنة 6 ديسمبر 2026 على `main` @ `f17ddd4`. لا تدعي المصفوفة تشغيل مزود خارجي أو staging/production. لا تدعي هذه المصفوفة تشغيل أي مزود خارجي أو staging/production.

الحالات:
- **موجود ومختبر آليًا:** تنفيذ في Backend وله اختبار يمر.
- **موجود جزئيًا:** بعض التنفيذ موجود لكن جزء من العقد أو التحقق الخارجي غير مكتمل.
- **client-only / backend missing:** Flutter يطلب route أو يملك repo لكن Backend لا يحتوي تنفيذًا.
- **غير مثبت:** توجد إشارة أو اعتماد خارجي لكن لم يثبت تشغيله الحقيقي.

## 1. الحسابات والمصادقة

| الميزة | الحالة | الدليل / الفجوة |
|---|---|---|
| Email registration | موجود ومختبر آليًا | AuthController + Feature وPostgreSQL tests |
| Email/password login | موجود ومختبر آليًا | AuthController + Feature tests |
| Guest identity | موجود ومختبر آليًا | إنشاء حساب خادمي وSanctum token |
| Guest -> Email account | موجود ومختبر آليًا | يحتفظ بمعرف user row ويبدل guest fields |
| Guest -> Google account | موجود ومختبر آليًا بclaims مزيفة | يلزم Google حقيقي على Android |
| Google ID token verification | تنفيذ خادمي موجود | لا يوجد إثبات real-device OAuth في run #127 |
| Logout | موجود ومختبر آليًا | إلغاء presented token |
| Profile read/update | موجود ومختبر | لا يوجد إثبات client live لكل الحقول |
| Change email/password | موجود ومختبر آليًا؛ التسليم الخارجي غير مثبت | token verification وpassword change وsession revocation؛ mail notification queued/encrypted لكن mail delivery معطل حتى اختيار مزود بعد تطوير Backend |
| Delete account | موجود ومختبر آليًا | يحذف الحساب وبيانات owner عبر FK cascade؛ إذا كان wallet credit موجبًا يرفض افتراضيًا بـHTTP 422 ويحتاج `acknowledge_wallet_credit=true` صراحة؛ اختبارات Feature/PostgreSQL |
| Username availability | موجود | route/controller موجود |
| Firebase legacy token exchange | client-only / backend missing | Flutter ينادي auth/firebase/exchange |
| Password reset/email verification | تنفيذ خادمي وqueue موجود؛ التسليم الحقيقي مؤجل | token flow/notifications مشفرة ومجدولة؛ provider/action URL غير معتمدين والإرسال disabled؛ Google/mail staging بعد أعمال Backend المستقلة عن المزود |

## 2. الأجهزة والجلسات

| الميزة | الحالة | الدليل / الفجوة |
|---|---|---|
| Sanctum bearer session | موجود ومختبر | token persisted in PostgreSQL |
| Device ID/name/platform metadata | موجود ومختبر | migration + feature/PG tests |
| Replace previous token for same install | موجود ومختبر | نفس device_id |
| Replace selected device token ID | موجود جزئيًا | scoped للمستخدم؛ لا توجد API لعرض الأجهزة |
| Active device listing | موجود ومختبر آليًا | GET /api/v1/user/devices يعرض جلسات الحساب؛ DELETE /user/devices وDELETE /user/devices/{tokenId} للإلغاء، owner-scoped مع Feature/PostgreSQL tests |
| Plan-based concurrent device limit | غير موجود | لم نجد backend enforcement أو policy |
| FCM device registration | endpoint تخزين/تسجيل موجود ومختبر | POST devices/register؛ token مشفر وHMAC lookup؛ لا sender ولا إثبات FCM delivery أو اعتماد FCM provider |
| OneSignal subscription registration | endpoint تخزين/تسجيل موجود ومختبر | POST/DELETE push/subscriptions؛ UUID مشفر وowner-scoped/idempotent؛ لا sender أو delivery، وOneSignal غير مختار كمزود |

## 3. بيانات المكتبة والمشاهدة

| الميزة | الحالة | الدليل / الفجوة |
|---|---|---|
| Movie/TV favorites cloud | موجود ومختبر آليًا | migration 000008 وBookmarkSyncController؛ Feature + PostgreSQL tests ضمن main/CI |
| Custom playlists cloud | موجود ومختبر آليًا | migration 000010 وPlaylistSyncController؛ 6 operations وoperation log/version conflict/cursor paging؛ Feature + PostgreSQL tests |
| Public playlist sharing | موجود ومختبر آليًا | `PUT playlists/{id}/sharing` و`GET shared-lists/{code}`؛ owner-only change، stable share code، privacy-safe public read، revision/change-stream؛ SQLite/PostgreSQL/API-contract tests على `00f809b` |
| Playlist import | client-only / backend missing | start/preview/status/cancel/commit غير موجودة في Backend؛ TMDB/IMDb source resolution لم يُعتمد أو يُنفذ |
| Recently watched movies | موجود ومختبر آليًا | migration 000009 وrecent sync؛ LWW/tombstones/revisions/clock skew؛ Feature + PostgreSQL tests |
| Recently watched episodes | موجود ومختبر آليًا | movie/episode progress؛ media metadata وserver revisions؛ اختبارات Feature/PostgreSQL |
| Playback progress cross-device | موجود ومختبر آلياً؛ Phase07 COMPLETE | elapsed/remaining/UTC milliseconds مع server revisions وupload acknowledgements؛ توجد اختبارات PostgreSQL متعددة الأجهزة/التزامن وحالات offline/replay في أدلة إغلاق Phase07 |
| Wellness/viewing sessions | موجود ومختبر آليًا | POST sync/wellness؛ owner-scoped revisions/cursor/tombstones؛ Feature + PostgreSQL tests |
| Cross-device sync reliability | COMPLETE وفق Phase07 | 496 Flutter tests و25 Android ABI/offline tests؛ Backend PostgreSQL concurrency و8 workers/daily aggregate evidence في تقرير الإغلاق |
| Guest local data merge | client orchestration exists | يحتاج backend sync paths حتى يثبت نقل البيانات السحابية |

## 4. Config, ads, notifications, services

| الميزة | الحالة | الدليل / الفجوة |
|---|---|---|
| Config bootstrap + ETag | client-only / backend missing — Phase14 proposed, entry blocked | ConfigRepository وsmoke test يتوقعانه؛ لا route/controller/store في Backend الحالي؛ contract/operator workflow يحتاج اعتمادًا |
| Dynamic ads catalog | client-only / backend missing | AdsRepository يطلب GET ads |
| Ad impressions/clicks | client-only / backend missing | POST ads/{id}/impression/click |
| Announcements/in-app messages | Backend missing — Phase15 proposed / entry blocked | No `GET messages/active` route, catalog, store or approved operator publication workflow. Flutter polling stays disabled by default under PHASE65B. |
| Push message deep link fetch | Backend missing — Phase15 proposed / entry blocked | No `GET push/messages/{id}` route or private-message read model; no cross-account/private authorization contract is implemented. |
| Flix AI API | client repository exists; runtime wiring/server absent | route implementation not found |
| Scraper API v2 | separate service contract | root openapi.json has /api/v2/*; not this account backend |
| TMDB metadata | client/public service path | not a user-data backend responsibility |

## 5. Billing / subscription / wallet

| الميزة | الحالة | الدليل / الفجوة |
|---|---|---|
| Billing plans | route موجود؛ default-off | GET /api/v1/billing/plans؛ `purchases_enabled=false` و`plans=[]` حتى اعتماد الخطط والأسعار والشروط؛ لا payment provider |
| User entitlements | موجود ومختبر آليًا بعد 09A | GET /api/v1/user/entitlements؛ Sanctum owner-scoped، server-calculated، start/expiry/revocation، default-deny. لا write API للعميل. |
| Subscription event ledger, projection and expiry | موجود ومختبر آليًا حتى 09F | append-only ledger، atomic projection/stale-event ordering؛ `subscriptions:expire-due` preview-first؛ no payment webhook/provider |
| Wallet balance/history | موجود ومختبر آليًا | GET /api/v1/wallet وGET /api/v1/wallet/transactions؛ owner-scoped cursor pagination، internal append-only ledger؛ لا public credit/top-up API |
| Topups/payment/reconcile | غير منفذ في Backend | client expectations فقط؛ payment provider وwebhooks مؤجلان بعد تطوير Backend |
| Coin catalog | غير منفذ في Backend | لا GET billing/coins ولا coin purchase system |
| Wallet subscription renewal | غير منفذ في Backend | لا wallet renewal API أو auto-renewal |
| Coupon redemption | غير منفذ كـpublic API | ledger source supports internal coupon classification only؛ لا redemption endpoint |
| Account deletion wallet-credit check | موجود ومختبر آليًا | Backend يرفض حذف حساب ذي رصيد موجب افتراضيًا، ويتطلب acknowledge_wallet_credit=true؛ HTTP 422 contract |

## 6. الأمن والتشغيل

| الميزة | الحالة | الدليل / الفجوة |
|---|---|---|
| Basic API health | موجود | /up, /api/v1/health |
| Runtime readiness/schema verification | موجود | health + startup probe |
| Safe logs | جزئي | logger omits SQL/password/body but error response still exposes source file/line/diagnostic |
| Rate limit on auth endpoints | موجود جزئيًا | per-route throttle in routes/api.php |
| Shared cache across instances | baseline database-backed | `CACHE_STORE=database` recommended/production default؛ ليس file-only؛ provider-specific cache deferred |
| Backup and restore rehearsal | synthetic CI PASS فقط | PostgreSQL encrypted dump/restore على قواعد مؤقتة اصطناعية؛ لا backup/restore إنتاجي أو مزود مختار |
| Observability/alerts | غير مثبت | no complete metrics/alert runbooks observed |
| Provider-neutral runtime | موجود ومختبر آليًا | Laravel 13 + PHP 8.4 + FrankenPHP/Caddy OCI image؛ PostgreSQL standard URL/TLS؛ local private storage default؛ لا provider-specific production deployment |
| AWS deploy OIDC | غير موجود | no deployment workflow/oidc role in workflows |
| Provider switch/rollback | rollback rehearsal محلي فقط | HTTP 200→502→200 في حاويات معزولة؛ لا provider switch أو cloud load-balancer rollback حقيقي |

## 7. خلاصة الأولويات

1. لا نعيد كتابة المصادقة الموجودة؛ نكملها ونحافظ على عقدها.
2. الفجوات المتبقية تشمل playlist imports، Firebase exchange، device/guest cross-store owner migration، وبعض config/ads/push/billing؛ public playlist sharing صار موجودًا ومختبرًا على `00f809b`.
3. قبل بدء schema لهذه المجالات، يجب توثيق عقود JSON والـownership وidempotency وحالات التعارض من Flutter code.
4. لا نبدأ Phase 01 قبل إكمال كل consumer/path inventory في Phase 00.


## 8. تحديث التنفيذ — 23 نوفمبر 2026

Bookmarks وRecently watched وPlaylist sync أصبحت لها migrations/controllers/routes على main. ويشمل playlist backend عمليات create/update/delete/reorder/item.add/item.remove، operation log وversion conflict responses وrevision snapshot pagination. تصدير الحساب v3 يشمل المكتبة والقوائم.

هذه الميزات تصنف «كود موجود / CI غير معتمد» لأن أحدث jobs على الفروع الثلاثة فشلت قبل تخصيص runner (runner_id=0، steps=[]). لذلك لا تصنف «موجود ومختبر» حتى تعمل البوابات فعليًا. استيراد القوائم ومشاركتها العامة ليست ضمن Phase06.

## 9. توحيد الاختبارات على main — 23 نوفمبر 2026
- أصبحت اختبارات bookmarks وrecently-watched وplaylists وpreferences وPostgreSQL المقابلة كلها في main.
- اجتاز SHA `800cff70` عدد 81 Feature tests /824 assertions و9 PostgreSQL Integration tests /219 assertions؛ كما نجح Pint وSecurity.
- لا يثبت ذلك تكامل Google Android أو تسليم البريد الحقيقي أو push/storage/billing أو cross-device/offline orchestration؛ تظل هذه عناصر مراحل مستقبلية أو اختبارات staging.

## 10. مزامنة المصدر الحالية — 27 نوفمبر 2026

- Auth: email/password/guest lifecycle وGoogle ID-token verifier على الخادم؛ claims المزيفة في الاختبارات لا تثبت Google OAuth من Android. Verification/reset notifications مشفرة وqueued؛ الإرسال الخارجي مغلق.
- User data: profile/preferences/devices/export وbookmarks/recently watched/playlists/wellness/media metadata موجودة مع owner-scoping ومigrations واختبارات SQLite/PostgreSQL.
- Notifications/storage: private filesystem storage default وS3-compatible adapter contract مع S3Mock؛ push subscriptions registry وencrypted outbox وworker retry/dead-letter. لا يوجد S3 bucket أو mail sender أو Push sender خارجي مفعل.
- Billing: entitlement read API، subscription event append-only ledger/projection/expiry command، billing plans route default-off، wallet read-only APIs وinternal ledger. لا checkout/top-up/payment/webhook/renewal/coupon public APIs، ولا مشتريات مفعلة.
- Runtime/security/release: Laravel 13، PHP 8.4، FrankenPHP/Caddy non-root، PostgreSQL roles split، TLS checks، readiness، log redaction، API contract manifest، image provenance/SBOM/signing، وisolated rollback rehearsal.
- IaC: OpenTofu 1.13.10 provider-neutral scaffold فقط؛ لا providers/resources/modules/backend/cloud/apply أو deployment identity.
- Current CI evidence on `617ce7e`: Docker SQLite 151/1,719؛ PostgreSQL 31/546 مع optional skip واحد؛ S3Mock 1/8؛ Auth SQLite 20/172 وPostgreSQL 4/99؛ Docker/Auth/Pint/Security SUCCESS. Pint changed-PHP steps skipped لعدم وجود PHP changes بينما strict Pint داخل Docker PASS.
- Provider selection deferral D-050: لا اختيار مزود/منطقة/خطة/تكلفة الآن. تُستكمل الأعمال المحايدة ثم تُراجع جميع الاختيارات معًا؛ لا يحوّل ذلك أي integration غير مجرب إلى COMPLETE.

## D-051 — توقيت إعادة فتح القرار بعد نهاية الخطة كاملة

لا يُطلب اختيار أي مزود أو منطقة أو خطة أو تكلفة عند إنهاء مرحلة منفردة. جميع اختيارات المزودين تُؤجل إلى ما بعد الانتهاء النهائي من خطة تطوير Backend بالكامل. حتى ذلك الوقت يستمر العمل المحايد الذي لا يحتاج مزودًا، وتبقى معايير القبول التي تستلزم مزودًا حقيقيًا مؤجلة ولا تُسجل COMPLETE. راجع phases/DECISIONS.md (D-050 وD-051).

## 11. تحديث Phase12A Backend — 29 نوفمبر 2026

- Private media inventory/migration: manifest builder and validator، bounded batches حتى 500 object، owner-key mapping، full inventory reconciliation، explicit source/destination adapters، source preflight، destination collision/idempotency checks، read-back وbyte-length/SHA-256 verification؛ المصدر لا يُحذف ولا يتغير active disk.
- PostgreSQL Journal: migration 000020، revision/event store، upsert/delete capture في upload/delete/account deletion transactions، snapshot and ordered delta with delete-queue inspection. التفعيل الافتراضي Off.
- CI synthetic acceptance: Docker #711 على `7676cf651891a40258bdcb83ce380b66ef6ddd91` سجل SQLite Feature 178/1,957؛ PostgreSQL 33/587 (اختبارا S3 تم تخطيهما في هذا job فقط)؛ S3Mock 2/15 منفصلة؛ بقية البوابات الأربع SUCCESS.
- هذه الشريحة لا تمثل تكاملًا مع storage provider حقيقي ولا production inventory/copy/restore/cutover.
- Open in overall Phase12A: device/guest confirmed playlist and bookmark journal acceptance، local owner re-key عبر المخازن، Firebase exchange route/identity policy، unresolved playlist import contract; the Backend sharing/read API slice is now implemented on `00f809b`, while Flutter merge/preservation acceptance remains open. Client-local fixes تنتمي إلى Flutter repo؛ لا تغييرات عليه ضمن هذا التحديث.

## 12. تحديث متابعة القوائم — 29 نوفمبر 2026

مشاركة القوائم لم تعد فجوة Backend: أضيفت owner-scoped visibility control وpublic read route مع stable share-code وrevision journal، وأصبح عقد API المعلن 41 مسارًا. الاختبارات على `00f809b` اجتازت: SQLite 181/2,017، PostgreSQL 34/605 (مع تخطي حالتي S3 في invocation PostgreSQL فقط)، وS3Mock 2/15. Import remains missing: لا توجد start/status/cancel/commit endpoints، ولا TMDB/IMDb provider integration. لم يتغير مستودع Flutter.


## 13. مزامنة حالة Backend — 8 ديسمبر 2026

المصدر الحالي `3511b279a1f39a3adc4901e018fae5c819f8172d` اجتاز Docker #745 وSecurity #491 وAuthentication #367 وPint #489. أُعيد تدقيق الملفات التنفيذية والمسارات والاختبارات مع تقارير المراحل؛ لا توجد تغييرات API/migration بعد عقد `00f809bbad92c6a0709e159802cd8db0bd0c05b5`. Phase07 مكتملة وفق تقرير إغلاقها، لذلك لا تصنّف مزامنة progress بأنها غير معتمدة. تبقى Phase14/15 غير منفذة، وFirebase exchange وplaylist import غير موجودين، وPush/email الخارجيان غير عاملين. هذه المصفوفة تصف Backend فقط؛ مراجع التطبيق الواردة فيها تاريخية ولا تمثل فحصاً حديثاً للتطبيق وفق D-054.
