# المرحلة 12 — ترحيل البيانات والتحويل الإنتاجي والرجوع الآمن

**الحالة:** IN_PROGRESS — 12A Backend-neutral synthetic rehearsal slice (Neon-shaped PostgreSQL 18 legacy migration + encrypted backup/restore + full-schema restore) ACCEPTED on `05f7af0` / Docker #759. Phase12A overall remains IN_PROGRESS because device snapshot/ACK/conflict/cursor and Firebase/playlist gaps remain. 12B real source/target migration و12C cutover/hypercare تبقى WAITING_EXTERNAL/OWNER_APPROVAL؛ لا إنتاج ولا موافقة cutover.
**الاعتماديات:** 12A تعتمد على source inventory والمخطط والـmigrations والـCI المحايد؛ يمكن تنفيذها بالتوازي مع بقية أعمال Backend. 12B/12C فقط تنتظر D-051 وقرار الخدمات والمصدر/الوجهة وموافقة مستقلة.

## الهدف
نقل بيانات المستخدم الحالية إلى قاعدة الوجهة دون فقد هوية الحساب أو جلساته/بياناته، وتحويل API بأقل انقطاع ممكن مع وجود خطة rollback.

## العمل
1. جرد مصدر البيانات ووجهتها والإصدارات والمخططات وأحجام الجداول والفهارس.
2. إنشاء backup متسق ومشفر من المصدر والتحقق من integrity.
3. استعادة النسخة في بيئة معزولة ومقارنة counts وIDs والعلاقات والقيود.
4. اختبار migrations على clone ثم rehearsals كاملة متكررة.
5. تحديد استراتيجية التعامل مع الكتابات المتزامنة: maintenance/write freeze أو CDC/delta capture أو dual-write مدروس. لا تفترض أن dump واحدًا يلتقط التغييرات اللاحقة.
6. إعداد تقرير mapping لكل جدول/عمود والتحويلات ومخاطر البيانات.
7. تحديد نافذة cutover وشروط البدء والتوقف والرجوع ومَن يوافق.
8. إيقاف/تجميد الكتابات وفق الخطة وأخذ final backup/delta.
9. تنفيذ نقل البيانات والتحقق من row counts والـchecksums وعينات آمنة من السجلات الاصطناعية/المسموح بها.
10. اختبار login/profile/favorites/history/progress/sync/subscriptions بحسب الأنظمة المفعلة.
11. تحويل API domain أو routing إلى الوجهة الجديدة.
12. إبقاء المصدر القديم سليمًا للرجوع خلال فترة متفق عليها؛ لا تحذفه بعد نجاح أولي.
13. مراقبة أخطاء API وDB ومعدلات الطلب والlatency خلال hypercare.

## معايير القبول
- backup تم استعادته بنجاح قبل cutover.
- row counts/IDs/relationships ومؤشرات سلامة متفق عليها تطابق المتوقع.
- لا توجد كتابة معلقة غير ممثلة في الوجهة.
- smoke tests لكل الوظائف الأساسية ناجحة.
- rollback مجرب ومفهوم.
- موافقة المستخدم المباشرة موثقة لهذه الوجهة وهذا cutover تحديدًا.

## قاعدة حاسمة
لا تجرّب أو تنفذ migration على قاعدة الإنتاج الحقيقية خلال تطوير المراحل السابقة. لا تحذف Neon أو Render من الخطة التشغيلية حتى انتهاء فترة rollback وموافقة المستخدم.


## 2.1 — تحضير آمن قبل الترحيل: PostgreSQL synthetic backup/restore

**الحالة:** ACCEPTED — synthetic-only rehearsal on Docker #759 / `05f7af0` (10 ديسمبر 2026). القبول لا يمثل بدء ترحيل بيانات المستخدمين ولا يغير حالة المرحلة الكلية IN_PROGRESS / 12B WAITING_EXTERNAL.

- أضيف `scripts/postgres-backup-restore-rehearsal.sh` لتنفيذ تجربة محصورة بقاعدة PostgreSQL المؤقتة `raven23_test` على `127.0.0.1` ودور CI الاختباري المعروف. يرفض السكربت أي host/database/user/password مختلف، ولا يقبل عنوانًا خارجيًا أو قاعدة إنتاج.
- ينشئ قاعدتي مصدر ووجهة مؤقتتين بأسماء مرتبطة بـGitHub run، ويدخل بيانات اصطناعية فقط (3 حسابات، 4 media progress rows، و2 sync events).
- ينشئ PostgreSQL custom-format dump، يشفره بـAES-256-CBC مع PBKDF2-HMAC-SHA256 (200,000 iteration) ومفتاح عشوائي مؤقت لا يُحفظ أو يطبع، ثم يفك التشفير ويتحقق من تطابق SHA-256 للحمولة.
- يستعيد النسخة إلى قاعدة منفصلة، ثم يقارن أعداد السجلات وبصمات المحتوى والقيود والفهارس بين المصدر والوجهة، ويحفظ تقرير JSON خاليًا من الأسرار والبيانات الحقيقية كـCI artifact.
- يحذف قاعدتي المصدر والوجهة المؤقتتين عند الخروج، بما في ذلك مسار الفشل؛ لا يعد هذا backup خارجيًا معتمدًا أو restore لبيانات RAVEN23 الحقيقية.
- لا ينفذ cutover أو migration على production، ولا يقرأ بيانات أو أسرار إنتاجية.


**ملاحظة CI:** فشلت المحاولة الأولى على `19bbeea` قبل تنفيذ dump لأن صورة PostgreSQL Alpine لا تتضمن برنامج `openssl`. عولج ذلك بتثبيت الأداة داخل الحاوية المؤقتة قبل تشغيل السكربت؛ لا تسجل التجربة PASS إلا بعد التشغيل التالي ورفع JSON evidence بنجاح.


