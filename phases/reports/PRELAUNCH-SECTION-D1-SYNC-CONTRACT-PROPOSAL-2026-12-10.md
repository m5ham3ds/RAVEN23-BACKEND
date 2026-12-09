# Section D1 — مقترح عقد موحد للمزامنة والـSnapshot والـACK

**التاريخ:** 10 ديسمبر 2026  
**الحالة:** DRAFT — design proposal only; NOT APPROVED FOR IMPLEMENTATION.  
**المستودع:** m5ham3ds/RAVEN23-BACKEND  
**الفرع:** main فقط  
**مراجع التدقيق:** 05f7af0f3f1254f488bca87fe95f4f3cc2a5cf4e ونتائج Section D audit.

## 1. الهدف

توحيد القواعد بين نطاقات Bookmark وPlaylist وPreferences وRecentlyWatched وWellness وPrivateMedia دون كسر واجهات v1 الحالية، وإضافة دليل واضح على:
- أي مالك ونطاق تنتمي إليه كل لقطة/صفحة؛
- ما هو high-water revision الذي تم تثبيته للـsnapshot؛
- أين وصل كل جهاز في تنزيل delta؛
- متى يجب رفض incremental pull وطلب full resync؛
- متى يجوز الاحتفاظ بالـtombstones أو حذفها.

هذا مقترح عقد، وليس إذناً بإضافة route أو migration أو تغيير runtime.

## 2. المبادئ المقترحة

1. **Per-domain contract, explicit owner scope:** كل cursor وACK يحمل domain واضحاً ويُربط بالمالك المصادق عليه؛ لا يؤخذ owner ID من request body.
2. **Stable snapshot boundary:** يلتقط الخادم snapshot_revision مرة واحدة قبل paging، وتظل كل الصفحات مقيدة به حتى نهاية snapshot.
3. **Signed opaque cursor:** لا يعتمد clients الجدد على رقم auto-increment خام؛ cursor جديد يحمل version/domain/owner/since/snapshot/last-change marker ويُوقّع بـHMAC. عند فشل التحقق أو اختلاف النطاق/المالك/نافذة revision، يطلب full resync ولا يعيد صفحة جزئية.
4. **Upload ACK ≠ download ACK:** operation receipt للرفع يثبت معالجة العملية فقط. لا يُعدّ جهاز قد استهلك delta لمجرد أنه أرسل upload أو استلم HTTP 200.
5. **Monotonic device ACK:** ACK لكل جهاز/نطاق يتقدم فقط؛ لا يقبل server revision أكبر من الذي أصدره الخادم، ولا يسمح بالرجوع إلى revision أقدم.
6. **Retention follows ACK:** لا يُحذف tombstone/change record الذي قد يحتاجه جهاز نشط قبل إثبات ACK أو انتهاء صلاحية الجهاز وفق سياسة احتفاظ معتمدة.
7. **Full resync is explicit:** أي checkpoint أدنى من retained floor، أو cursor invalid، أو source/owner change، يعيد نتيجة واضحة تتطلب full reconciliation قبل اعتبار delta متزامناً.
8. **No global device snapshot claim without a device write barrier:** snapshot المحلي للمخازن الستة يحتاج barrier وmanifest على الجهاز؛ revisions المنفصلة في Backend ليست global snapshot.

## 3. Cursor v2 — proposed wire contract

### Request fields (opt-in)

- sync_contract_version: 2
- since_revision: integer >= 0
- cursor: opaque signed string or null
- limit: bounded positive integer

تبقى حقول operations الحالية وoperation UUIDs وpayload hashes كما هي.

### Signed cursor claims (server-owned)

- version
- domain
- owner_id من جلسة Sanctum المصادق عليها
- device_id من current Sanctum token metadata / registered device، وليس من حقل غير موثوق
- since_revision
- snapshot_revision
- last_change_id
- issued_at

يُوقّع payload باستخدام HMAC. لا يُعامل base64 على أنه تشفير؛ إذا أريد منع كشف claims فيجب استخدام token encryption/ciphertext بدلاً من الاكتفاء بالتوقيع. لا يتضمن cursor أي payload rows أو بيانات شخصية.

### Response fields (additive)

- server_revision وsnapshot_revision
- has_more
- next_cursor (opaque signed cursor v2)
- requires_full_sync (boolean)
- sync_error أو error بقيم ثابتة مثل cursor_invalid وcursor_expired وrevision_ahead

### Compatibility transition

- لا يُحذف أو يُعاد تفسير integer cursor الحالي في v1.
- v2 لا يصبح افتراضياً قبل مراجعة عقد العميل واعتماده واختبارات التوافق.
- يمكن تشغيل v1 وv2 بالتوازي خلال انتقال محدد، ثم إزالة v1 فقط بعد قرار deprecation وإثبات عدم وجود عملاء يعتمدون عليه.
- لا تتغير دلالات since_revision أو until_revision الحالية في هذا المقترح دون اختبار contract صريح.

## 4. Device-scoped download ACK — proposed model

الموجود حالياً user_devices يثبت تسجيل الجهاز وfirst/last seen، لكنه لا يحفظ sync checkpoints. المقترح مفهوم جدول باسم user_device_sync_checkpoints:

