# تقرير تدقيق القسم D — Sync, Snapshot & Contracts

**التاريخ:** 10 ديسمبر 2026  
**المستودع:** \`m5ham3ds/RAVEN23-BACKEND\`  
**الفرع:** \`main\` فقط  
**رأس المصدر البرمجي الذي تمت مراجعته:** \`05f7af0f3f1254f488bca87fe95f4f3cc2a5cf4e\`  
**رأس الوثائق قبل هذا التقرير:** \`b68a3c289753207a18ebbfb582c156b973d477b3\`  
**الحالة:** AUDIT COMPLETE FOR CURRENT BACKEND SURFACE; D REMAINS IN_PROGRESS — no runtime/API/schema change is included in this audit.

## 1. نطاق التدقيق

تمت مراجعة Controllers وmigrations وFeature/Integration tests التالية:

- \`BookmarkSyncController\` و\`BookmarkSyncTest\` و\`PostgresBookmarkSyncTest\`
- \`PlaylistSyncController\` و\`PlaylistSyncTest\` و\`PostgresPlaylistSyncTest\`
- \`PreferenceSyncController\` و\`PreferenceSyncTest\` و\`PostgresPreferenceSyncTest\`
- \`RecentlyWatchedSyncController\` و\`RecentlyWatchedSyncTest\` و\`PostgresRecentlyWatchedSyncTest\`
- \`WellnessSyncController\` و\`WellnessSyncTest\` و\`PostgresWellnessSyncTest\`
- \`PrivateMediaMigrationSnapshotService\` و\`PrivateMediaMigrationJournal\` واختبارات snapshot/delta.
- migrations الخاصة بـ\`user_sync_revisions\` وعمليات/تغييرات النطاقات.

لم يتم فحص أو تعديل مستودع Flutter؛ D-054 يظل حاكماً. كما لم يتم تعديل API manifest أو database schema أو runtime code في هذا التدقيق.

## 2. ما هو موجود ومثبت حالياً في Backend

| المجال | السلوك الموجود | الدليل الحالي |
|---|---|---|
| Bookmarks | owner-scoped domain revision، operation UUID مع payload hash، replay آمن، stale-write conflict، وحذف ممثل كتغيير/tombstone. | Feature tests للـfull/delta/replay/op-ID reuse/tombstones؛ اختبار pagination يثبت \`until_revision\` عند وصول كتابة جديدة. |
| Playlists | owner-scoped revision row، operation UUID/fingerprint، payload reuse rejection، base-version conflicts، change stream، وحالة snapshot محددة بـ\`until_revision\`. | اختبارات CRUD والتعارض والحذف/reorder/idempotency؛ pagination test يثبت استبعاد الكتابات بعد high-water mark. |
| Preferences | revision على صف التفضيلات، operation receipt unique لكل مالك، رفض stale writes وتكرار UUID مع payload مختلف. نطاق الحساب محصور بالـlocale/timezone. | Feature/PostgreSQL tests للـfull/incremental/replay/stale conflict/owner scope. |
| Recently watched | LWW باستخدام UTC timestamps، tombstones، إقرار upload row، منع clock skew أكبر من 24 ساعة، batch upload بحد 450. Pull ينفذ ضمن transaction ويقرأ revision متسقاً. | اختبارات stale progress/tombstone wins/resurrection prevention/revision ahead/owner isolation. |
| Wellness | upload receipts، rebuild للـdaily summaries من sessions، per-owner revision، signed HMAC cursor يربط version/user/since/snapshot/last ID، وdelta paging تحت snapshot revision ثابت. | Feature وPostgreSQL tests للـlost-response replay، تعدد الأجهزة، cursor corruption، owner scope، والكتابة الجديدة بين الصفحات. |
| Private media | write barrier مستقل عبر \`PrivateMediaMigrationJournal\`، snapshot يطابق metadata مع object bytes/checksum، وdelta journal مرتب يتحقق من كل revision مع delete-queue guard. | \`PrivateMediaMigrationSnapshotTest\` يثبت snapshot+delta/replay وفجوات journal وpending deletes. |

هذه الأدلة تثبت عقوداً **لكل نطاق منفصل**؛ ولا تثبت وجود snapshot موحد لجميع مخازن الجهاز.

## 3. الفجوات المثبتة أو التي لم يثبت إغلاقها

### D-01 — لا توجد global snapshot epoch أو device-wide write barrier في Backend

- \`user_sync_revisions\` يفرض uniqueness على \`(user_id, domain)\`، أي revision منفصل لكل نطاق؛ لا يوجد global user snapshot revision يجمع bookmarks/recent/playlists/preferences/wellness/private media.
- private-media journal له revision state مستقل، ولا ينسق high-water mark مع باقي النطاقات.
- مواصفة Phase12A تقول إن قواعد SQLite الأربع وPlaylistStore وWellness وSharedPreferences تحتاج coordinated local-write barrier وmanifest epoch واحد. هذا العمل محلي للتطبيق ويقع خارج D-054.
- لا يوجد aggregate-only six-store manifest validator أو durable cross-store delta/replay contract مقبول حالياً.

**النتيجة:** لا يجوز وصف لقطات النطاقات الحالية بأنها لقطة جهاز واحدة متسقة.

### D-02 — cursor semantics غير موحدة

- Wellness يستخدم HMAC-signed cursor يربط المالك وsince-revision وsnapshot-revision وlast ID، ويرفض cursor التالف أو الخارج عن نافذة snapshot.
- Bookmarks وPlaylists يستخدمان cursor عدديّاً (auto-increment change ID) مع owner filter على الاستعلام و\`until_revision\` high-water.
- owner filtering يمنع تسريب صفوف مالك آخر في هذه الاستعلامات، لكن cursor العددي نفسه غير موقع ولا يتضمن owner/domain/snapshot claims. لا توجد حالياً اختبارات مقابلة لcursor تالف أو منقول بين مالكين في هذين المجالين.
- لذلك يمكن لقيمة cursor خاطئة/قديمة أن تتسبب في تخطي أحداث المالك نفسه؛ لم يثبت في هذا التدقيق وجود كشف بيانات بين المالكين.

**الإجراء المطلوب:** عقد موحد لـowner-bound cursor/invalid-cursor recovery مع توافق wire format واختبارات SQLite/PostgreSQL. لا نبدل cursor إلى token opaque أو نغير استجابة 422 قبل مراجعة توافق العميل واعتماد العقد.

### D-03 — recently-watched tombstone retention يعتمد على سياسة العميل دون floor مفروض من الخادم

- \`RecentlyWatchedSyncController\` يحذف server tombstones عندما يصبح عمر \`deleted_at_utc\` أكبر من 90 يوماً.
- التعليق في الكود يقول إن العميل ينفذ full pull كل 7 أيام؛ لكن Backend لا يحفظ minimum retained revision/device ACK ولا يفرض full sync عندما يصل \`since_revision\` أقدم من نافذة الاحتفاظ.
- response يرسل حالياً \`requires_full_sync=false\` في الاستجابة العادية.
- لذلك يعتمد منع stale-client resurrection بعد الانقطاع الطويل على التزام العميل بجدول full pull. لم يثبت Backend بمفرده أن جهازاً يعود بعد أكثر من 90 يوماً سيُجبر على full reconciliation قبل إعادة الرفع.

**الإجراء المطلوب:** retention-floor/checkpoint contract وtests لعميل متأخر بعد tombstone purge، أو تغيير سياسة الاحتفاظ إلى حين ACK موثق. لا تغيير في السلوك قبل التوافق مع التطبيق واعتماد العقد.

### D-04 — recently-watched pull غير مقسم إلى صفحات

- Upload movies/episodes محدود بـ450 سجل لكل طلب.
- Pull في \`pullRows\` يعيد جميع الصفوف المطابقة لـ\`since_revision\` دفعة واحدة؛ لا يوجد limit/cursor/next_cursor للقراءة في هذا endpoint.
- لم يثبت حد أقصى لحجم response لكل مالك أو اختبار أداء لحساب ذي تاريخ مشاهدة كبير.

**الإجراء المطلوب:** تحديد pull pagination contract وحدود الحجم وsnapshot high-water قبل التنفيذ؛ لا نضيف cursor حقلاً أو نغير response دون توافق.

### D-05 — لا توجد durable per-device ACKs موحدة للتغييرات التي تم تنزيلها

- operation receipts تثبت استلام/معالجة عمليات الرفع لبعض النطاقات، لكنها لا تعادل إقراراً durable من كل جهاز بأنه استهلك delta محدداً.
- \`user_sync_revisions\` يحفظ revision لكل مالك/نطاق، لا checkpoint مستقل لكل جهاز.
- Private-media snapshot service يقيس delete queue ويثبت journal sequence، لكنه منفصل عن ACKs الخاصة بباقي النطاقات.
- لا توجد حالياً قاعدة تسمح للخادم بإثبات أن جميع الأجهزة النشطة استهلكت tombstone أو delta قبل تنظيفه.

**الإجراء المطلوب:** تعريف device sync identity/ack record، سياسة retention/revocation، وACK semantics قبل إضافة جدول أو endpoint. هذا يحتاج عقد عميل معتمد.

### D-06 — اختلاف retention/pagination بين النطاقات

- Bookmarks وPlaylists يمتلكان change streams غير متطابقة في paging/cursor contract.
- Wellness يمتلك ordered change journal وsigned snapshot cursor.
- Recently watched يمثل current state/revision ولا يملك change log paging مماثلاً.
- Preferences يحتفظ بحالة صف واحدة + operation receipts، ولا يخزن per-field change stream.

هذا ليس دليلاً على فشل كل نطاق قائم؛ لكنه يمنع الادعاء بوجود global uniform delta/ACK contract.

## 4. اختبارات مقترحة قبل قبول D

1. Bookmark/playlist: cursor corrupt, cross-owner reused cursor, out-of-window cursor, and full recovery; preserve current high-water paging test.
2. Recently watched: expired tombstone plus old incremental revision; require explicit full-resync outcome before accepting stale upload; test after retention boundary.
3. Recently watched: high-volume full/incremental pull with hard response bound and stable cursor snapshot after the API contract is approved.
4. Cross-domain ACK: duplicate ACK, stale ACK, owner/device mismatch, revoked device, partial ACK, retry after timeout, and no source cleanup before unchanged-snapshot proof.
5. Snapshot manifest (client-owned): missing/corrupt/unsupported store fails closed; allowlisted aggregate-only schema rejects owner IDs/media IDs/operation UUIDs/URLs/tokens/raw rows.
6. Global write barrier/delta (client-owned): writes during snapshot either blocked or represented after a single declared watermark; process interruption and write-after-snapshot must preserve source.

## 5. حدود الملكية والموافقة

- D-054 يمنع حالياً فحص/تعديل Flutter source أو تشغيل Flutter CI في هذا المسار؛ كل global store/manifest/write-barrier/owner-move acceptance يبقى app-owned ومفتوحاً.
- لا يوجد endpoint أو migration جديد في هذا التدقيق.
- لا production data/credentials/providers/services/device files تمت قراءتها أو تعديلها.
- Phase12A تبقى IN_PROGRESS. 12B/12C/13B تبقى gated.
- P0-02 Neon production يبقى HOLD مستقلاً عن هذا التدقيق.

## 6. ترتيب التنفيذ داخل Section D

1. **D1 — Contract proposal:** توحيد owner/snapshot/cursor/ACK vocabulary مع الحفاظ على API compatibility؛ توثيق contract قبل code.
2. **D2 — Backend cursor safety:** tests + minimal server checks for bookmark/playlist cursors once response semantics are approved.
3. **D3 — Retention floor:** design a minimum retained revision/full-sync signal for recently-watched tombstones and test offline beyond retention.
4. **D4 — Bounded recent pull:** paging/limits only after existing client expectations are approved.
5. **D5 — Device manifest/write barrier/owner ACK:** deferred to app scope under D-054 unless the owner explicitly reopens that repository.

**Disposition:** current audit findings are recorded. No implementation is claimed for D1–D5; do not introduce incompatible route/schema changes before contract approval and tests.

## 7. D1 follow-on proposal

A non-approved design draft was added at PRELAUNCH-SECTION-D1-SYNC-CONTRACT-PROPOSAL-2026-12-10.md. It proposes opt-in v2 signed cursors, per-device download ACKs, retention floors/full-resync behavior and bounded RecentlyWatched pull while preserving v1 compatibility. It does not authorize schema, route or runtime changes. Owner/contract decisions are listed in that proposal.
