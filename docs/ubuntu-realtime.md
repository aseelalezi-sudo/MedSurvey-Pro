# MedSurvey Pro | تشغيل التحديث اللحظي على Ubuntu

المسارات الأساسية تعمل مع `BROADCAST_CONNECTION=null`. عند اعتماد التشغيل اللحظي يحفظ التطبيق الرد والإجابات قبل إبطال ذاكرة الإحصاءات وجدولة إشعار `SurveySubmitted`. يحمل الإشعار رمزًا عشوائيًا لتجاهل التكرار. يجلب المتصفح الصفحة من Laravel بعد الإشعار عبر صلاحيات الجلسة نفسها. الحدث يذهب إلى `database:medsurvey-live` دائمًا، ويظل `DB_QUEUE=default` لغيره. لا يقرأ العامل قائمة `default`.

تختار صفحات لوحة القيادة والاستبيانات والردود والتقارير والتحليلات قناة خاصة واحدة بحسب صلاحية `responses.view` ونطاق الحساب. يُفصل القسم عن بقية المؤسسة لموظفي القسم وطاقم الجمع. يوقف تسجيل الخروج اتصالات جلسة الويب في Reverb باستخدام معرّف مشتق وموقّع، ويوقف الاشتراكات في علامات التبويب المفتوحة على الأصل نفسه. يمنع Reverb أحداث العميل. إذا فشلت مكالمة قطع الاتصال، تبطل جلسة HTTP وتُمنع إعادة الاشتراك، وتبقى للمقابس المفتوحة احتمالية تلقي إشارة عشوائية حتى الإغلاق. راقب رسالة `Realtime session disconnect failed`. تعتمد صلاحيات البيانات دائمًا على HTTP حتى أثناء تعطل البث.

## قبل التفعيل

1. ثبّت الإصدار المصرح به وفق [دليل Releases](ubuntu-release-operations.md) مع `QUEUE_MODE=disabled` و`REVERB_MODE=disabled` و`BROADCAST_CONNECTION=null`. صدّر `VITE_ENABLE_BROADCASTING=true` ومفتاح التطبيق العام المعتمد **قبل البناء**. اترك `VITE_REVERB_HOST` و`VITE_REVERB_PORT` فارغين لاستخدام نفس أصل المتصفح. يُنشئ المتصفح WebSocket آمنًا تلقائيًا على صفحات HTTPS. قبل تغيير الوضع ثبّت عقد الخطافات السبعة الجديد والمتحكّم وسكربت التراجع والمحوّلات معًا.
2. استعمل `deploy/ubuntu/supervisor.conf.example` وسجّل فقط `medsurvey-reverb` و`medsurvey-queue`. يظل `autostart=false` للبرنامجين. العامل واحد على PHP 8.2 و`database:medsurvey-live`، بمهلة 60 ثانية و`DB_QUEUE_RETRY_AFTER=90` و3 محاولات وbackoff 10 ثوانٍ وstopwaitsecs=85. يعمل البرنامج تحت `www-data` ودليله `current`. يؤكد خطاف الاستئناف الـcwd والجاهزية. بعد إعادة إقلاع Ubuntu تبدأ خدمات HTTP المعتادة أولًا حسب حالة البوابة الفعلية. أعد التفعيل خلف البوابة بالأمر المعتمد بعد تحقق SHA والتهيئة. `autorestart=true` يتعافى من خروج عملية بدأها Supervisor، بينما `autostart=false` يمنع التشغيل دون اعتماد بعد إقلاع الخادم. بعد `supervisorctl reread` و`update` تحقّق من بقاء البرنامجين STOPPED. لا تستخدم `start all`.
3. ادمج قواعد [Nginx](../deploy/ubuntu/nginx-public.inc.example) في vhost الفعلي لـCloudflare وLAN تحت شرط البوابة. مرّر `/app/` فقط إلى `127.0.0.1:8080` مع HTTP/1.1 وUpgrade وConnection، وارفض `/apps/` من العام. اجعل `8080` مستمعًا على loopback فقط. احتفظ بـCloudflare HTTPS وامنع Cache على WebSocket و`/broadcasting/auth`. مرّر `Origin` كما هو. حدد `TRUSTED_PROXIES` للوسطاء المثبتين فقط، ولا تسمح لـLAN بتمرير ترويسات proxy موثوقة بنفسه. LAN يستخدم عنوانه المعتاد وWebSocket من نفس الأصل. على LAN استخدم HTTPS حيث هو قائم، فـHTTP يحمل جلسة LAN نفسها دون TLS.
4. اضبط `REVERB_HOST=127.0.0.1` و`REVERB_PORT=8080` و`REVERB_SCHEME=http` للنشر الداخلي، و`REVERB_SERVER_HOST=127.0.0.1` و`REVERB_SERVER_PORT=8080` للمستمع. اضبط `REVERB_ALLOWED_ORIGINS` على `medsurvey.almutawakelapps.com` واسم LAN الفعلي أو عنوانه عند الحاجة، بأسماء مفصولة بفواصل وبدون wildcard. جهّز REVERB_APP_ID/KEY/SECRET في الإدارة الخاصة. قيمة `VITE_REVERB_APP_KEY` وحدها مخصصة للواجهة. احتفظ بـAPP_KEY.
5. استخدم `nginx -t` وفحص الخدمات والـruntime للقراءة. أكد أن `medsurvey-live` فارغة قبل التفعيل الأول عبر الاستعلام أدناه. تأكد من عدم وجود عامل لـ`default` ومن قدرة Cron على الاستمرار من `current` بعد النافذة.

