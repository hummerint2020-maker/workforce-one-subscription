# نسخ HQ الاحتياطي والاسترجاع (المرحلة 9.1)

الدليل ده لسيرفر HQ. كل بلوك بتنسخه وتلزقه في التيرمنال وإنت root (`sudo -i`). السطور اللي بتبدأ بـ `#` ملاحظات.
جرّب كل حاجة على staging الأول.

**الفكرة باختصار:**
- كل يوم بيتعمل ملف واحد متشفر فيه داتابيز HQ ومفتاح توقيع التراخيص و`wp-config.php` وصورة من حالة الشركات والفواتير.
- التشفير بمفتاح عام موجود على السيرفر. المفتاح الخاص اللي بيفتح النسخ **مش موجود على السيرفر خالص**: بيفضل معاك في
  مدير كلمات السر ومطبوع على ورقة.
- لو حد دخل السيرفر يقدر يعمل نسخ جديدة، بس مايقدرش يفتح القديمة.
- لو ضاع المفتاح الخاص، كل النسخ مالهاش لازمة. احفظه في مكانين.

## 1. مرة واحدة: البرامج والمفتاح

```bash
apt-get update && apt-get install -y age rclone python3 curl

# الكود (نفس الإصدار المركّب على HQ)، عشان سكربتات النسخ:
git clone --depth 1 https://github.com/hummerint2020-maker/workforce-one-subscription.git /opt/wfo-hq-tools
chmod -R a+rX,go-w /opt/wfo-hq-tools

# زوج المفاتيح، في الذاكرة بس (مش على الديسك):
(umask 077; age-keygen -o /dev/shm/hq-backup.key)
cat /dev/shm/hq-backup.key
```

السطر اللي بيبدأ بـ `# public key: age1...` هو **المفتاح العام**: انسخه، هتحتاجه في الخطوة 3.

السطر اللي بيبدأ بـ `AGE-SECRET-KEY-...` هو **المفتاح الخاص**:
1. انسخه في مدير كلمات السر بتاعك (1Password مثلًا) كملاحظة آمنة.
2. اطبعه على ورقة، واحفظها في مكان آمن.
3. لما تتأكد إن عندك نسختين، امسحه من السيرفر:

```bash
rm -f /dev/shm/hq-backup.key
```

## 2. مرة واحدة: مكان التخزين بره السيرفر

1. افتح حساب في Backblaze B2 (أو أي مكان يدعمه rclone).
2. اعمل bucket خاص اسمه مثلًا `wfo-hq-backups`، وفعّل فيه Object Lock (مثلًا 30 يوم).
3. اعمل application key على الـ bucket ده بس، **من غير صلاحية المسح** (deleteFiles). كده لو حد دخل السيرفر مايقدرش يمسح
   النسخ اللي بره.

بعدين:

```bash
rclone config
# n (جديد) ← الاسم: b2 ← النوع: b2 ← اكتب account و key ← باقي الأسئلة Enter ← q
rclone lsd b2:wfo-hq-backups && echo "التخزين شغال"
```

## 3. أول نسخة، ثم كل يوم

غيّر المسار لمسار HQ عندك، وحط المفتاح العام من الخطوة 1:

```bash
HQ=/home/hq/htdocs/hq.example.com
PUB=age1xxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx
bash /opt/wfo-hq-tools/tools/backup/hq_backup.sh --wp "$HQ" --recipient "$PUB" --remote b2:wfo-hq-backups
```

لازم يطبع `BACKUP DONE` في الآخر. لو طبع `FAIL`، ابعتلي السطر ده.

عشان تعرف لو النسخ اليومي وقف: اعمل حساب مجاني في healthchecks.io، واعمل check يومي، وانسخ الرابط بتاعه (بيبدأ بـ
`https://hc-ping.com/`). لو يوم عدّى من غير نسخة، بيبعتلك إيميل.

النسخ اليومي الساعة 1 بتوقيت السيرفر. CloudPanel بيشتغل بتوقيت UTC، يعني 3 الفجر بتوقيت القاهرة في الشتا و4 في الصيف.
في نفس الجلسة اللي فيها `HQ` و`PUB` من فوق:

```bash
PING=https://hc-ping.com/xxxxxxxx-xxxx-xxxx-xxxx-xxxxxxxxxxxx
echo "0 1 * * * root bash /opt/wfo-hq-tools/tools/backup/hq_backup.sh --wp $HQ --recipient $PUB --remote b2:wfo-hq-backups --ping $PING >> /var/log/wfo-hq-backup.log 2>&1" > /etc/cron.d/wfo-hq-backup
chmod 644 /etc/cron.d/wfo-hq-backup
printf '/var/log/wfo-hq-backup.log {\n monthly\n rotate 12\n compress\n missingok\n notifempty\n}\n' > /etc/logrotate.d/wfo-hq-backup
cat /etc/cron.d/wfo-hq-backup
```

