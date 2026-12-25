# تجربة الموقع التجريبي (المرحلة 9.2 و9.3)

القايمة دي بتجرّب المسار كله على سيرفر تجريبي قبل أي عميل حقيقي. كل خطوة فيها اللي تعمله، واللي المفروض تشوفه،
والأمر اللي تنسخ نتيجته وتبعتهالي. أوامر الحالة **بتقرا بس**، ومابتطبعش أسماء أو إيميلات أو مفاتيح.

اتجرّبت كلها على سيرفر تجريبي محاكي يوم 24 ديسمبر 2026، والتصحيحات اللي طلعت منها في الدليل ده.

## قبل ما تبدأ

- سيرفر CloudPanel تجريبي ودومين تجريبي (مش دومين العملاء).
- HQ متركّب على دومينه بخطوات [دليل تركيب HQ](hq-install.md)، ومعاك سطر المفتاح العام اللي طبعه، شكله
  `'2026a' => '...',`. هتحتاجه في الخطوة 2 (وتقدر تشوفه تاني بـ `wp wfo-hq signing-key list`).
- في HQ خطة عليها سعر تجريبي (دليل تركيب HQ، الخطوة 6)، واختارها للشركة التجريبية: فاتورة بسعر صفر بتتدفع لوحدها،
  فالخطوة 4 مش هتجرّب الدفع.
