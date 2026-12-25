# تركيب HQ على سيرفر (مرة واحدة)

الدليل ده بيركّب موقع HQ: WordPress عليه إضافة `wfo-hq` ومفتاح توقيع التراخيص. كل بلوك بتنسخه وتلزقه في التيرمنال
وإنت root (`sudo -i`). السطور اللي بتبدأ بـ `#` ملاحظات. ابدأ بسيرفر تجريبي ودومين تجريبي.

اتجرّب كله على سيرفر تجريبي محاكي (nginx وPHP 8.3 وMariaDB) يوم 24 ديسمبر 2026. الحاجات اللي بتعتمد على CloudPanel نفسه
(شاشة إضافة الموقع والشهادة) ماتجرّبتش عليه، فلو أي شاشة شكلها مختلف ابعتلي صورتها.

## 1. في CloudPanel: موقع WordPress لـ HQ

1. **Sites ← Add Site ← Create a WordPress Site**.
2. الدومين: دومين HQ (مثلًا `hq.<الدومين>`)، وPHP **8.3**. اكتب اسم مستخدم وكلمة سر لأدمن WordPress واحفظهم.
3. بعد ما يخلص: **Sites ← موقع HQ ← SSL/TLS ← Actions ← New Let's Encrypt Certificate**.
4. افتح `https://<دومين HQ>/wp-admin` وادخل بالأدمن، واتأكد إن القفل الأخضر ظاهر.

اسم **مستخدم الموقع** تلاقيه في **Sites ← موقع HQ ← Site User**. هتحتاجه في كل الأوامر تحت.

## 2. على السيرفر: الإعدادات والإضافة

في كل بلوك تحت، غيّر أول تلات سطور لبياناتك (نفس البيانات في كل البلوكات)، وبعدين الصق البلوك كله:

```bash
U=<مستخدم الموقع>
D=<دومين HQ>
A=<اسم أدمن WordPress>
H="sudo -u $U -H -- wp --path=/home/$U/htdocs/$D"
cd /

# توقيت القاهرة: صفحات HQ بتعرض التواريخ بتوقيت الموقع.
$H option update timezone_string Africa/Cairo

# الإضافة من GitHub.
apt-get update && apt-get install -y git zip
rm -rf /opt/wfo-hq-src /tmp/wfo-hq.zip
git clone --depth 1 https://github.com/hummerint2020-maker/workforce-one-subscription.git /opt/wfo-hq-src
cd /opt/wfo-hq-src && zip -qr /tmp/wfo-hq.zip wfo-hq && chmod 644 /tmp/wfo-hq.zip && cd /
# --user: الأدمن ده بس اللي هيشوف قايمة HQ.
$H plugin install /tmp/wfo-hq.zip --activate --user="$A"
rm -f /tmp/wfo-hq.zip
```

لازم يطبع `Plugin 'wfo-hq' activated`.

## 3. مفتاح توقيع التراخيص

المفتاح بيتحط في فولدر **بره** موقع الويب، ومحدش غير مستخدم الموقع يقدر يقراه.

```bash
U=<مستخدم الموقع>
D=<دومين HQ>
A=<اسم أدمن WordPress>
H="sudo -u $U -H -- wp --path=/home/$U/htdocs/$D"
cd /
install -d -o "$U" -g "$U" -m 700 /home/$U/wfohq-keys
$H wfo-hq signing-key create --file=/home/$U/wfohq-keys/hq.key
$H config set WFOHQ_SIGNING_KEY_FILE /home/$U/wfohq-keys/hq.key --type=constant
$H wfo-hq signing-key list
```

الأمر الأول بيطبع سطر شكله `'2026a' => '...',`: ده **المفتاح العام**، احفظه. هتحتاجه في الخطوة 2 من قايمة التجربة،
وقبل الإطلاق بيتحط في كود الإضافة. آخر أمر لازم يكتب `(signing now)` جنب المفتاح.

النسخة الاحتياطية المتشفرة للمفتاح بيعملها [دليل النسخ الاحتياطي](hq-backup-restore.md). اعمله بعد ما تخلص هنا.

## 4. كرون حقيقي بدل كرون WordPress

الفواتير والتنبيهات بتشتغل من الكرون. كده بيشتغل كل دقيقة حتى لو محدش فاتح الموقع:

```bash
U=<مستخدم الموقع>
D=<دومين HQ>
A=<اسم أدمن WordPress>
H="sudo -u $U -H -- wp --path=/home/$U/htdocs/$D"
cd /
$H config set DISABLE_WP_CRON true --raw --type=constant
( crontab -u "$U" -l 2>/dev/null | grep -v 'cron event run'; echo "* * * * * /usr/local/bin/wp --path=/home/$U/htdocs/$D cron event run --due-now --quiet >/dev/null 2>&1" ) | crontab -u "$U" -
crontab -u "$U" -l
```

