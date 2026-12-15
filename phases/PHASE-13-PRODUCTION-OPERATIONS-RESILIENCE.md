# المرحلة 13 — تشغيل الإنتاج والتعافي وإدارة التكلفة

**الحالة:** IN_PROGRESS — Phase13A provider-neutral design baseline موثق ومراجع على المصدر وCI؛ Phase13B runtime operations/production resilience remain WAITING_DEPENDENCY until Phase12 COMPLETE and post-plan provider decisions.  
**الاعتماديات:** 13A can proceed as provider-neutral design under D-053; 13B requires Phase12 COMPLETE, provider/region/budget approval, and explicit operational authorization.

## الهدف
توفير تشغيل مستقر بعد النقل، مع قدرة موثقة على اكتشاف الأعطال واستعادة الخدمة والبيانات والتحكم في التكلفة.

## العمل
1. إعداد لوحات صحة الخدمة وPostgreSQL وqueue/storage وAPI latency/error rates.
2. إعداد alerts للـdowntime، ارتفاع 5xx، DB connections، storage, queue backlog، backup failures، budget thresholds.
3. مراجعة capacity وresource utilization بشكل دوري ورفع الحجم فقط بناءً على القياس.
4. تنفيذ backup schedules وretention وencryption وrestore drills دورية.
5. توثيق incident runbooks لكل من: API outage، DB outage، compromised credentials، failed migration، storage outage، bad deployment.
6. اختبار rollback للإصدار وإجراءات server replacement.
7. اختبار استعادة قاعدة البيانات والملفات إلى مزود/منطقة بديلة عندما تسمح التكلفة.
8. وضع سياسة patching وتحديث PHP/Laravel/dependencies/images.
9. مراجعة access keys/IAM roles/users وإزالة غير المستخدم مع تدوير آمن مصرح به.
10. مراجعة privacy/data retention/deletion/export.
11. إعداد تقرير شهري عن availability، data recovery، cost، capacity، incidents، unresolved risks.
12. تحديث دليل نقل الاستضافة بحيث يمكن تشغيله دون معرفة داخلية غير موثقة.

## معايير القبول
- كل alert حرج اختُبر عمليًا.
- restore drill ينجح ويقاس RPO/RTO.
- توجد أدلة على استعادة ملفات وقاعدة بيانات، لا مجرد ملفات backup.
- يمكن نشر إصدار سابق أو استبدال الخادم دون إعادة كتابة التطبيق.
- توجد إجراءات incident واضحة ومسؤوليات معروفة.
- التكلفة الفعلية ومعدل النمو موثقان ومراجعان.

## قاعدة الاستمرارية
تبقى هذه المرحلة دورة تشغيل متكررة؛ تُضاف تقارير تشغيل دورية ولا تُمحى تقارير الحوادث السابقة.

## تحديث قرار التأجيل — Phase13 — 27 نوفمبر 2026

**الحالة:** WAITING_DEPENDENCY. يمكن مواصلة تصميم runbooks ومؤشرات المراقبة وقياسات الاختبار المحايدة، بينما تؤجل إعداد الخدمات الفعلية والتشغيل الإنتاجي إلى ما بعد نهاية خطة تطوير Backend بالكامل (D-051) وقرار D-050.

- لا اختيار الآن لمزود monitoring/logs/alerts أو backup/DR أو DNS/edge أو secrets/identity أو compute/database region.
- لا تنشأ dashboards أو alert destinations أو backup schedules أو موارد تشغيلية أو حسابات/تكاليف دون مزود معتمد وموافقة محددة.
- تُبنى قوالب runbooks وSLO/RPO/RTO ومتطلبات retention والـcost reporting بصورة محايدة فقط؛ القيم التي تحتاج موافقة تبقى TBD ولا تخترع.
- يبدأ التشغيل الفعلي بعد Phase12 فقط وبعد اعتماد المزود والمنطقة والميزانية ونجاح restore الحقيقي وقياس RPO/RTO وقبول شروط النشر.

## D-051 — توقيت إعادة فتح القرار بعد نهاية الخطة كاملة

لا يُطلب اختيار أي مزود أو منطقة أو خطة أو تكلفة عند إنهاء هذه المرحلة منفردة. جميع اختيارات المزودين تُؤجل إلى ما بعد الانتهاء النهائي من خطة تطوير Backend بالكامل. حتى ذلك الوقت يستمر العمل المحايد الذي لا يحتاج مزودًا، وتبقى معايير القبول التي تستلزم مزودًا حقيقيًا أو staging/production operation مؤجلة ولا تُسجل COMPLETE. راجع phases/DECISIONS.md (D-050 وD-051).


## 13A — العمل المحايد لمزود الخدمة (بدأ 28 نوفمبر 2026)

يُنفذ بالتوازي مع بقاء 12B/12C مؤجلتين، بموجب D-053:
- صياغة runbooks للحوادث التي يمكن تعريفها من كود/عقود الخدمة الحالية.
- حصر SLI/SLO/alert requirements دون thresholds أو alert destinations غير معتمدة.
- إعداد أوراق عمل RPO/RTO وbackup/restore evidence دون تعيين قيم أو schedule.
- توثيق health/readiness endpoints وworker/outbox/private-storage defaults وحدود release/rollback.
- توثيق نموذج incident review وpatching/access/cost reporting المطلوب.