- user_id
- user_device_id (foreign key إلى جهاز مسجل للمالك)
- domain
- acknowledged_revision
- last_full_snapshot_revision
- last_acknowledged_at
- updated_at

**ACK semantics:**
1. لا يقبل ACK إلا من جلسة مصادق عليها، ويُستخرج الجهاز من access token/registry الحالي.
2. ACK لا يتجاوز snapshot revision الذي أصدره Backend لهذا الجهاز والنطاق.
3. duplicate ACK لنفس revision idempotent؛ regression إلى revision أقدم مرفوض أو no-op مع سجل واضح.
4. إلغاء جهاز/إبطال token يجعل checkpoint غير نشط وفق سياسة owner/session revocation، ولا يؤدي تلقائياً إلى حذف tombstones قبل انتهاء retention policy.
5. ACK يخص delta الذي تم تطبيقه durable على الجهاز؛ لا يساوي قبول queue أو نجاح upload.

لا يُنشأ الجدول أو endpoint قبل اعتماد owner/device semantics وتوافق العميل.

## 5. Retention floor وtombstone safety

المقترح أن يحتفظ كل domain بقيمة minimum_retained_revision (أو equivalent retention watermark) لا تتراجع.

- قبل حذف tombstone/change row، يتحقق الخادم من ACKs للأجهزة النشطة بحسب سياسة retention المعتمدة.
- إذا كان checkpoint الوارد أقل من minimum_retained_revision، يرد الخادم بعلامة requires_full_sync=true وسبب checkpoint_expired.
- في v2، لا يطبق الخادم stale incremental operation batch قبل اكتشاف checkpoint المنتهي؛ يحتفظ العميل بعملياته الأصلية ويعيدها بعد full reconciliation بنفس operation IDs.
- الأجهزة التي لم تتصل طويلاً تحتاج سياسة صريحة: إبقاء tombstones، أو اعتبار الجهاز expired وفرض full sync عند عودته، أو إبقاء سجلات محذوفة كـcompaction markers. لا يختار التنفيذ أحد هذه السياسات بالتخمين.

هذا مهم خصوصاً لـRecentlyWatched حيث يحذف Backend tombstones بعد 90 يوماً بينما يعتمد حالياً على client full-pull cadence دون server floor.

## 6. RecentlyWatched bounded pull — proposed opt-in

يُضاف paging فقط تحت contract v2:
- limit من 1 إلى 200 أو حد يتفق عليه بعد قياس payload.
- snapshot_revision يثبت قبل الصفحة الأولى.
- cursor موقّع يثبت آخر change/row marker.
- has_more/next_cursor للصفحات اللاحقة.
- أي write بعد snapshot revision لا يظهر ضمن نفس الصفحة/اللقطة؛ يظهر في sync لاحق.
- تبقى upload batch limit الحالية مستقلة عن pull page limit.

يظل v1 غير متغير خلال الانتقال.

## 7. Device-wide manifest and local write barrier

هذا المسار لا ينبغي تنفيذه كـBackend endpoint حالياً؛ المخازن المحلية والقواعد المنفصلة وSharedPreferences journals تقع في Flutter. عند إعادة فتح D-054، يجب أن يشمل العقد المحلي:
- write barrier يغطي stores والجورنالات مع epoch واحد؛
- schema/integrity/availability per store؛
- row counts فقط وفئات pending/confirmed/tombstones؛
- no raw IDs, UIDs, media IDs, titles, URLs, share codes, operation UUIDs, tokens, row JSON or low-entropy hashes؛
- أي store مفقود/معطوب/unsupported => NOT_READY؛
- after-snapshot writes إما durable delta بعد watermark أو إعادة snapshot؛
- ACK/cleanup لا يحدث إلا بعد copy durability + destination verification + unchanged source snapshot + durable ACK.

## 8. Acceptance matrix for contract v2

- cross-owner cursor rejected; no rows disclosed or skipped silently;
- cross-domain and mismatched-since cursor rejected;
- tampered/expired cursor returns explicit full-sync requirement;
- stale checkpoint below floor cannot advance or erase source state;
- duplicate upload/ACK is idempotent; conflicting operation ID payload rejected;
- ACK cannot exceed issued snapshot and cannot regress;
- tombstone is retained until all active devices ACK or approved expiry/compaction rule applies;
- RecentlyWatched v2 pages stay pinned to one high-water revision under concurrent writes;
- legacy v1 tests remain unchanged and pass during migration;
- all behaviors run on SQLite and PostgreSQL under restricted application role.

## 9. Approval and implementation gate

**Not approved for implementation yet.** Required decisions:
1. Confirm whether v2 is additive opt-in and the duration of v1 compatibility.
2. Approve device identity source from Sanctum token + user_devices.
3. Approve active-device and expired-device retention policy.
4. Approve the full-resync response and whether upload operations are rejected before writes when checkpoint is expired.
5. Reopen D-054 only if local snapshot manifest/write-barrier implementation and Flutter tests are authorized.

Until these decisions are recorded, keep existing production behavior unchanged, preserve source rows/tombstones according to the current code, and do not create routes, tables, migrations, or secrets for this proposal.