آخر أمر لازم يطبع سطر الكرون. لو عدّلت كرون الموقع بعد كده من شاشة **Cron Jobs** في CloudPanel، شغّل `crontab -u <مستخدم الموقع> -l`
تاني واتأكد إن السطر لسه موجود.

## 5. للسيرفر التجريبي بس

```bash
U=<مستخدم الموقع>
D=<دومين HQ>
A=<اسم أدمن WordPress>
H="sudo -u $U -H -- wp --path=/home/$U/htdocs/$D"
cd /
$H config set WP_ENVIRONMENT_TYPE staging --type=constant
```

ده بيخلّي HQ يقبل الترخيص القصير في تجربة وقوع HQ (قايمة التجربة، 9.3). على HQ الحقيقي ماتعملهوش.

## 6. اتأكد

- في wp-admin قايمة **Workforce One HQ** ظاهرة، وصفحتها بتقول `Database version 17 of 17`.
- **Plans** فيها 3 خطط بسعر صفر. على السيرفر التجريبي، عشان تجرّب الفواتير والدفع، افتح خطة مش مستخدمة (مثلًا Pro) ←
  **Edit** وحط سعر تجريبي. فاتورة بسعر صفر بتتدفع لوحدها.
- **Billing**: سيب الإيميلات للشركات مقفولة لحد ما دومين الإرسال يبقى عليه SPF وDKIM، وحط الأسعار الحقيقية الأول.

بعد كده: [دليل تركيب الوكيل](https://github.com/hummerint2020-maker/Saas-workforceone-app/blob/claude/project-thread-40fcyd/tools/agent/README.md)
على سيرفر الشركات، وبعده [قايمة التجربة](staging-checklist.md).

## 7. تحديث HQ لنسخة جديدة

اعمله بس لما أقولك إن فيه نسخة جديدة من HQ، وجرّبه على HQ التجريبي الأول.

1. خد نسخة احتياطية: أمر الخطوة 3 في [دليل النسخ الاحتياطي](hq-backup-restore.md)، واستنى لحد ما يطبع `BACKUP DONE`.
   لو لسه ماعملتش النسخ الاحتياطي، اعمل الدليل ده الأول.
2. غيّر أول تلات سطور، والصق البلوك:

```bash
U=<مستخدم الموقع>
D=<دومين HQ>
A=<اسم أدمن WordPress>
H="sudo -u $U -H -- wp --path=/home/$U/htdocs/$D"
cd /
rm -rf /opt/wfo-hq-src /tmp/wfo-hq.zip
git clone --depth 1 https://github.com/hummerint2020-maker/workforce-one-subscription.git /opt/wfo-hq-src
cd /opt/wfo-hq-src && zip -qr /tmp/wfo-hq.zip wfo-hq && chmod 644 /tmp/wfo-hq.zip && cd /
# --force: بيبدّل الكود القديم. مفتاح التوقيع والإعدادات والبيانات مش جوه فولدر الإضافة، فبيفضلوا زي ما هم.
$H plugin install /tmp/wfo-hq.zip --force --activate --user="$A"
rm -f /tmp/wfo-hq.zip
# سكربتات النسخ الاحتياطي بنفس الإصدار:
test -d /opt/wfo-hq-tools/.git && git -C /opt/wfo-hq-tools pull -q --ff-only && chmod -R a+rX,go-w /opt/wfo-hq-tools
$H plugin get wfo-hq --field=version
$H wfo-hq signing-key list
```

لازم يطبع `Plugin updated successfully` (وسطر `Warning: Plugin 'wfo-hq' is already active` عادي)، وبعده رقم الإصدار، وآخر سطر فيه `(signing now)` زي الأول. لو قاعدة البيانات
محتاجة تتحدّث، HQ بيحدّثها لوحده أول ما يشتغل. بعدها افتح صفحة **Workforce One HQ** واتأكد إنها بتقول
`Database version` بنفس الرقمين (زي `17 of 17`). لو الرقمين مختلفين أو ظهرت رسالة حمرا، ماتعملش أي حاجة تانية وابعتلي
صورتها: النسخة الاحتياطية من الخطوة 1 بترجّع كل حاجة.

لو فقدت دخول HQ: `wp user add-cap <اسم الأدمن> wfohq_manage` بنفس `sudo -u` و`--path` اللي فوق.