التفاصيل المرجعية: phases/PHASE-13-OPS-RUNBOOKS.md.

**لا يدخل في 13A:** إنشاء dashboards أو alert rules/targets فعلية، أو حسابات monitoring أو backup provider أو IAM roles أو DNS أو cloud resources؛ ولا تفعيل SMTP/Push/S3 أو جدول نسخ إنتاجي. لا تعتبر 13A اكتمالًا للمرحلة 13.



## 13A design baseline review — 28 November 2026

- قورنت بنود الدليل مع التنفيذ الحالي في HealthController وroutes والـscheduler وNotificationOutboxStatus/DispatchPendingNotificationOutbox وCleanupOrphanedPrivateMedia وqueue-worker guards وprivate storage config.
- أكدت Docker #682 على SHA `4bf0535b587aeb6f8e7ca333224d3d8585716714` full-schema encrypted backup/restore على PostgreSQL CI disposable، مع تطابق migration ledger/schema/constraints/indexes/sequences/triggers/views/row counts/content fingerprints؛ هذا ليس restore لبيانات إنتاج.
- اجتازت بوابات Docker #682 وSecurity #428 وAuthentication #304 وPint #426 على SHA واحد. اجتازت وظيفة release signing وتجربة rollback المعزولة؛ لم يتم registry push أو deployment.
- كل القيم غير المعتمدة بقيت TBD، ولا توجد dashboards/alerts/backup schedule أو خدمات خارجية فعلية.
- النتيجة: design baseline لـ13A مراجع؛ Phase13 تبقى IN_PROGRESS. Phase13B لا تبدأ قبل إغلاق Phase12 والقرارات والموافقات المطلوبة.


## G1 operational telemetry update — 10 December 2026

- The provider-neutral `notifications:outbox-status --json` command now includes queue depth per configured worker queue through Laravel's queue abstraction; outbox lifecycle counts remain separate.
- SQLite Feature, PostgreSQL Integration, S3Mock, Pint, Authentication and Security gates passed on the same code SHA `92aeb491b47e0b7dcd53f30b0e38691e7523374e`. Docker #787 also completed rollback rehearsal and trusted-main signed release evidence.
- This is operator-readable aggregate status, not live monitoring or proof of worker liveness. Worker heartbeat, oldest queued-job age, queue latency, alert thresholds/destinations and 13B operations remain open.
- See `reports/PRELAUNCH-SECTION-G1-QUEUE-STATUS-IMPLEMENTATION-2026-12-10.md`.

## G2 worker heartbeat and queue latency readiness — 10 December 2026

- G2 static readiness audit complete; see `reports/PRELAUNCH-SECTION-G2-WORKER-HEARTBEAT-LATENCY-READINESS-2026-12-10.md`.
- Laravel 13.46 lifecycle hooks enable provider-neutral worker-start/loop/stop and job-attempt instrumentation. A random per-process identity is needed because the current launcher leaves `--name` at Laravel's shared default `default`.
- Hard process termination cannot be assumed to emit `WorkerStopping`; stale heartbeat must be presented as raw age until a stale threshold is approved. Looping listeners must return `null` to avoid stopping the worker.
- Job execution duration is available from attempt events. Payload `createdAt` measures enqueue-to-attempt age, not pure ready-queue wait under delay/retry.
- Worker history persistence requires an explicit cadence and retention/cleanup policy. No heartbeat schema, runtime instrumentation, thresholds, alerts or monitoring provider were added.
- Phase13A remains provider-neutral design/measurement; Phase13B remains WAITING_DEPENDENCY.


## G2 runtime implementation acceptance — 15 December 2026

- **Accepted SHA:** `d6b8a466803631e84e024062326fdf3214188448`; Docker #841 (32/32), Security #587 (12/12), Authentication #463 (12/12) and Pint #585 (7/7) all SUCCESS.
- Each worker process receives a random UUID, separate from the configured display name. Laravel 13.46 WorkerStarting/Looping/JobProcessing/JobAttempted/WorkerStopping events update a durable, provider-neutral heartbeat record.
- Accepted policy values: 60-second heartbeat, 30-day history retention, 180-second stale-unclosed classification. A stale classification is not proof of process death; abrupt termination does not create a fabricated graceful-stop record.
- Operator status is aggregate-only; cleanup is bounded; telemetry failures are fail-open. SQLite and PostgreSQL suites cover worker identity, throttling, attempt outcomes, stop reasons, DB failure and retention.
- **G3 is next:** collect enqueue-to-first-attempt age and execution-duration P50/P95 by queue using synthetic jobs. Laravel queue payload `createdAt` includes scheduled delay and potentially retry age; it must not be described as pure ready-queue wait. No SLO, concurrent-user target or production workload is assumed.
- No real monitoring provider, alert destination, live queue, external resource or production worker was configured. Phase13 remains IN_PROGRESS and 13B remains WAITING_DEPENDENCY.