## تفعيل وتعطيل ملف التشغيل

نفّذ فقط في النافذة المعتمدة وباسم حساب النشر. ثبّت `realtime-profile.sh` من الإصدار المعتمد في `/usr/local/lib/medsurvey/` مع ملكية المسؤول ووضع `0750`. احفظ نسخ `.env` و`site.conf` الحالية في مساحة التعافي الخاصة. تأكد من عدم وجود عملية نشر أخرى خلال تغيير التهيئة بين الأمرين.

إذا كانت قيم Reverb فارغة كما في جرد البداية، ولّدها مرة واحدة في مجلد المشغّل الخاص خارج Git باستخدام الأوامر التالية. انقل القيم إداريًا إلى ملف التهيئة الخاص وصدّر المفتاح العام فقط لبناء Vite. إذا كانت القيم موجودة، استعملها.

```bash
umask 077
new_reverb_env=$(mktemp "$HOME/medsurvey-reverb.XXXXXXXX")
{
  printf 'REVERB_APP_ID=%s\n' "$(openssl rand -hex 12)"
  printf 'REVERB_APP_KEY=%s\n' "$(openssl rand -hex 20)"
  printf 'REVERB_APP_SECRET=%s\n' "$(openssl rand -hex 32)"
} > "$new_reverb_env"
```

```bash
bash /usr/local/lib/medsurvey/realtime-profile.sh quiesce
# تحت البوابة، طبّق .env الموافق عليه: BROADCAST_CONNECTION=reverb.
# ثبّت نسخ site.conf المتطابقة مع REVERB_MODE=local وQUEUE_MODE=local.
bash /usr/local/lib/medsurvey/realtime-profile.sh resume
```

يُغلق الخطاف مداخل HTTP وWS أولًا. يُمنع Laravel من قبول عمل جديد، ثم يُصرّف Cron والعامل، ويوقف Reverb حتى تنتهي المقابس المعمّرة، ثم يتحقق من انتهاء عمال Nginx السابقين وهدوء FPM. يعيد `resume` تحميل تهيئة التطبيق وFPM ويشغّل Reverb قبل العامل ثم يتحقق من جاهزية الأصل قبل الفتح. سيُغلق المدخل مجددًا عند فشل `resume`. تتبع الترتيب نفسه عند النشر والتراجع.

لتعطيل التحديث اللحظي نفّذ `quiesce` والملف المحلي الحالي ممكّن لكي يتوقف العامل وReverb فعلًا. ثم ثبّت `BROADCAST_CONNECTION=null` و`REVERB_MODE=disabled` و`QUEUE_MODE=disabled` في التهيئة الخاصة، ونفّذ `resume`. لا يعمل Echo حين تحذف Laravel بيانات القناة من الصفحات الجديدة. تحقق من توقف البرنامجين ومن الصحة وبرنامج Cron. احتفظ بصفوف `medsurvey-live` المتبقية لفحص مستقل. عند التراجع إلى إصدار قبل هذا التغيير، أبقِ البث والعامل متوقفين واعتمد توافق مخطط قاعدة البيانات قبل استخدام التراجع عن الكود. لا تجعل الكود السابق تنتج أحداثًا إلى `default`.

## القبول الميداني والمراقبة