**التشخيص الثاني:** بعد تثبيت OpenSSL نجحت أوامر إنشاء الجداول وإدخال 3/4/2 صفوف اصطناعية، ثم خرج السكربت برمز 1 دون تحديد الخطوة التالية. أضيفت رسائل milestones وفحوصًا صريحة لكل من `pg_dump` والتشفير وفك التشفير و`pg_restore` وأعداد السجلات وبصمات المحتوى والقيود والفهارس. لا يتم تسجيل PASS قبل ظهور نتائج هذه الخطوات في CI.


## 2.2 — إغلاق preflight الاصطناعي والتحقق النهائي — 27 نوفمبر 2026

**الحالة:** PASS للتحضير الاصطناعي فقط؛ حالة Phase12 الكلية تظل `WAITING_DEPENDENCY`.

على main SHA `27cfcc9e577cca33c28e9845096a0c5564b02045` نجح Docker Validation [#45929855650](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45929855650)، وAuthentication [#45929855617](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45929855617)، وPint [#45929855622](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45929855622)، وSecurity [#45929855730](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45929855730). وظيفة التوقيع trusted-main اكتملت 17/17 خطوة.

- نجح round-trip للنسخة الاصطناعية المشفرة AES-256-CBC/PBKDF2-HMAC-SHA256، مع SHA-256 integrity check.
- تمت الاستعادة إلى قاعدة disposable منفصلة، وتطابقت 3 accounts و4 media progress rows و2 sync events، وجميع 10 constraints بما فيها اختبارات سلوك CHECK constraints، والفهارس.
- تقرير JSON: [artifact 15168436709](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45929855650/artifacts/15168436709).
- اجتازت تجربة rollback مسار HTTP 200 → 502 → 200 إلى الصورة السابقة، واكتملت خمس Sigstore attestations للصورة الحالية وSBOMها، وصورة rollback وSBOMها، وrelease manifest.
- حزمة الإصدار: [artifact 15168861287](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/45929855650/artifacts/15168861287).

هذه النتيجة لا تغطي مصدر بيانات حقيقيًا ولا تثبت backup أو restore إنتاجيًا، ولا تفوض cutover أو migration أو النشر. تبقى معايير القبول الرئيسية للمرحلة 12 كما هي في أعلى هذه الوثيقة.

## تحديث قرار التأجيل — Phase12 — 27 نوفمبر 2026

**الحالة:** WAITING_DEPENDENCY. نجح synthetic PostgreSQL encrypted backup/restore preflight على `27cfcc9`، لكنه لا يحقق شروط ترحيل قاعدة RAVEN23 الحقيقية.

بموجب D-050، يُؤجل اختيار مصدر/وجهة قاعدة البيانات ومزود الاستضافة والمنطقة وأي backup service إلى ما بعد أعمال تطوير Backend المستقلة عن المزود. لا يؤجل ذلك استمرار تحسين سكربت rehearsal والـmapping والـchecksums والخطط والاختبارات الاصطناعية التي لا تحتاج بيانات أو أسرار حقيقية.

- لا اتصال بقاعدة الإنتاج ولا قراءة أسرارها ولا أخذ backup منها في هذه المرحلة.
- لا اختيار target DB أو provider أو retention/RPO/RTO مفترض.
- لا تنفيذ migrations أو restore أو cutover على بيانات حقيقية، ولا تغيير DNS/API endpoint.
- قبل cutover لاحقًا: قرار مصدر/وجهة محددين، backup فعلي مشفر، restore إلى بيئة معزولة، مقارنة counts/IDs/relationships/constraints، معالجة delta/الكتابات المتزامنة، rollback rehearsal وموافقة مالك مباشرة تسمي الهدف والنافذة.

نجاح synthetic preflight وCI لا يغيّر حالة Phase12 إلى COMPLETE ولا يمنح تصريحًا للنقل.

## D-051 — توقيت إعادة فتح القرار بعد نهاية الخطة كاملة

لا يُطلب اختيار أي مزود أو منطقة أو خطة أو تكلفة عند إنهاء هذه المرحلة منفردة. جميع اختيارات المزودين تُؤجل إلى ما بعد الانتهاء النهائي من خطة تطوير Backend بالكامل. حتى ذلك الوقت يستمر العمل المحايد الذي لا يحتاج مزودًا، وتبقى معايير القبول التي تستلزم مزودًا حقيقيًا أو staging/device delivery مؤجلة ولا تُسجل COMPLETE. راجع phases/DECISIONS.md (D-050 وD-051).


## 2.3 — full-schema PostgreSQL backup/restore rehearsal — 28 نوفمبر 2026

التنفيذ: أضيف scripts/postgres-full-schema-restore-rehearsal.sh مع خطوة إلى .github/workflows/docker-build.yml. تستهدف الخطوة قاعدة raven23_test المؤقتة فقط بعد تنفيذ migrations واختبارات PostgreSQL، وتثبت من عدد ملفات migrations مقابل سجل Laravel قبل بدء الاستنساخ.

تسلسل الاختبار:
1. رفض التنفيذ ما لم تكن قيم PG host/port/user/password/database وقفل CI disposable مطابقة للقيم الثابتة داخل السكربت.
2. إنشاء clone مصدر من قاعدة CI المكتملة وtarget منفصل فارغ، مع تنفيذ CREATE/DROP عبر قاعدة الإدارة postgres وليس عبر اتصال بقاعدة القالب.
3. إنشاء custom-format pg_dump ثم تشفيره AES-256-CBC مع PBKDF2-HMAC-SHA256 (200,000 iteration)، فك التشفير والتحقق من SHA-256، ثم pg_restore إلى target مستقل.
4. مقارنة migration ledger، جرد public tables، تعريفات الأعمدة والقيود والفهارس والـsequences والـtriggers والـviews، ثم row counts وبصمة SHA-256 لمحتوى كل جدول.
5. نشر JSON aggregate-only يحتوي counts/hashes لا قيم rows؛ تنظيف قواعد المصدر والهدف والملفات المؤقتة.

حدود الإثبات: هذا rehearsal يثبت قابلية dump/restore للمخطط والصفوف الموجودة في PostgreSQL CI disposable فقط. لا يثبت حالة قاعدة إنتاج أو عدد مستخدميها، ولا يثبت تكاملًا مع مزود backup خارجي، ولا يختبر CDC/delta أو الكتابات الحية أو cutover. الاختبار أضيف في commit 46dd00bf9378436465bfec76fed4aaa1d8819ece واجتاز لاحقًا على current main commit 72730281a6c96208979e4c8a1eaa46fbc723dcdd ضمن Docker Validation #671. تقرير artifact سجل 23 migrations/ledger rows و34 public tables وتطابق schema/data manifests؛ artifact #15235408250 (SHA-256: 7cf5bf3ec6b5ce338e9c51e43a92fd7317e38339f41d4435e89b38a12cf91d05).

## 3 — مسار Phase12A / Phase12B / Phase12C

- 12A — Provider-neutral preparation (IN_PROGRESS): source inventory، migration ledger/schema inventory، mapping design، synthetic data fixtures، encrypted CI backup/restore، schema/data fingerprinting، rollback and consistency plan design دون حسابات أو أسرار خارجية.
- 12B — Real source/target migration rehearsal (WAITING_EXTERNAL): لا يبدأ إلا بعد انتهاء كل أعمال Backend المستقلة عن المزود، ومراجعة قرار الخدمات الموحد، واعتماد المالك لمصدر ووجهة محددين، ثم أخذ backup مشفر حقيقي واستعادته إلى بيئة معزولة بموافقة واضحة. يلزم إثبات delta/write-freeze semantics ومقارنة IDs والعلاقات والقيود.
- 12C — Production cutover and hypercare (WAITING_OWNER_APPROVAL): نافذة صريحة، موافقة مالك منفصلة، final backup/delta، validation/smoke tests، routing/cutover، rollback drill وفترة مراقبة متفق عليها. لا تنفذ الآن.

لا تعني حالة IN_PROGRESS في 12A أن بيانات Neon/Render أو Firebase أصبحت متاحة أو أن قرار مزود قاعدة البيانات قد فُتح.


## 4 — توثيق خريطة البيانات والـintegrity

توجد خريطة الجداول والحقول والقيود ومخاطر التشفير وحدود API export في `phases/PHASE-12-DATA-MAPPING-AND-INTEGRITY.md`.

النقاط التي لا يجوز إغفالها:
- API `GET /api/v1/user/data-export` يعيد format_version 3 لبيانات الحساب والملف والتفضيلات والأجهزة والوسائط الوصفية والمفضلة وسجل المشاهدة والقوائم؛ لا يحتوي كل سجلات DB ولا blob files ولا credentials. ليس database backup بديلًا.
- يلزم حفظ user IDs وUUIDs وidempotency/change receipts/tombstones/revisions والتوقيت UTC milliseconds والـappend-only ledgers.
- media blobs خارج PostgreSQL وتتطلب نقل bytes والتحقق من size/checksum بصورة منفصلة.
- push tokens وnotification payloads لها اعتماد تشفيري على APP_KEY؛ لا تغيير مفتاح/إعادة تشفير دون إجراء معتمد.
- المصدر الفعلي والوجهة الفعلية غير معتمدين؛ لا row counts إنتاجية معروفة.



## 5 — مصادر التطبيق المرشحة والفجوات المؤجلة

أضيف فحص مستودع تطبيق Flutter m5ham3ds/RAVEN23@387feafb4865d991223897088b82eacb7a42061a إلى خريطة البيانات. النتيجة ليست تحققًا من أي Firebase project حي:

- PRD قديم يصف Firebase Auth/Firestore مع collections users وusernames وbookmarks-v2.0 وrecently-watched-v1 وwellness-v1/{uid}/sessions وwellness-v1/{uid}/daily.
- العميل ما زال يحتوي LegacyFirebaseSession كجسر جلسة قديمة، وفي الوقت نفسه LaravelSyncCoordinator ينفذ sync إلى Laravel لبيانات bookmarks/recent/wellness/playlists؛ هذا يثبت انتقالًا في الكود، لا يثبت مصدر الحقيقة الحالي.
- قواعد SQLite المحلية تشمل bookmark/recent/wellness/playlist stores. guest data والعمليات غير المرفوعة قد تبقى على أجهزة المستخدمين، فلا يغطيها Backup PostgreSQL CI.
- توجد فجوة محتملة في Firebase Auth import: PRD يطلب firebase_uid/Firebase Scrypt fields/parameters، بينما مخطط Laravel الحالي لا يعرّف هذه الحقول أو Firebase Scrypt verifier. نسجل blocker إذا اختير Firebase مصدرًا لاحقًا؛ لا نعالجها ولا ننقل الأسرار الآن.
- mapping names differs بين PRD القديم والجداول الحالية؛ تفاصيله في phases/PHASE-12-DATA-MAPPING-AND-INTEGRITY.md.

تظل 12A IN_PROGRESS حتى اعتماد source-of-truth/domain mapping، وتحليل guest/offline device coverage، ومعالجة تصميم الفجوات المحايدة. 12B/12C تبقيان مؤجلتين كما هي.


## 6 — إغلاق بوابة اختبار full-schema sequence-state في Docker #675

Docker #675 اكتمل SUCCESS على commit 6750eac566c513c4fc97951f1b80cb7f54cd0c0a. يضم تقرير Phase12 schemaVersion 2: 23 migration files/ledger rows، 34 public tables، و21 sequence states متطابقة بين المصدر/الهدف (last_value/is_called). اجتازت مقارنات schema/data/sequence manifests؛ artifact #15236350311.

فشل Docker #674 في نفس الخطوة بسبب استخدام $2 غير الممرر تحت set -u؛ أصلح commit 6750eac مسار الملف وجعل Docker #675 يعيد التمرين بنجاح. كما اكتمل isolated rollback والتوقيع الموثوق. هذا لا يفتح 12B/12C ولا يغير شرط قرار المصدر/الوجهة وموافقة المالك.


## 7 — خريطة الحقول والتحويلات المحلية

توضح الوثيقة phases/PHASE-12-DATA-MAPPING-AND-INTEGRITY.md الآن مطابقة SQLite المحلية مع Laravel controllers والجداول، بما يشمل:
- movie/tv bookmarks إلى user_bookmarks metadata مع فصل media_type.
- movie/episode progress إلى user_recent_media مع progress fields وUTC millisecond timestamps وtombstones.
- wellness sessions إلى payload/changes/receipts، مع اشتراط mapping موثق من owner_id المحلي إلى الحساب المصادق عليه؛ daily aggregates يعاد بناؤها ويجب مقارنتها.
- playlists/items إلى جداول Laravel، مع فصل pending local operation queue عن receipts/change ledger المؤكدة على الخادم.

**فجوة عقد تحتاج قرارًا:** playlists.db تحتفظ source_provider/source_id/share_code/share_url، بينما PlaylistSyncController وroutes الحالية لا تستقبلها أو تعيدها. لا يجوز إسقاطها بصمت؛ يجب تقرير ما إذا كانت محلية/مؤقتة أم بيانات مستخدم متزامنة.

لا يعالج هذا التوثيق الفجوة ولا يغير API/schema؛ التنفيذ ينتظر قرار النطاق بعد مراجعة عقود Phase06 وPhase12.


## 8 — فجوة عقد Playlist import/sharing المكتشفة في كود العميل

مراجعة Flutter `PlaylistRepository` و`PlaylistRecord` أكدت أن العميل يتوقع:
- `PUT playlists/{id}/sharing`
- `GET shared-lists/{code}`
- `playlist-imports` لإنشاء عملية import، وعرضها، وإلغائها، ثم commit.

لكن routes الحالية في Backend تعرض `POST /sync/playlists` فقط؛ migration `user_playlists` لا تتضمن source/share/visibility columns؛ و`PlaylistSyncController::playlistPayload` لا يعيد حقول source أو share. كما يوثق Client أن `unavailable` تعني أن Backend لا يملك import endpoint بعد.

هذه فجوة عقد تحتاج قرار نطاق مع Phase06؛ لا ننفذ endpoint/schema أو نغير تطبيق Flutter ضمن مرحلة النقل قبل قرار صريح. لا تعتمد على حقول client-side كبيانات موجودة على الخادم، ولا تسقطها من SQLite عند full refresh دون سياسة واضحة.


## 9 — Revisions/cursors واحتفاظ tombstones

سياسات الخادم الحالية تؤثر على تاريخ المزامنة:
- Recently watched: tombstones تُحذف من الخادم بعد 90 يومًا، والعميل ينظف نسخته المؤكدة بعد 90 يومًا ويطلب full pull على الأقل كل 7 أيام. جهاز كان offline أكثر من retention يحتاج reconciliation خاصة؛ قد لا توجد tombstone قديمة في snapshot الجديد.
- Wellness: pagination cursor يتضمن user_id/revisions/snapshot_revision/last_id وموقع HMAC-SHA256 باستخدام APP_KEY. لا تنقل token بين حسابات أو APP_KEY مختلف؛ افتح full snapshot جديدًا.
- Bookmarks/playlists: checkpoints رقمية ومقيدة بمالك الحساب وبسجل revisions/operations؛ لا تنسخ cursor أو local checkpoint إلى وجهة جديدة من دون إعادة تأسيس revision baseline.
- Pending operations المحلية تحتفظ بـUUIDs نفسها وتُعاد idempotently؛ تبقى ملفات الجهاز الأصلية حتى ACK نهائي لكل عملية.

يجب تضمين offline-device cohort والـtombstone age والـlast-successful-sync وqueue depth في preflight measurement عندما يوافق المالك لاحقًا على مصدر بيانات فعلي. لا تتوفر هذه القياسات حاليًا ولا نفترضها.

## 10 — مخازن الجهاز المحلية ودمج guest/offline — 28 نوفمبر 2026

تم تدقيق تطبيق RAVEN23 قراءة فقط على SHA `387feafb4865d991223897088b82eacb7a42061a`. رأس app main الحالي وقت التدقيق `51f12760cc4e06a5651f7e07dbd89f774bafece4` يبعد commit واحدًا غيّر ملفي phases/README فقط؛ ملفات SQLite/sync المرجعية لم تتغير.

### 10.1 طوبولوجيا التخزين المحلية

| الملف | الجداول/المحتوى | العزل |
|---|---|---|
| `movies.db` | `movie_bookmark_table` | owner-suffixed عند تفعيل LibraryScope؛ guest يحتفظ بالمسار التاريخي. |
| `tv.db` | `tv_bookmark_table` | مثل أعلاه. |
| `recent_movies.db` | `recently_watched_movies_table` | progress وupdated/deleted UTC milliseconds وsynced flag. |
| `recent_episodes_v2.db` | `recently_watched_tv_shows_table` | episode ID مستقل عن series ID، مع progress/tombstones. |
| `playlists.db` | `playlists`, `playlist_items`, `playlist_operations`, `playlist_meta` | owner-suffixed عند تفعيل LibraryScope؛ schema v2 يحفظ share_code/share_url، والـplaylist row يحفظ source_provider/source_id. |
| `raven23_wellness_v1.db` | `wellness_sessions`, `wellness_daily_summaries` | ملف مشترك ثابت؛ كل صف معزول عبر owner_id. |

LibraryScope.enabled يبدأ false في التعريف، لكنه يُفعّل فعليًا في وضع Laravel sync العادي: AppRuntime.localDevelopment=false وENABLE_FIREBASE=false وRAVEN23_AUTH_ONLY=false افتراضيًا، فتُرجع MigrationFlags.fromRuntime المجموعة auth,ads,sync؛ يحسب buildInjector قيمة syncEnabled=true ثم يضبط LibraryScope.enabled=true عند owner change. لذلك حساب user:<id> يستخدم suffix `.laravel.<URI-encoded-owner>`. guest يبقى على المسار التاريخي؛ وLaravelSyncCoordinator.canSync يشترط owner يبدأ بـ user: ويطابق جلسة مصادقًا عليها، لذا guest يظل local-only حتى first login. Wellness لا يستخدم owner-suffixed filename بل owner_id داخل قاعدة واحدة.

### 10.2 سجل المزامنة خارج SQLite

`KvStore` يضع SharedPreferences في namespace `flixquest.laravel.v1.`، وهو مستقل عن SQLite. المفاتيح ذات أثر ترحيل تشمل:
- `sync.<owner>.bookmarks.known` و`sync.<owner>.bookmarks.deleted`: remote-known IDs وpending deletion journal.
- `sync.<owner>.bookmarks.last_synced` و`sync.<owner>.playlists.last_synced`: آخر مزامنة.
- `sync.<owner>.recent.cursor` و`sync.<owner>.wellness.cursor`: revision/time/full-pull metadata؛ cursor Wellness opaque وموقّع.
- `playlists.db/playlist_meta.checkpoint`: revision محلية مؤكدة وليست checkpoint صالحة للنقل إلى هدف آخر.
- `sync.guest.claimed_by` و`sync.guest.copied`: owner المستلم وsnapshots التي تمنع حذف نسخة ضيف تغيرت بعد النسخ.

لا تنقل revision أو cursor أو checkpoint كما هي إلى هدف جديد؛ أعد full snapshot/cursor بعد تعيين الهوية والمالك.

### 10.3 آلية guest merge المرصودة

- `LocalLibrary.copyInto` ينسخ كل صفوف bookmark/recent، ويستخدم conflict-ignore للbookmark، ويقارن updated_at_utc للrecent ثم يجعل النسخ المنقولة synced=0.
- `clearCopied` يحذف صفوف guest فقط إذا بقيت مطابقة حرفيًا للsnapshot؛ أي تعديل لاحق يحفظ النسخة الجديدة.
- `WellnessDatabaseController.moveOwner` يعيد ربط owner_id من guest إلى user:<id>، ويجعل الصفوف pending ثم يعيد بناء daily summaries من sessions.
- `PlaylistStore.moveInto` ينقل pending operations بحسب operation_id ثم يمسح guest store؛ التفاصيل والفجوة موضحتان أدناه.
- إذا فشل sync بسبب offline، تبقى guest claim ونسخ البيانات حتى retry ناجح؛ يوجد Flutter integration test يغطي bookmarks/recent/wellness في هذه الحالة.

### 10.4 مخاطر الحفاظ على بيانات الضيف التي تمنع قبول نقل الأجهزة

**RISK-12A-PLAYLIST-GUEST-CONFIRMED-STATE:**

`PlaylistStore.moveInto` يقرأ pending operations. إذا كانت القائمة فارغة يرجع دون نسخ أي شيء. وإذا وُجدت عمليات معلقة، ينسخ operation_id/body إلى account queue ثم ينفذ `clear()` على guest store، وهو ما يحذف playlists وplaylist_items وplaylist_operations وplaylist_meta. لا ينسخ confirmed lists/items أو source_provider/source_id/share_code/share_url. لكن sync coordinator الحالي يمنع Laravel sync لمالك guest؛ لذلك confirmed guest rows غير متوقعة في guest جديد على المسار الحالي، وقد تأتي فقط من إصدار أقدم أو مسار legacy آخر. إن كانت هناك pending operations مع confirmed rows فسيمسحها clear()، وإن لم توجد pending فسيتركها في ملف guest ولن تظهر ضمن ملف user الجديد.

هذا يثبت فجوة في منطق النقل/تغطية الاختبار، **ولا يثبت أن بيانات مستخدم فعلية فُقدت**؛ يلزم إثبات أن confirmed guest state غير ممكن في كل cohort أو إضافة اختبار نقل وحفظ صريح في مستودع RAVEN23 قبل قبول الجهاز.

**RISK-12A-BOOKMARK-GUEST-JOURNAL:**

bookmark known IDs وpending deletions موجودة في SharedPreferences منفصلة عن SQLite. مسار mergeGuest لا يُظهر نقلًا صريحًا للمفتاحين من guest إلى user scope. قد لا يؤثر ذلك على guest محلي لم يتصل بمصدر بعيد، لكن لا يمكن استبعاده قبل تحديد legacy/Firebase source.

**RISK-12A-WELLNESS-OWNER-MAPPING:**

Wellness يعيش في ملف مشترك ويعتمد ownership على owner_id؛ يجب أن يكون mapping guest إلى user:<id> موثوقًا. daily summaries مشتقة من sessions ويجب إعادة بنائها ومقارنتها، لا التعامل معها كمصدر مستقل.

### 10.5 متطلبات device preflight aggregate-only

عند السماح مستقبلًا بجمع دليل من جهاز، يكون التقرير مجمعًا بلا PII أو raw rows:
- app/source build SHA، schema versions، والملفات المتوفرة.
- counts لكل table: total، synced=0 pending، synced=1 confirmed، tombstones وأعمارها في buckets 0–7 / 8–30 / 31–90 / أكثر من 90 يومًا.
- playlist counts: confirmed lists/items، pending operation count، min/max queue sequence، counts لحقول source/share، وcheckpoint-presence فقط.
- wellness counts حسب owner scope، sessions pending/deleted، daily summary count ونتيجة rebuild validation.
- bookmark known/deletion journal counts، cursor-present flags، last successful/full sync times، وآخر server revision كدليل لا كقيمة تُنقل.
- تبقى operation UUIDs وraw owner IDs داخل نسخة مشفرة مصرح بها لاحقًا ولا تدخل التقرير العام.

لا نجمع telemetry أو نقرأ أي ملفات أجهزة الآن.

### 10.6 أثر النتائج على Phase12

- اكتمل source-code inventory لطوبولوجيا مخازن الأجهزة؛ لا توجد device-level row counts أو cohort evidence.
- Phase12A تبقى IN_PROGRESS بسبب source-of-truth المجهول، وguest confirmed-playlist state وbookmark journal coverage المفتوحين.
- Phase12B/12C تبقيان WAITING_EXTERNAL/OWNER_APPROVAL. لا مصدر/وجهة حقيقيين، ولا backup/restore حقيقي، ولا cutover أو provider selection.
- التقرير التفصيلي: `phases/reports/PHASE-12A-DEVICE-LOCAL-STORES-AND-GUEST-MERGE-REVIEW-2026-11-28.md`.
### 10.7 Legacy Firebase user owner re-key — RISK-12A-FIREBASE-OWNER-REKEY

- FirebaseSessionBridge يستهدف نقل owner من `user:<firebase uid>` إلى `user:<Laravel id>` بعد نجاح auth/firebase/exchange.
- callback الفعلي في `lib/main.dart` ينفذ WellnessDatabaseController.moveOwner فقط، ثم يعيد تحميل Wellness ويستدعي syncAll؛ لا ينقل ملفات bookmarks/recent/playlists أو SharedPreferences journals.
- قواعد SQLite الحسابية owner-suffixed؛ لذلك فتح owner جديد قد يستخدم ملفات مختلفة عن ملفات Firebase UID القديمة. بيانات المالك القديم قد تبقى خارج النطاق النشط.
- اختبار firebase_session_bridge_test.dart يستخدم callback fake ويؤكد تمرير المعرّفين فقط؛ لا يختبر نقل الصفوف أو الملفات. POST `/api/v1/auth/firebase/exchange` غير موجود في routes/api.php الحالية.
- عند fallback إلى login يدوي، mergeGuest يعالج guest owner فقط ولا يعيد ربط user:<firebase uid> القديم.

هذا خطر حفظ بيانات مشروط بمستخدمي Firebase القدامى، وليس دليلًا على فقد بيانات حية. يجب إكمال عقد exchange/re-key واختبار اصطناعي لكل المخازن والـjournals قبل قبول cohort legacy.

## 9. Phase12A — synthetic device merge and snapshot/delta acceptance

The next provider-neutral workstream is specified in `phases/PHASE-12A-DEVICE-MERGE-AND-SNAPSHOT-ACCEPTANCE.md`. It covers confirmed and pending playlists, bookmark journals, legacy Firebase owner re-key, tombstone retention, idempotent ACK/replay, owner isolation, aggregate-only preflight manifests, and cross-store snapshot/delta boundaries.

**Current status:** specification complete; client implementation and test execution pending. This does not close Phase12A, authorize changes to the Flutter repository, or open Phase12B/12C. Real source/target selection, backup, restore, delta capture, and cutover remain blocked by D-051 and explicit owner approval.

## 10. Legacy Firebase session exchange — provider-neutral design handoff

The client-expected exchange contract is now documented in `phases/PHASE-12A-FIREBASE-SESSION-EXCHANGE-CONTRACT.md`. The Backend currently lacks the route and a durable Firebase UID mapping; the Google verifier cannot validate Firebase tokens. Account linking by email alone is prohibited, and a client-side pending owner-rekey retry state is required before any successful exchange can be considered data-safe.

This is a design handoff only. Do not implement/enable the route, choose a Firebase project, add credentials, or perform migration until the identity/source policy and owner approvals are explicit. It does not change 12B/12C status.

## 11. Private media objects are a separate backup/restore domain

PostgreSQL backup/restore is insufficient for user media: table `user_media` holds metadata, while the bytes are stored separately through `PrivateObjectStorage`. Before any real migration, reconcile every row with an object and verify byte length and SHA-256, owner path and private access. The current repository default is a local private disk; actual deployment disk/provider is not verified.

The execution contract, synthetic test matrix, public-artifact privacy rules, and copy/read-back/rollback sequence are in `phases/PHASE-12A-PRIVATE-MEDIA-OBJECT-MIGRATION-AND-INTEGRITY.md`.

No real production media inventory or copy was run. A provider-neutral synthetic Backend implementation and rehearsal has since passed: manifests, bounded copy/read-back integrity, S3Mock, PostgreSQL snapshot/delta journal, and synthetic backup/restore/rollback. This does not identify the deployed source disk or target provider and does not count as a live inventory or real copy. Real source/target approval, provider decision, and source-retention period remain prerequisites; do not use orphan cleanup as a migration mechanism.

## 12. Backend private-media synthetic acceptance — 29 November 2026

The provider-neutral private-media Backend slice is now implemented and CI-verified on `m5ham3ds/RAVEN23-BACKEND@e17d2d0ee1735eed3ec86f8f3e465c1b534383d9`.

- Docker #705, Pint #449, Authentication #327 and Security #451 all succeeded on that exact SHA.
- Manifest builder/validator, bounded copy/read-back verifier, aggregate-only reports, PostgreSQL journal/snapshot/delta and delete-queue handling passed their synthetic Feature/Integration tests.
- S3-compatible object storage and the copy/read-back verifier passed against a disposable S3Mock service, never a real bucket.
- PostgreSQL encrypted synthetic backup/restore and full-schema restore passed on disposable CI databases. The evidence contains aggregate counts and fingerprints only; row values were excluded.
- Isolated rollback rehearsal and the trusted-main signed release evidence completed successfully.

This is not a source inventory or production transfer. No deployed disk/bucket was identified, no production data or credential was accessed, no provider was selected, no destination was switched, and no source cleanup or deployment occurred. Phase12A overall remains IN_PROGRESS because device/guest merge, bookmark/playlist journals, cross-store owner re-key, and legacy Firebase owner-rekey/exchange acceptance remain open. Phase12B/12C remain WAITING_EXTERNAL/OWNER_APPROVAL under D-050/D-051.

## 12. Backend private-media synthetic acceptance update — 29 نوفمبر 2026

الشريحة التي كانت مواصفة تصميم في تحديث 28 نوفمبر أصبحت منفذة ومثبتة باختبارات اصطناعية على Backend:
- manifest builder/validator وbounded batches بحد 500 object.
- full metadata/object inventory reconciliation وbyte-length/SHA-256 source verification.
- copy إلى destination عبر adapters محددة صراحةً مع collision/idempotency check وread-back integrity؛ لا source delete ولا active disk switch.
- PostgreSQL snapshot/delta journal مع upload/delete events ومراقبة delete queue.
- S3Mock copy/read-back وPostgreSQL snapshot/delta integration وsynthetic DB/full-schema restore وisolated rollback/signing.
- آخر قبول إضافي: حذف حساب اصطناعي يملك ملفين، والتأكد من تسجيل upsert/upsert/delete/delete revisions 1–4 وجدولة حذف الملفين.

**بوابات CI على `7676cf651891a40258bdcb83ce380b66ef6ddd91`:** Docker #711، Security #457، Authentication #333، Pint #455 — SUCCESS؛ Docker سجل SQLite 178/1,957، PostgreSQL 33/587 (S3 tests skipped in this invocation)، وS3Mock منفصل 2/15.

هذا لا يمثل inventory أو backup أو copy حقيقيًا لملفات production. لم يُعرف active source disk/provider؛ تبقى source/target approval و12B/12C وFirebase identity exchange وdevice-local merge gaps مفتوحة.

## 13. Neon PostgreSQL 18 legacy rehearsal accepted — 3 December 2026

The Neon-shaped rehearsal now passes on Backend `main` commit `c3c885dd6c1df526882aa6de735135df366070df`.

- Docker #737, Security #483, Authentication #359 and Pint #481 all completed successfully on the exact SHA.
- The CI rehearsal reproduced the 10-table/9-entry Neon legacy shape using synthetic rows and a disposable PostgreSQL 18 service.
- All 17 repository migrations absent from the existing Neon ledger were applied once; the historical orphan ledger entry was retained.
- Synthetic account, Sanctum token/device, session, cache and queued-job records were preserved; a second migrate pass was idempotent.
- Full-schema and encrypted backup/restore CI rehearsals also passed in disposable databases; signed release evidence and rollback inputs were verified.

**Production boundary remains closed:** this does not migrate Neon or prove production row-level safety. No backup from the real Neon branch has been created or restored. Before any live migration, establish and verify an encrypted backup, restore it into an isolated target, compare schema/data/constraints/sequences, review the 17 pending migrations and backfills, and obtain explicit owner approval. Keep migration credentials separate from the web runtime.

The owner-supplied Render URI was matched by hostname/endpoint to the existing Neon project and database. Its credential is not stored in Git. The role name supplied is `neondb_owner`, which must not be used as the ordinary least-privileged API role; the project needs separate application and migration roles. Neon endpoint metadata reports `pooler_enabled=false` while the supplied host uses the `-pooler` alias, so verify the intended connection mode before acceptance. Render auto-deploy remains disabled; no deploy, environment mutation, or production migration occurred.


## 14. Latest exact-main validation and no-go boundary — 3 December 2026

On repository SHA `ac4d262e6652894e96cc6edb13085aabc8131e28`, Docker #738, Security #484, Authentication #360 and Pint #482 all completed successfully. Docker validation passed 32/32 steps; trusted-main release evidence passed 16/16. The Neon-shaped PostgreSQL 18 rehearsal applied 17 pending migrations to synthetic legacy data, preserved the old ledger row and synthetic token/session/cache/queue records, and passed a second idempotent migration run. Synthetic encrypted/full-schema restore and isolated rollback also passed.

This completes the current Backend-owned synthetic schema-rehearsal slice, not Phase12A or a real migration. Phase12A remains IN_PROGRESS due client-local merge/re-key gates (D-054), Firebase identity decisions and the unresolved playlist-import contract. Phase12B remains WAITING_EXTERNAL until an approved source/target and verified encrypted production backup/restore/data comparison exist. Phase12C remains WAITING_OWNER_APPROVAL; no live cutover is authorized. Phase13B remains WAITING_DEPENDENCY. No next executable phase was opened on this pass because every remaining gate requires either the owner's explicit scope/contract decision or a separately authorized production operation.


## 15. Client guest/device transfer acceptance slice — 3 December 2026

The owner explicitly reopened a narrow scope in m5ham3ds/RAVEN23 for playlist transfer, guest merge, bookmark journals, legacy Firebase local owner re-key, and their tests. This is a limited exception to the earlier D-054 repository-closure instruction; it does not authorize unrelated application work.

**Application evidence**
- App main commit: https://github.com/m5ham3ds/RAVEN23/commit/a5520b2a562c28ea76134a54ddc570cd518322f8
- CI #340: https://github.com/m5ham3ds/RAVEN23/actions/runs/47210162445 — SUCCESS on the exact SHA, zero failed/skipped/cancelled steps.
- Flutter focused pre-build suite: 516 passed.
- Android contract suite: 25 passed from JUnit XML (3 Mihon ABI + 22 offline-download/Media3); zero failures, errors, or skipped cases.
- Release-mode ARM64 APK built and audited: 45.64 MiB (47,859,558 bytes), native ABI arm64-v8a only, 6 native libraries. Package metadata: com.m5ham3d.raven23, versionName 4.4.0, versionCode 12.
- APK artifact 15776194713 is attached to CI #340. The APK uses the CI development signing key and local build defines; it is a build/test artifact, not a production-signed distribution release or proof of in-place upgrade compatibility.

**Accepted client-owned slice**
- PlaylistStore.moveInto now copies confirmed playlist rows, items, source/share metadata, and pending operations into the destination store transactionally; operation IDs are deduplicated. It rejects orphan item rows rather than silently dropping them.
- Guest merge now unions bookmarks.known and bookmarks.deleted journals into the destination namespace; guest journals are cleared only after the complete sync succeeds. Playlist sync success now participates in the guest cleanup decision.
- Firebase local re-key now covers the four LocalLibrary stores, bookmark journals, playlists/operations, and Wellness owner rows. The coordinator uses a durable owner-rekey marker and retains the source LocalLibrary/bookmark journals until sync succeeds.
- FirebaseSessionBridge persists the pending owner move before calling the transfer callback; a temporary failure or missing callback leaves the legacy Firebase session and marker available for retry without repeating the Laravel exchange.
- The workflow focused test inventory now includes bookmark repository and playlist sync coverage.

**Remaining Phase12A acceptance gaps — not accepted by this run**
- PL-002/PL-003/PL-006/PL-007: prove pending queue/source snapshot retention through durable remote ACK and unchanged-source verification, partial ACK/process-death recovery at each transfer boundary, and writes that occur after the snapshot but before cleanup.
- PL-005: same stable playlist ID with differing content must stop without deleting either copy and produce a deterministic conflict record. Current source-version/equal-version merge logic has not passed that conflict matrix or an owner-approved resolution policy.
- BM-003: prove duplicate destination operation/deletion reconciliation cannot erase a newer tombstone or resurrect a stale bookmark across every interleaving.
- OWN-003/OWN-004: explicitly invalidate legacy owner cursors/checkpoints before a full pull and verify sequential account switches, logout, revocation, retry, and no cross-owner leakage across all stores.
- SNAP-001/SNAP-002 and DELTA-001/DELTA-002: no global six-store write barrier, aggregate-only versioned manifest validator, durable cross-store change log/high-water delta replay, or stale-source cursor rejection has been accepted yet.
- The Flutter bridge HTTP exchange tests use synthetic responses. Backend still has no live POST /api/v1/auth/firebase/exchange route or approved Firebase project/UID/revocation policy; therefore this is local owner-rekey acceptance after a simulated successful exchange, not end-to-end Firebase authentication acceptance.

**Boundary**
- No Backend routes, migrations, Domain/API contracts, provider configuration, production database, Render deployment, or Neon data were changed by this client slice.
- Phase12A remains IN_PROGRESS. Phase12B remains WAITING_EXTERNAL; Phase12C remains WAITING_OWNER_APPROVAL; Phase13B remains WAITING_DEPENDENCY.
- This slice does not change the production backup/restore, source/target, owner go/no-go, or cutover requirements.

## 2.4 — اعتماد database-integrity rehearsals على CI — 10 ديسمبر 2026

على main SHA 05f7af0 نجحت بوابات Docker #759 / Security #505 / Authentication #381 / Pint #503 على الالتزام نفسه، كما نجح trusted-main signing job داخل Docker.

1. Neon-shaped PostgreSQL 18: 25 migration files مقابل fixture ledger من 9 rows؛ 17 pending migrations طُبقت، وبقي historical ledger row محفوظاً. final ledger = 26 rows؛ إعادة migrate نجحت كـno-op. بيانات الحساب/token/session/cache/job/profile/preferences/device اصطناعية.
2. Encrypted backup/restore: custom-format PostgreSQL archive، AES-256-CBC + PBKDF2-HMAC-SHA256/200,000، checksum round-trip صحيح؛ الاستعادة إلى قاعدة منفصلة طابقت 3 accounts / 4 media / 2 events، و10 constraints including behavioral CHECKs، والفهارس والبصمات.
3. Full-schema restore: تطابق migration ledger وpublic table inventory وschema definitions وsequence state وrow counts وper-table fingerprints.
4. Related suites: SQLite Feature 188/2,070؛ PostgreSQL integration 34/605 (2 S3-specific skipped داخل هذا suite)؛ S3Mock منفصل 2/13؛ full-schema rehearsal feature pass 181/2,017.
5. Evidence: [synthetic restore reports artifact](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/48420690219/artifacts/16340894583)؛ [signed immutable release bundle](https://github.com/m5ham3ds/RAVEN23-BACKEND/actions/runs/48420690219/artifacts/16341158898).

### حدود القبول
- لا يمثل هذا PostgreSQL/Neon production backup أو restore، ولا يثبت أعداد/محتوى قاعدة الإنتاج الحالية.
- P0-02 يبقى PRODUCTION HOLD: يجب تحديد المصدر/الهدف الفعليين، أخذ backup معتمد ومشفر، restore مستقل، reconciliation للـledger/schema/data، وخطة forward migration وموافقة المالك.
- لا migration حقيقية أو cutover أو deployment أو DNS/provider/secret changes.
- المرحلة النشطة التالية داخل خطة ما قبل الإطلاق هي Section D — Sync, Snapshot & Contracts، Backend فقط. تفاصيل owner/device merge لا تُستكمل في مستودع التطبيق بسبب D-054.

## 10 — Section D backend sync/snapshot contract audit — 10 ديسمبر 2026

تم تدقيق النطاقات الخمسة الحالية:
- Bookmarks: per-owner revision, operation hash/replay receipt, tombstones, bounded delta pages pinned to requested revision.
- Playlists: per-owner revision, idempotent operation log, base-version conflicts, high-water pagination.
- Preferences: per-owner row revision and unique operation receipts.
- Recently watched: timestamp-based conflict resolution/tombstones and revision pull; tombstone purge after 90 days relies on client full-pull cadence, with no server retention-floor enforcement or pull pagination.
- Wellness: append-only change journal, daily rebuild, HMAC cursor bound to owner/snapshot and stable page tests.
- Private media: independent journal lock/high-water and ordered delta with revision-gap detection.

النتيجة والفجوات التفصيلية في `PRELAUNCH-SECTION-D-SYNC-SNAPSHOT-CONTRACT-AUDIT-2026-12-10.md`. Phase12A تبقى IN_PROGRESS؛ لا global snapshot acceptance أو per-device ACK، ولا تغيير runtime/API/schema في هذا التدقيق. D1 contract proposal يسبق التنفيذ.