## G3 queue attempt latency measurement accepted — 15 December 2026

- **Accepted SHA:** `6a28ccb928abe08fe68d9ec459c4ec533be77baf`; Docker #844 (32/32), Security #590 (12/12), Authentication #466 (12/12), Pint #588 (7/7) all SUCCESS.
- SQLite Feature: 212 passed / 2,333 assertions; PostgreSQL Integration: 44 passed / 732 assertions with two optional S3-only skips; S3Mock: 2 / 13.
- Added redacted attempt-level records for queue/connection labels, numeric attempt number, first-attempt flag, `createdAt` timestamp and derived age, start timestamp, duration and outcome. No job ID/class/serialized payload/exception/customer data is stored.
- The first-attempt age and all-attempt execution duration are summarized by queue using nearest-rank P50/P95, over a bounded 7-day window and most-recent sample cap (1,000 default, 5,000 maximum). Attempt rows share the 30-day retention and bounded cleanup policy.
- The reported age is limited to attempt 1 and includes scheduled delay before its first execution; retries record duration/outcome but no enqueue-age. It is not pure ready-queue wait for delayed jobs and does not establish throughput/capacity, a concurrent-user target or any SLO.
- **Next gate:** approve a workload profile and measurable acceptance bounds before a separate synthetic/staging capacity exercise. No production load, monitoring provider, alert destination, external resource, deployment or cutover.


## G4 capacity-profile readiness audit — 15 December 2026

- The static inventory confirms the example worker defaults: database queue, `mail,push,default`, sleep 3s, tries 5, timeout 45s, retry_after 90s, max-time 3600s, memory 128MB; one process per script invocation. Outbox relay batch defaults to 100 (maximum 500).
- No expected per-queue arrival rates, worker replica/concurrency target, payload-size mix, execution-time distribution, delayed/retry share, test duration, SLO/oldest-age/error bounds, DB connection ceiling, staging resource limit or budget have been approved.
- Mail and Push remain disabled. Any G4 execution must use synthetic jobs and a disposable PostgreSQL target or separately approved staging environment; never production or real external sends.
- Recommended sequence after workload-profile approval: single-worker baseline → approved steady-state arrival rate → bounded ramp/burst → drain/recovery → repeated run; record throughput, per-queue P50/P95/P99, oldest due age, error/retry rate, heartbeat health, DB pool/lock/CPU and container memory. Define abort conditions before starting.
- **Disposition:** G4 static readiness audit COMPLETE; actual capacity/staging load test WAITING_WORKLOAD_PROFILE_AND_OWNER_APPROVAL. No numeric SLO, concurrency claim, resource or budget was invented.
- Report: `reports/PRELAUNCH-SECTION-G4-CAPACITY-PROFILE-READINESS-2026-12-15.md`.


## G5 driver-aware queue health and failed-job telemetry accepted — 15 December 2026

- **Accepted SHA:** `324972cbac9856120d3768d3f1751a252a8bb681`; Docker #849 (32/32), Security #595 (12/12), Authentication #471 (12/12) and Pint #593 (7/7) all SUCCESS.
- The operator status command now separates driver-reported pending/delayed/reserved sizes while retaining total `reported_size`; failed-job counts are exposed per queue only where Laravel's configured provider implements the countable contract.
- Oldest-pending reference semantics are driver-specific: DatabaseQueue returns `available_at`; RedisQueue returns payload `createdAt`; Beanstalkd and SQS return null. Unsupported values are shown as null/status, never presented as normalized ready-queue wait.
- Null failed-job provider is marked `disabled`; DynamoDB count is `unsupported` without constructing an AWS client. No job ID, payload, serialized command or exception text is emitted.
- SQLite Feature: 214 passed / 2,371 assertions; PostgreSQL Integration: 44 passed / 732 assertions (two optional S3-only skips); S3Mock: 2 / 13.
- No monitoring provider, alert threshold/destination, API route, migration, real queue provider, external send or production resource was added.
- **G4 remains gated:** capacity execution requires an approved workload profile and owner-approved bounds. G5 telemetry is not a throughput or capacity certification.
- Report: `reports/PRELAUNCH-SECTION-G5-QUEUE-HEALTH-AND-FAILED-JOBS-2026-12-15.md`.


## G3 percentile coverage extension — P99 implementation pending CI — 16 December 2026

- Candidate code SHA: `1767f10625b90af26048863eb82fe8b62b1ed34d`.
- The queue worker status summary adds nearest-rank P99 for first-attempt enqueue age and execution duration, alongside the existing P50/P95. No schema or API change.
- Regression assertions cover the two new JSON fields and retain aggregate-output privacy checks.
- Authentication #473 passed (27 SQLite tests / 231 assertions and 4 PostgreSQL tests / 99 assertions). Docker #851, Security #597 and Pint #595 were still running when recorded; the change is not accepted until all four workflows pass on one SHA.
- G4 actual load remains WAITING_WORKLOAD_PROFILE_AND_OWNER_APPROVAL. P99 reporting is measurement readiness only, not a capacity result.
- See `reports/PRELAUNCH-SECTION-G3-P99-QUEUE-METRICS-2026-12-16.md`.