- بمتصفح خارجي ثم متصفح LAN، راقب الاتصال `/app/` ورمز 101 في صفحة خاصة مصرح بها. تحقق أن `/apps/` يجيب 404 عبر Nginx، وأن اختبارًا من أصل مختلف يُرفض، وأن البوابة المغلقة تعيد العلامة `medsurvey-maintenance` مع 503 للويب ولطلبات Upgrade الجديدة. بعد الفتح أعد فحص الصحة عبر المدخلين والأصل الخاص. استخدم حسابين اصطناعيين مصرحين في مؤسستين. تحقّق من تحديث المؤسسة الأولى بعد إرسال معتمد، ومن انقطاع اشتراكات الحساب عند الخروج عبر علامتي تبويب ومن إعادة المزامنة بعد توقف Reverb. افصل بيانات هذه الاختبارات عن المرضى الحقيقيين.
- اجمع `realtime-status.sql` كل دقيقة باستعمال ملف MySQL ذي صلاحية SELECT فقط. راقب العمق، عمر أقدم عنصر، العناصر المحجوزة والمرتجعة، وتغير عدّاد failed_jobs. أول عتبات للمراجعة هي `depth > 30` لخمس دقائق، `oldest_seconds > 60` لثلاث قراءات، أو فشل جديد. العمق الذي يزداد مع الزمن وأقدمية المهام أهم من قمتهما المؤقتة. اضبط العتبة حسب معدل الوصول المكتشف وزمن التوصيل المقبول.
- قارِن `supervisorctl status medsurvey-queue medsurvey-reverb` مع فحص cwd والجاهزية. افحص استهلاك PID الصحيح عبر `pidstat -u -r -p <queue-pid>,<reverb-pid> 60` إذا كان مثبّتًا، أو `ps -p <pid> -o pid,pcpu,rss,etime`. راقب خروجًا غير مخطط أو زيادة مستمرة فوق 80% من نواة واحدة أو RSS يزيد عن 150 MiB للعملية في هذا الإعداد الأولي. حدّث القيم من ذروة الموقع الفعلية.
- استخدم مسبارًا للقبول بحساب اصطناعي عبر Cloudflare وآخر عبر LAN. عدّ نجاح الاشتراك بعد كل انقطاع وزمن استعادته، وقِس من بدء POST لرد اختبار مصرح به حتى أول إطار، ثم حتى تحديث الصفحة. بداية المراجعة هي أكثر من ثلاث عمليات إعادة اتصال في 5 دقائق في المسبار أو 95% من الإشعارات أبطأ من 5 ثوانٍ في ظروف الموقع المعتادة. لا تحفظ الأطر أو الأسرار أو معرفات المرضى. فحص `realtime.spec.ts` بمفتاح `REALTIME_FIXTURE_LOAD=1` مرجع تشغيل اصطناعي. قياسات المسبار تخصه ولا تمثل نسبة إعادة الاتصال لكل مستخدمي الموقع.

```bash
mysql --defaults-file="$DB_INSPECT" --batch medsurvey < deploy/ubuntu/realtime-status.sql
sudo -n /usr/bin/supervisorctl status medsurvey-queue medsurvey-reverb
```

## أرشفة وإزالة المهام التاريخية الـ17 — إجراء مستقل

شغّل `dry-run` بحساب القراءة فقط عند اعتماد لحظة القطع UTC المبنية على جرد الموقع. اختر لحظة ثابتة قبل الإشعارات الجديدة. احفظ المخرجات الآمنة في مجلد `0700`. يحتوي الملف على المعرفات وترتيبها وبصمات الحمولة وتواريخها واسمَي الغلاف والحدث. لا يُفك تسلسل كائنات PHP. توقف إذا لم يطابق الناتج جميع المعرفات الـ17 التي راجعها المشغّل. أوقف أي مستهلك قد يقرأ `default`، ونسّق منع تغييرات متزامنة في فترة الحذف. شغّل Restic عبر مستودع REST Server المستقل HTTPS Append-only والتهيئة الخاصة الموجودة. ينقل `archive` الصفوف في الذاكرة إلى stdin ثم يعيد قراءتها من اللقطة ويقارن كل البايتات. يحتفظ بسجل SHA للبيان واللقطة خارج Git.

```bash
python3 deploy/ubuntu/historical-broadcasts.py "$DB_INSPECT" "$MANIFEST" dry-run "$UTC_CUTOFF_EPOCH"
python3 deploy/ubuntu/historical-broadcasts.py "$DB_INSPECT" "$MANIFEST" archive "$APPROVED_MANIFEST_SHA256"
```

بعد اعتماد المعرفات والبصمة واللقطة بشكل منفصل، استخدم ملف حساب يسمح بقراءة صفوف jobs وحذفها فقط. دوّن تعداد `default` و`medsurvey-live` و`failed_jobs` وتعداد الردود والاستبيانات قبل العملية وبعدها خلال نافذة هادئة. الاستعلام يحدّث IDs المحددة فقط داخل Transaction، ويقارن InnoDB وقائمة الأعمدة وهوية الخادم والصفوف بعد أخذ القفل. اختلاف أي صف يعيد المعاملة. استعدّ بأمر `restore` بامتياز INSERT فقط عند موافقة مستقلة. يستعيد الصفوف بذات المعرفات ويفشل عند أي تصادم. إبقاء العامل خارج `default` شرط عند الاستعادة أيضًا.

```bash
python3 deploy/ubuntu/historical-broadcasts.py "$DB_RETIRE" "$MANIFEST" retire "$APPROVED_MANIFEST_SHA256" "$VERIFIED_SNAPSHOT"
python3 deploy/ubuntu/historical-broadcasts.py "$DB_RESTORE" "$MANIFEST" restore "$APPROVED_MANIFEST_SHA256" "$VERIFIED_SNAPSHOT"
```

إذا انقطع الاتصال بعد العملية، افحص المعرفات نفسها أولًا للتحقق من نتيجة COMMIT قبل إعادة الأمر. لا تستخدم `queue:clear` أو `TRUNCATE` أو أمر إعادة بث تاريخي.