- الوكيل متركّب على سيرفر الشركات بخطوات [دليل تركيب الوكيل](https://github.com/hummerint2020-maker/Saas-workforceone-app/blob/claude/project-thread-40fcyd/tools/agent/README.md).
- مواقع الشركات بتبعت إيميل (SMTP). لو لسه، الدعوة هتتعمل بكلمة السر من ملف الدخول، والتجربة تكمل عادي.

## أوامر الحالة

في الأوامر تحت، `acme` هو اسم الشركة التجريبية، و`<الدومين>` هو الدومين التجريبي.

**على سيرفر HQ.** الملف مش جوّه البلجن، فنزّله مرة واحدة في مكان يقدر مستخدم الموقع يقراه:

```bash
curl -fsSL -o /usr/local/share/wfo-hq_status.php https://raw.githubusercontent.com/hummerint2020-maker/workforce-one-subscription/claude/project-thread-ztiw2f/tools/staging/hq_status.php
chmod 644 /usr/local/share/wfo-hq_status.php
```

مستخدم موقع HQ تلاقيه في CloudPanel: **Sites** ← موقع HQ ← **Site User**. ومجلده `/home/<المستخدم>/htdocs/<دومين HQ>`.

```bash
sudo -u <مستخدم HQ> -H -- wp --path=/home/<مستخدم HQ>/htdocs/<دومين HQ> eval-file /usr/local/share/wfo-hq_status.php acme
```

**على سيرفر الشركات.** لو الملف مش موجود في `/opt/wfo-agent/tools/staging/` (نسخة الوكيل أقدم منه)، نزّله:

```bash
test -f /opt/wfo-agent/tools/staging/site_status.php && cp /opt/wfo-agent/tools/staging/site_status.php /usr/local/share/wfo-site_status.php \
  || curl -fsSL -o /usr/local/share/wfo-site_status.php https://raw.githubusercontent.com/hummerint2020-maker/Saas-workforceone-app/claude/project-thread-40fcyd/tools/staging/site_status.php
chmod 644 /usr/local/share/wfo-site_status.php
```

```bash
sudo -u wfo-acme -H -- wp --path=/home/wfo-acme/htdocs/acme.<الدومين> eval-file /usr/local/share/wfo-site_status.php
```

في ناتج الموقع، السطر `licence` هو المهم: `applied` هو اللي الموقع شغّال بيه فعلًا، و`enforced=yes` معناها إن
الترخيص بيتطبّق. لو `enforced=no` أو `reason=no_trusted_keys`، الموقع مش بيصدّق HQ والتجربة مش هتبيّن حاجة.

## 9.2: المسار كله

| # | اعمل | المفروض تشوف | ابعتلي |
|---|------|--------------|--------|
| 1 | في HQ: **Companies** ← شركة جديدة `acme`، الخطة اللي عليها السعر التجريبي، و"Create the site now" متعلّمة. | الشغلانة تبقى running خلال دقيقة أو اتنين، وsucceeded خلال نص ساعة. | `hq_status` |
| 2 | خلّي الموقع يصدّق مفتاح HQ التجريبي (الأمر تحت الجدول)، وبعدين افتح عنوان الموقع. | صفحة "Being prepared": الموقع مستني الاشتراك يبدأ. | `site_status` (المفروض `applied=setup enforced=yes`) |
| 3 | في صفحة الشركة في HQ: **Send invite**. | إيميل ترحيب يوصل لأدمن الشركة بعنوان "[اسم الشركة] Your Workforce One site is ready"، فيه اسم الدخول ورابط يعمل منه كلمة السر (الرابط يشتغل مرة واحدة ولمدة 24 ساعة)، و`admin_invite=sent`. | `hq_status` |
| 4 | في صفحة الشركة: **Issue the first invoice**، وبعدين في الفاتورة **Record payment** برقم عملية تجريبي. وفي الموقع، صفحة الاشتراك ← **Ask HQ now**. | الاشتراك يبقى `active`، والموقع يشتغل عادي. | `hq_status` و`site_status` (المفروض `applied=full enforced=yes`) |
| 5 | ادخل كأدمن الشركة. في **Features** ← Organization Chart فعّل حسابات الموظفين، وبعدين ضيف موظف بإيميل واختار "Send an invitation by email" واكتب اسم دخول. | الموظف يوصله إيميل دعوة ويدخل بنفسه، وأعلى التطبيق مكتوب فيه اسم الشركة (مش "BA Team"). | `site_status` (`users` فيه `employee=1`) |
| 6 | الموظف يعمل حضور، ويبدأ بريك ويسيبه يعدّي الحد (45 دقيقة لو ماغيّرتوش في Features ← Break Management). | التنبيه يوصل لأدمن الشركة، ومايوصلش لحساب الدعم بتاعك. | `site_status` (السطر `break alerts`) |
| 7 | في صفحة الشركة في HQ: **Issue the renewal invoice**، وبعدين **Record payment** برقم عملية تجريبي تاني. | الفترة تتمد شهر في `subscription`. | `hq_status` |
| 8 | في الموقع، أدمن الشركة يصدّر الموظفين والرواتب. | الملفات تنزل كاملة. | مفيش، قولّي نزلت ولا لأ |

أمر الخطوة 2: بيخلّي موقع `acme` يصدّق مفتاح HQ التجريبي. هتحتاج حاجتين من HQ، تلاقيهم في wp-admin ← **Workforce One HQ** ←
**Signing keys** (السطر اللي جواه بيبقى شكله `'2026a' => '...',`)، أو من أمر `wfo-hq signing-key list` على سيرفر HQ:

- `KID`: اسم المفتاح، زي `2026a` (أول كلمة في سطر الأمر).
- `PUB`: المفتاح العام نفسه، 43 حرف (تالت كلمة في سطر الأمر، أو اللي بين العلامتين التانيين في سطر الصفحة).

غيّر أول تلات سطور، وبعدين الصق البلوك كله على سيرفر الشركات:

```bash
KID=<اسم المفتاح>
PUB=<المفتاح العام>
W=/home/wfo-acme/htdocs/acme.<الدومين>
cd /
if [[ $KID =~ ^[a-z0-9]{1,16}$ && $PUB =~ ^[A-Za-z0-9_-]{43}$ ]]; then
  WP_CLI_CONFIG_PATH=/dev/null wp --allow-root --skip-packages --skip-plugins --skip-themes --path="$W" config set WFO_HQ_TRUSTED_KEYS "['$KID' => '$PUB']" --raw --type=constant
  php -l "$W/wp-config.php"
else
  echo "KID or PUB is not right: nothing was changed. Copy them again."
fi
```

لازم يطبع سطر بيبدأ بـ `Success`، وبعده `No syntax errors detected`. لو طبع `KID or PUB is not right`، ماحصلش أي تغيير:
انسخهم تاني من غير مسافات ولا علامات. ماتلزقش السطر كله من الأمر أو من الصفحة مكان `PUB`: WP-CLI بيقول `Success`
والموقع بيقع.

(بـ root مش بمستخدم الموقع: ملف `wp-config.php` في مواقع الشركات مقفول قدام مستخدم الموقع. الأمر ده بيعدّل الملف بس،
ومابيشغّلش الموقع ولا أي إعدادات WP-CLI جوه فولدرات الموقع.)

لو الموقع وقع بعد أمر قديم كتبته بإيدك (صفحة بيضا أو `Parse error`)، الأمر ده بيشيل السطر ويرجّعه:

```bash
W=/home/wfo-acme/htdocs/acme.<الدومين>
cd / && WP_CLI_CONFIG_PATH=/dev/null wp --allow-root --skip-packages --skip-plugins --skip-themes --path="$W" config delete WFO_HQ_TRUSTED_KEYS --type=constant && php -l "$W/wp-config.php"
```

بعد ما المفتاح يتحط صح، السطر `licence` في `site_status` مايقولش `no_trusted_keys` تاني.

وبعدها في صفحة الاشتراك في الموقع اضغط **Ask HQ now**. الخطوة دي للموقع التجريبي بس: قبل الإطلاق المفتاح الحقيقي
بيتحط في البلجن نفسه، فمش هتحتاجها مع العملاء.

في الخطوة 6: لو إشعارات البريك داخل البرنامج مقفولة في الإعدادات، العدّاد هيفضل صفر حتى لو التنبيه اتبعت على
الموبايل. اتأكد إنها مفتوحة قبل الخطوة.

لو أي خطوة وقفت: ابعتلي ناتج الأمرين، وآخر 30 سطر من `/var/log/wfo-agent.log`.

## 9.3: HQ يقع في نص الوردية ويرجع

الفكرة: الموقع يفضل يسجّل الحضور وHQ واقع، ومايضيعش أي سطر، ولما الفلوس تتدفع يرجع كامل.

1. خلّي HQ التجريبي يطلّع ترخيص يخلص بعد 15 دقيقة بدل 7 أيام. على سيرفر HQ:
   ```bash
   sudo -u <مستخدم HQ> -H -- wp --path=/home/<مستخدم HQ>/htdocs/<دومين HQ> config set WP_ENVIRONMENT_TYPE staging --type=constant
   sudo -u <مستخدم HQ> -H -- wp --path=/home/<مستخدم HQ>/htdocs/<دومين HQ> config set WFOHQ_STAGING_LICENCE_MINUTES 15 --raw --type=constant
   ```
   صفحات HQ هتطلّع رسالة صفرا إن التراخيص بقت 15 دقيقة. ده بيشتغل على HQ تجريبي بس: على HQ الحقيقي HQ بيتجاهله.
   بعدها في صفحة الاشتراك في الموقع اضغط **Ask HQ now**، علشان ياخد الترخيص القصير. اتأكد إن **Valid until** في نفس الصفحة
   بقى بعد ربع ساعة من دلوقتي. لو لسه بعد 7 أيام، يبقى الأمر ماتنفّذش صح (HQ بيطلّع رسالة زرقا بدل الصفرا).

   طول ما الترخيص القصير شغّال، الموقع بيجدّده بعد ما يخلص بدقيقة، فهتلاقيه `limited` دقيقة أو اتنين كل ربع ساعة حتى
   وHQ شغّال. ده طبيعي في التجربة دي بس. علشان كده اعمل الخطوة 2 بعد **Ask HQ now** على طول، وشيل الترخيص القصير بعد
   الخطوة 8 على طول.
2. الموظف يعمل حضور. ابعتلي `site_status` واحتفظ بالرقمين `total` و`last_id` من السطر `attendance`.
3. اقطع HQ عن سيرفر الشركات. ده بيقطعه عن كل المواقع اللي على السيرفر وعن الوكيل كمان، فأخطاء في سجل الوكيل
   وقت التجربة طبيعية:
   ```bash
   cp -n /etc/hosts /root/hosts.before-hq-test
   grep -q wfo-hq-test /etc/hosts || echo "192.0.2.1 <دومين HQ> # wfo-hq-test" >> /etc/hosts
   getent hosts <دومين HQ>
   ```
   آخر أمر لازم يطبع `192.0.2.1`. لو السيرفر عمل restart وقت التجربة، شغّل `getent` تاني: بعض السيرفرات بترجّع
   الملف لوضعه الأصلي، ولو ده حصل شغّل الأمرين اللي قبله تاني.
4. استنى من 17 لـ 20 دقيقة، لحد ما `site_status` يقول `applied=limited`.
5. المفروض تشوف `applied=limited enforced=yes`: الحضور شغّال، والتعديلات الإدارية مقفولة. الموظف يعمل حضور
   وانصراف، وأدمن الشركة يجرّب تصدير الموظفين (لازم يشتغل). ابعتلي `site_status`: `total` و`last_id` لازم
   يكونوا أكبر من اللي في الخطوة 2.
6. رجّع HQ:
   ```bash
   sed -i '/# wfo-hq-test$/d' /etc/hosts
   getent hosts <دومين HQ>
   ```
   آخر أمر لازم يطبع عنوان HQ الحقيقي، مش `192.0.2.1`.
7. في HQ سجّل الدفع لو فيه فاتورة متأخرة. في الموقع، صفحة الاشتراك ← **Ask HQ now**. لو قال "HQ not reachable" أول ما رجّعته،
   استنى دقيقة (الزرار بيقول إمتى ينفع تاني) واضغطه تاني.
8. المفروض تشوف `applied=full enforced=yes` تاني. ابعتلي `site_status` و`hq_status`.

## بعد التجربة

- امسح الشركة التجريبية من CloudPanel، أو سيبها للتجارب الجاية.
- شيل الترخيص القصير من HQ: `wp config delete WFOHQ_STAGING_LICENCE_MINUTES` (بنفس `sudo -u` و`--path` اللي فوق).
  سطر `WP_ENVIRONMENT_TYPE staging` تسيبه على HQ التجريبي، لكن لو السيرفر ده هيبقى HQ الحقيقي في يوم، امسحه بنفس الطريقة.
- اتأكد إن القطع اتشال: `grep -c wfo-hq-test /etc/hosts` لازم يطبع `0`.