آخر سطر لازم يطبع السطر كامل، وفيه مسار HQ والمفتاح العام والرابط. لو أي واحد فيهم فاضي، اعمل البلوك تاني.

على السيرفر بيتشال آخر 14 نسخة في `/root/wfo-hq-backups`. في B2 خلّي قاعدة Lifecycle تمسح الأقدم من 90 يوم.

**مهم:** لو النسخ الاحتياطي بتاع CloudPanel نفسه شغال، هيلاقي ملف مفتاح التوقيع من غير تشفير. يا إما تطفيه لموقع HQ، يا
إما تستثني فولدر المفتاح منه.

## 4. كل شهر: اتأكد إن النسخة بترجع

ده بيعمل نسخة معزولة على نفس السيرفر: داتابيز ومستخدم ليها لوحدها، ومن غير إيميلات ولا كرون ولا اتصال بره. بيقارن كل
جداول HQ بوقت النسخ، وبعدين بيمسح النسخة المعزولة لوحده.

```bash
HQ=/home/hq/htdocs/hq.example.com

# 1. الصق المفتاح الخاص (السطر AGE-SECRET-KEY-...)، وبعدين Enter ثم Ctrl+D:
(umask 077; cat > /dev/shm/restore.key)

# 2. صلاحيات MySQL للنسخة المعزولة (على CloudPanel):
clpctl db:show:master-credentials
# الصق في الملف ده 4 سطور:  [client]  ثم  host=...  ثم  user=...  ثم  password=...  وبعدين Ctrl+D
(umask 077; cat > /dev/shm/hq-restore.cnf)

# 3. آخر نسخة:
A=$(ls -t /root/wfo-hq-backups/hq-*.tar.age | head -n 1)
bash /opt/wfo-hq-tools/tools/backup/hq_restore.sh --archive "$A" --identity /dev/shm/restore.key --wp "$HQ" --mysql-defaults /dev/shm/hq-restore.cnf

# 4. امسح المفتاح والصلاحيات من السيرفر:
rm -f /dev/shm/restore.key /dev/shm/hq-restore.cnf
```

لازم يطبع `RESTORE CHECK PASSED`. لو طبع أي `FAIL`، ابعتلي النتيجة كلها (مافيهاش أسرار).

## 5. لو HQ وقع خالص (سيرفر جديد)

ده بنعمله سوا، خطوة خطوة. الخلاصة عشان تعرف المطلوب:
1. سيرفر جديد عليه CloudPanel، وموقع WordPress لـ HQ بنفس الدومين، وإضافة wfo-hq بنفس الإصدار.
2. تنزّل آخر نسخة من B2: `rclone copy b2:wfo-hq-backups/<اسم الملف> /root/`.
3. تفك التشفير بالمفتاح الخاص في الذاكرة: `(umask 077; mkdir /dev/shm/hq-restore)` ثم
   `age -d -i /dev/shm/restore.key <الملف> | tar -x --no-same-owner -C /dev/shm/hq-restore`.
4. الداتابيز: `clpctl db:import --databaseName=<داتابيز HQ> --file=/dev/shm/hq-restore/database.sql.gz`.
5. ملف المفتاح يرجع لنفس المسار المكتوب في `manifest.json` (`signing_key_path`)، و`chmod 400`، وصاحبه مستخدم الموقع.
6. نفس الـ salts وتعريف `WFOHQ_SIGNING_KEY_FILE` من `wp-config.php` المحفوظ.
7. نشغّل فحص الاسترجاع (الخطوة 4) على النسخة الجديدة، وبعدها نشغّل الموقع، ونمسح `/dev/shm/hq-restore`.

التراخيص اللي عند الشركات بتفضل شغالة لحد 7 أيام من آخر فحص، فالمواقع ماتتأثرش لو رجّعنا HQ في الوقت ده.

## لو ضاع المفتاح الخاص

النسخ القديمة مش هتتفتح. اعمل زوج مفاتيح جديد (الخطوة 1)، وغيّر المفتاح العام في `/etc/cron.d/wfo-hq-backup` (اعمل بلوك
الخطوة 3 تاني بالمفتاح الجديد)، واعمل نسخة جديدة فورًا.
