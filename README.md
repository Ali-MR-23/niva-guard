# NIVA Guard

**See and control every outgoing connection of your WordPress plugins and themes.**
Log each connection with its timing, block ads and promotional notices, cache license checks instead of cutting them off, skip unreachable hosts automatically, turn WP-Cron into a real server cron, and answer scanner probes with a fast static 404.

[فارسی](#فارسی) · [Install](#installation-guide) · [Features](#features-in-detail) · [Screenshots](#screenshots) · [FAQ](#faq)

Requires WordPress 6.0+ · PHP 7.4+ · License GPLv2 or later · Translatable admin UI (LTR and RTL)

---

## Why this plugin exists

Many plugins and themes call home on every page load or in the dashboard: advertising feeds, news widgets, license checks, update checks, usage tracking. On a slow or filtered network (some hosting regions cannot reach many foreign servers at all) each of those calls can wait 5 to 15 seconds and slow down the whole site.

NIVA Guard shows **which plugin connects to which address and how much time it costs**, then lets you decide for each connection: leave it, block it, or (for licenses) cache the answer.

## Screenshots

| Overview | Connections |
|---|---|
| ![Overview](docs/screenshots/panel-overview.png) | ![Connections](docs/screenshots/panel-known.png) |

| Dashboard clean-up | Server tools and WP-Cron |
|---|---|
| ![Dashboard](docs/screenshots/panel-dash.png) | ![Server and 404](docs/screenshots/panel-server.png) |

| Auto circuit breaker | Deep tracking and code scan |
|---|---|
| ![Circuit breaker](docs/screenshots/panel-brk.png) | ![Deep tracking](docs/screenshots/panel-deep.png) |

On a phone, in a right-to-left language:

![Three phone screens of the settings page in Persian](docs/screenshots/panel-phone.png)

---

## Installation guide

### Requirements
- WordPress 6.0 or newer, PHP 7.4 or newer.
- An administrator account (the settings page needs the `manage_options` capability).
- Nothing else. The plugin has no dependencies and makes **no external connections of its own**.

### Option 1: upload the zip from the dashboard (recommended)
1. Open the [latest release](https://github.com/Ali-MR-23/niva-guard/releases/latest) and download **`niva-guard-2.7.1.zip`** (the file under *Assets*, not "Source code").
2. In WordPress go to **Plugins → Add New → Upload Plugin**, choose the zip and click **Install Now**.
3. Click **Activate Plugin**.
4. Open **Settings → NIVA Guard**.

### Option 2: cPanel / FTP
1. Unzip `niva-guard-2.7.1.zip` on your computer. You get one folder named `niva-guard`.
2. Upload that folder to `wp-content/plugins/` (File Manager or FTP).
3. Activate the plugin in **Plugins**.

### Option 3: Git or WP-CLI
```bash
cd wp-content/plugins
git clone https://github.com/Ali-MR-23/niva-guard.git niva-guard
wp plugin activate niva-guard
```

### First-time setup (about 3 minutes)
1. **Overview**: leave *Plugin enabled* and *Log connections* on. Browse your site and the dashboard for a few minutes so the plugin can record connections.
2. **Advanced → Load before other plugins**: turn it on and save. This installs one small file in `wp-content/mu-plugins` so no plugin can connect before the logger starts. (Nothing is written outside the plugin folder until you do this.)
3. **Connections → Relevant to this site**: click **Select recommended (ads and notices)** to select advertising and promotional feeds in one click, review the list, then **Save settings**.
4. **License checks**: do not block them. Turn on **Cache** instead (see below).
5. Come back after a day, open **Overview** and see which plugin costs the most time. The **Connections** table lists the slowest addresses first, also those that are not in the built-in list.

### Upgrading
Upload the new zip the same way (**Add New → Upload Plugin**) and WordPress offers to replace the current version. Settings and the report are kept, and the files of the server tools are refreshed on the first visit after the update.

### Coming from "NIVA HTTP Guard"
Deactivate the old plugin first, then activate NIVA Guard. Your settings, log, report data and menu choices are migrated automatically.

### Uninstalling
Deactivate the plugin to remove every file it created outside its own folder (mu-plugin files, `404.html`, the `.htaccess` block and the `DISABLE_WP_CRON` line). Deleting the plugin also removes its options, report table, stored license answers, log folder and `.htaccess` backups.

### Troubleshooting installation
- **"Plugin file does not exist" / "package could not be installed"**: you uploaded the wrong zip. Use the zip from the release *Assets*, or make sure the zip contains one top-level `niva-guard` folder.
- **Cannot write files**: if WordPress cannot write to `mu-plugins`, `.htaccess` or `wp-config.php`, the settings page shows download buttons and copy-paste instructions instead.
- **Site shows an error after enabling a server tool**: after every change the plugin opens the home page, the login page, `admin-ajax.php` and the comment form. If one that worked before stops working, `.htaccess` or `wp-config.php` is put back automatically. You can also remove the files listed above by hand.

---

## Features in detail

The settings page is **Settings → NIVA Guard** and has five tabs: Overview, Connections, Dashboard, Server and 404, Advanced.

### 1. Overview
- **Where the time goes**: how long your site waited for other servers, by plugin, and the ten slowest addresses with count, total and longest wait. Click a plugin to see its addresses.
- **Who waited**: the same report for visitors of the site, for the dashboard, or for background work such as the cron, so you see first what slows down your visitors.
- **Time saved**: an estimate of the waiting your settings have avoided, compared without and with the plugin, and day by day for the last 30 days. Each blocked, cached or skipped connection counts with the time its address usually took on your site; a connection that is cut short counts with the difference.
- **Warnings**: a notice on the Dashboard screen and a number in the menu when the scheduled tasks stop running, when their last run broke off with an error, or while the circuit breaker skips a server. Each can be hidden for a week, or all of them turned off.
- **Plugin enabled**: master switch. Off means no connection is touched.
- **Log connections**: every connection is recorded in the database and in a text file (`wp-content/uploads/niva-guard/`), with caller, address, context (site, admin, cron, AJAX, REST) and duration.
- **Reports**: a downloadable summary, the text log, and a report text to copy and send.
- **Private by default**: API keys, tokens, license numbers and e-mail addresses inside an address are replaced by `{key}` or `{id}` before anything is stored. Addresses that differ only by a number (orders, users) share one row.

### 2. Connections
One table with a built-in registry of **59 known connections** and every other address seen on your site, sorted by the time it costs.

- **Relevant to this site / All connections**: the first list shows what your active plugins and theme use, what was seen and what you switched on; the second shows everything.
- **Search and type filters**: *Ad*, *Notice / news*, *License*, *Version check*, *Payment / SMS*, *Plugin function*, *Third party*, *Seen only*, *Switched on*.
- **Impact on speed**: total time, number of calls, blocked, cached and failed calls, and the slowest call.
- **Block**: closes the connection completely. The request fails instantly instead of waiting.
- **Block on trial**: next to the save button, choose an hour, a day, three days or a week for the blocks you have just switched on. If you do not press *Keep the block*, they open again by themselves.
- **Time limit per server**: plugins often wait 10 to 30 seconds for a server. With a limit the server is still asked, but nobody waits longer than you allow. The usual and the longest time are shown next to it. Payment, SMS and email services, downloads, WordPress core and everything that happens while a customer is paying always keep their own time.
- **Cache** (license and version-check items): a valid response is kept for the chosen number of hours, so the vendor's server is not asked on every request and the license is **not cut off**. Answers such as "invalid" or "expired" are never kept, and activating or deactivating a license always reaches the real server.
- **Forget the stored answers**: one click after you renew or change a license.
- **Select recommended / Clear all**: one click to select all ads and promotional feeds, or to reset.
- **Manual blocking**: your own addresses, one per line; `{id}` stands for a part that changes.
- **Take a whole plugin offline**: everything the plugin sends out is closed except wordpress.org. The plugin keeps working locally.
- Blocking a *License*, *Payment / SMS* or *Plugin function* item, or taking such a plugin offline, asks first, because it can lock a theme or stop orders, login codes and emails.

Covered sources include WooCommerce (promotions, WooPayments ads, tracking, PayPal IPN, product-key checks), Jetpack and WordPress.com, WordPress core and plugin version checks, LiteSpeed Cache and QUIC.cloud, Solid Security, Rank Math, Elementor, Yoast SEO (including translations feeds, Wincher and VIP Theme), WPForms, WP Mail SMTP, Code Snippets, and many Persian plugins and themes (Persian WooCommerce and SMS plugins, Digits, RTL plugins, Mahdis Web theme, Digify, Ace Plugins, Emalls, Torob, payamak-panel and Niva licenses).

### 3. Dashboard
Clean the admin without deactivating anything.
- **Dashboard widgets**: the list of widgets detected on your dashboard with the plugin that adds each one; tick to remove. The widget code does not run and its feed is not fetched.
- **Admin menu items**: tick the items to hide (Dashboard, Settings and Plugins are protected so you cannot lock yourself out). Items are only hidden, not removed: the plugin stays active and its page still opens with a direct link. This includes menus that other plugins add very late.
- **Ready-made switches**: WordPress news widget, external widget and feed of a Persian calendar plugin, Elementor news widget, Yoast widget feed, Jetpack offline mode, Persian WooCommerce SMS ads.
- **Promotional notices by keyword**: write words (one per line) and any admin notice whose text contains them is hidden. Links are compared only when you write a part of an address, so a security warning is never hidden because of where its link goes. Errors and "new version" notices always stay visible.

### 4. Server and 404
Each tool is optional, off by default and writes files only after you enable it and save. On a multisite network these files belong to the whole network, so only the network administrator can change them, on the main site.

**Heartbeat control**
- Separate mode for **Dashboard**, **Post editor**, **Other admin pages** and **Front-end**: *WordPress default*, *Slow down (use the interval)* or *Turn off*.
- Interval from 15 to 3600 seconds (300 = every 5 minutes). The post editor never waits longer than 120 seconds, so autosave and post locking keep working.
- Implemented as its own mu-plugin file, so it keeps working if you deactivate other things.

**Fast 404**
- Scanner bots probe addresses like `.env`, `backup.sql`, `wp-config.php.bak` or fake `.php` files. Instead of loading WordPress and the database for each one, the server answers with a light static `404.html`.
- Creates a separate mu-plugin, a designed bilingual `404.html` (RTL for Persian, LTR for others, no external fonts) and a marked block in `.htaccess`.
- **One light page for every address that does not exist**, instead of the 404 page of your theme. You can put your own `404.html` in the site root; it is left untouched.
- **What exists keeps working**: real files such as `wp-comments-post.php`, `wp-signup.php` or a script of your own are never answered with a 404. `?p=ID` short links, old slugs and SEO redirects still work, also when WordPress has its own folder or runs as a multisite network.
- **Exceptions**: addresses that WordPress should answer itself, for example old `.php` addresses that you redirect (`/old-product.php`, `/old-shop/*`).
- **Strict mode** (optional) also blocks existing script files outside WordPress core, plugins and themes.
- Backs up `.htaccess` first and **rolls back automatically** if a page that worked before stops working. Provides an Nginx snippet and downloads for manual installation.

**WordPress cron (wp-cron)**
- Turns off the built-in cron (it runs inside visitors' page loads) by adding one marked `DISABLE_WP_CRON` line to `wp-config.php`. If the site breaks, the file is restored automatically. The line is removed when you switch the option off or deactivate the plugin.
- Choose how often the server should run it: 1, 5, 10, 15, 30 minutes or 1 to 6 hours.
- Shows a **ready cron job** matched to your PHP version and your real path, for cPanel (EasyApache `ea-phpXX`, default PHP), CloudLinux alt-php, DirectAdmin, Plesk, any host, WP-CLI, wget and curl. It gives the full crontab line and a **Copy command only** button for the cPanel form.
- **Cron activity**: last successful run, last failed run (with the error), how it was started (server command or web request) and the next scheduled task. A warning appears if scheduled tasks are overdue.

### 5. Advanced

**Auto circuit breaker**: for servers that cannot reach some foreign hosts and wait many seconds every time. A host that fails (or answers slower than a limit) several times in a row is skipped for a while without waiting.
- Configurable skip time (hours), failures in a row, and the "too slow" limit in seconds.
- License, payment, SMS and email services are never skipped, and nothing is skipped while a customer is paying. You can add exempt hosts; developers can add domains with the `nivawpg_vital_hosts` filter.
- A table lists watched hosts, their status, when the skip ends, how many times it activated and the last error, with **Release** for one host or all of them.

**Deep tracking**: some plugins bypass the WordPress HTTP API.
- **Direct PHP connections**: `file_get_contents( 'http…' )` and `fopen` are recorded in the same table and the same blocking rules apply.
- **Plugin code scan**: a static scan lists, per plugin and file, where `curl`, sockets or `fopen` are used and which hosts or IPs are written in the code, with library files counted separately. It runs in short steps with a progress bar, so large sites do not run into a time limit.

**mu-plugin loader**: one small file in `mu-plugins` so the guard starts before every other plugin. Shows its status and a repair link.

### Languages and direction
The settings page is written in English and is fully translatable; it follows the site language and switches between LTR and RTL. Source translation files (Persian, Arabic, Turkish, Russian, German, French, Spanish, Chinese) are kept in `translations/` for import into translate.wordpress.org.

---

## Files outside the plugin folder (only when you enable them)

| File | Created by | Removed when |
|---|---|---|
| `wp-content/mu-plugins/niva-guard-loader.php` | Load before other plugins | option off, deactivate |
| `wp-content/mu-plugins/niva-guard-heartbeat.php` | Heartbeat control | option off, deactivate |
| `wp-content/mu-plugins/niva-guard-fast-404.php` | Fast 404 | option off, deactivate |
| `404.html` and a block in `.htaccess` | Fast 404 | option off, deactivate |
| up to three `.htaccess.nivawpg-backup-*` files | Fast 404 | uninstall |
| one line in `wp-config.php` | Disable WP-Cron | option off, deactivate |
| `wp-content/uploads/niva-guard/` | Logging | uninstall |

The report is kept in one small database table (`nivawpg_seen`, at most 500 rows), which is removed when you delete the plugin. Your settings are kept for a later installation, unless you turn on **Delete the settings too** on the Advanced tab.

## FAQ

**Does it send my data anywhere?** No. It makes no external connections. The log stays on your site.

**Can blocking something break my site?** Blocking *License*, *Payment / SMS* or *Plugin function* connections can. Use *Cache* for licenses and read the warning before blocking a function. Ads, news and tracking are safe to block.

**Does it work on Nginx?** The logger, circuit breaker, cron control and Heartbeat work everywhere. Fast 404 cannot edit `.htaccess` on Nginx, so it shows the equivalent Nginx snippet.

**Fast 404 shows a plain page instead of my theme's 404 page.** That is what it does: an address that does not exist costs almost nothing. Put your own `404.html` in the site root to use your own design, or turn Fast 404 off to get the theme's page back.

**My old `.php` addresses are redirected and now show a 404.** Add them under **Server and 404 → Addresses that WordPress should answer itself**.

**Do I need the mu-plugin loader?** It is recommended: without it a plugin that loads earlier than this one could connect before the logger starts.

**What happens if I disable WP-Cron but forget to add the server cron?** Scheduled posts, emails, backups and WooCommerce jobs stop running. The cron card warns you when tasks are overdue. Add the server job first.

## Contributing

Issues and pull requests are welcome. All PHP, CSS and JavaScript files are unminified. New text must be written in English with the `niva-guard` text domain and wrapped in the translation functions.

## Author

Ali Mohajer · [GitHub](https://github.com/Ali-MR-23) · [WordPress.org profile](https://profiles.wordpress.org/alimohajer/)

Licensed under the GPL, version 2 or later.

---

## فارسی

**NIVA Guard** همه‌ی اتصال‌های بیرونی افزونه‌ها و قالب‌های وردپرس را نشان می‌دهد و کنترل می‌کند: ثبت هر اتصال با زمان آن، بستن تبلیغ و اعلان، کش کردن بررسی لایسنس به‌جای قطع کردنش، رد شدن خودکار از سرورهای در دسترس‌نبودنی، تبدیل WP-Cron به کرون واقعی سرور و پاسخ سریع ۴۰۴ به اسکنرها.

### چرا ساخته شد
خیلی از افزونه‌ها و قالب‌ها در هر بارگذاری صفحه یا در پیشخوان به سرور سازنده وصل می‌شوند: فید تبلیغ، خبر، بررسی لایسنس و نسخه، آمار استفاده. روی سرورهایی که دسترسی‌شان به سرویس‌های خارجی ضعیف یا فیلتر است، هر اتصال ۵ تا ۱۵ ثانیه معطل می‌ماند و کل سایت کند می‌شود. این افزونه نشان می‌دهد **کدام افزونه به کجا وصل می‌شود و چقدر زمان می‌برد**، و برای هر اتصال تصمیم با شماست: بگذارید باشد، ببندید، یا (برای لایسنس) پاسخش را کش کنید.

### راهنمای نصب
**الزامات:** وردپرس ۶٫۰ یا بالاتر، PHP نسخه‌ی ۷٫۴ یا بالاتر، حساب مدیر. افزونه هیچ وابستگی ندارد و خودش هرگز به سرویس بیرونی وصل نمی‌شود.

**روش ۱ (پیشنهادی): آپلود از پیشخوان**
۱. از صفحه‌ی [آخرین Release](https://github.com/Ali-MR-23/niva-guard/releases/latest) فایل **`niva-guard-2.7.1.zip`** را دانلود کنید (از بخش Assets، نه «Source code»).
۲. در وردپرس: **افزونه‌ها ← افزودن ← بارگذاری افزونه**، فایل را انتخاب و **همین حالا نصب کن** را بزنید.
۳. **فعال‌سازی افزونه** را بزنید و به **تنظیمات ← NIVA Guard** بروید.

**روش ۲: cPanel یا FTP:** zip را روی کامپیوتر باز کنید (یک پوشه‌ی `niva-guard` می‌گیرید)، پوشه را در `wp-content/plugins/` آپلود و در بخش افزونه‌ها فعالش کنید.

**روش ۳: Git یا WP-CLI**
```bash
cd wp-content/plugins
git clone https://github.com/Ali-MR-23/niva-guard.git niva-guard
wp plugin activate niva-guard
```

**تنظیم اولیه (حدود ۳ دقیقه)**
۱. در **نمای کلی** گزینه‌های «افزونه فعال» و «ثبت اتصال‌ها» را روشن بگذارید و چند دقیقه سایت و پیشخوان را بگردید تا اتصال‌ها ثبت شوند.
۲. در **پیشرفته**، «لود شدن قبل از بقیه‌ی افزونه‌ها» را روشن و ذخیره کنید (یک فایل کوچک در `mu-plugins` می‌سازد). تا این کار را نکنید چیزی بیرون از پوشه‌ی افزونه نوشته نمی‌شود.
۳. در **اتصال‌ها ← مرتبط با این سایت**، دکمه‌ی «انتخاب پیشنهادی (تبلیغ و اعلان)» را بزنید و ذخیره کنید.
۴. بررسی لایسنس را **مسدود نکنید**؛ به‌جایش «کش» را روشن کنید.
۵. یک روز بعد در **نمای کلی** ببینید کدام افزونه بیشترین وقت را گرفته است؛ جدول **اتصال‌ها** کندترین آدرس‌ها را بالاتر از همه نشان می‌دهد.

**به‌روزرسانی:** zip جدید را به همان روش آپلود کنید؛ تنظیمات و گزارش حفظ می‌شود. **اگر از «NIVA HTTP Guard» می‌آیید:** اول نسخه‌ی قدیمی را غیرفعال کنید؛ تنظیمات خودکار منتقل می‌شود. **حذف:** با غیرفعال کردن افزونه همه‌ی فایل‌هایی که بیرون از پوشه‌اش ساخته (mu-plugin، `404.html`، بلوک `.htaccess` و خط `DISABLE_WP_CRON`) پاک می‌شود. با پاک کردن خود افزونه، تنظیمات، جدول گزارش، پاسخ‌های کش‌شده‌ی لایسنس، پوشه‌ی لاگ و پشتیبان‌های `.htaccess` هم حذف می‌شوند.

**اگر نصب خطا داد:** پیام «پرونده پیدا نشد» یعنی zip اشتباه آپلود شده؛ فایل Assets را بگذارید. اگر وردپرس اجازه‌ی نوشتن در `mu-plugins`، `.htaccess` یا `wp-config.php` ندهد، صفحه‌ی تنظیمات دکمه‌ی دانلود و راهنمای دستی نشان می‌دهد.

### امکانات به‌تفصیل
صفحه‌ی تنظیمات پنج تب دارد: نمای کلی، اتصال‌ها، پیشخوان، سرور و ۴۰۴، پیشرفته.

- **نمای کلی:** وقت صرفه‌جویی‌شده (تخمینی، با مقایسه‌ی «بدون» و «با» افزونه و نمودار ۳۰ روز)، نمودار «وقت سایت کجا می‌رود» به تفکیک افزونه و جدا برای بازدیدکننده‌ها، پیشخوان و پس‌زمینه، ده آدرس کند، هشدار وقتی کارهای زمان‌بندی‌شده از کار می‌افتند یا از سروری رد می‌شویم، دانلود گزارش خلاصه و لاگ، کلید اصلی و ثبت اتصال‌ها. کلید API، توکن، شماره‌ی لایسنس و ایمیلِ داخل آدرس‌ها پیش از ذخیره با `{key}` یا `{id}` جایگزین می‌شود و آدرس‌هایی که فقط شماره‌شان فرق دارد (مثل سفارش‌ها) یک ردیف می‌گیرند.
- **اتصال‌ها:** یک جدول با ۵۹ اتصال شناخته‌شده و همه‌ی آدرس‌های دیده‌شده در سایت شما، به ترتیب وقتی که می‌گیرند؛ با نوع (تبلیغ، اعلان/خبر، لایسنس، بررسی نسخه، پرداخت/پیامک، کارکرد افزونه، شخص ثالث)، کلید «مسدود» و کلید «کش»، جست‌وجو و فیلتر. پاسخ «نامعتبر» یا «منقضی» هیچ‌وقت کش نمی‌شود و فعال کردن لایسنس همیشه به سرور اصلی می‌رسد. قبل از مسدود کردن لایسنس، پرداخت، پیامک یا کارکرد افزونه هشدار می‌دهد. مسدودسازی می‌تواند آزمایشی باشد (یک ساعت، یک روز، سه روز یا یک هفته) و اگر نگهش ندارید خودبه‌خود باز می‌شود. برای هر سرور می‌توانید به‌جای قطع کامل، مهلت کوتاه‌تری بگذارید؛ سرویس‌های پرداخت، پیامک و ایمیل همیشه مهلت خودشان را دارند. در همین تب می‌توانید آدرس دلخواه ببندید یا یک افزونه را کامل آفلاین کنید (به‌جز wordpress.org).
- **پیشخوان:** حذف ویجت‌های پیشخوان، پنهان کردن آیتم‌های منو (حتی منوهایی که افزونه‌ها دیر اضافه می‌کنند؛ پیشخوان، تنظیمات و افزونه‌ها محافظت‌شده‌اند)، کلیدهای آماده‌ی ویجت خبر وردپرس، پارسی‌دیت، المنتور، Yoast، Jetpack و تبلیغ پیامک، و پنهان کردن اعلان‌های تبلیغاتی با کلیدواژه. فیلتر فقط متن اعلان را می‌بیند؛ اعلان‌های خطا و نسخه‌ی جدید همیشه می‌مانند.
- **سرور و ۴۰۴** (در شبکه‌ی چندسایتی فقط برای مدیر شبکه، در سایت اصلی):
  - **Heartbeat** جداگانه برای پیشخوان، ویرایشگر، سایر صفحات ادمین و بخش بازدیدکننده (پیش‌فرض، کند کردن یا خاموش). در ویرایشگر فاصله هیچ‌وقت بیشتر از ۱۲۰ ثانیه نمی‌شود تا ذخیره‌ی خودکار و قفل نوشته کار کند.
  - **۴۰۴ سریع** برای اسکنرها با صفحه‌ی ۴۰۴ دوزبانه‌ی زیبا (راست‌به‌چپ برای فارسی، بدون فونت خارجی) و بلوک `.htaccess` با پشتیبان و بازگشت خودکار. هر آدرسی که وجود ندارد به‌جای صفحه‌ی ۴۰۴ قالب همین صفحه‌ی سبک را می‌گیرد. فایل‌هایی که وجود دارند (مثل `wp-comments-post.php` و `wp-signup.php`)، لینک‌های کوتاه `?p=ID` و ریدایرکت‌ها دست نمی‌خورند. آدرس‌های قدیمی `.php` را که ریدایرکت می‌کنید در کادر استثنا بنویسید.
  - **کرون وردپرس:** خاموش کردن wp-cron با یک خط در `wp-config.php`، انتخاب فاصله‌ی اجرا (۱ دقیقه تا ۶ ساعت)، دستور کرون آماده برای cPanel (EasyApache، PHP پیش‌فرض)، CloudLinux، دایرکت‌ادمین، پلسک، WP-CLI، wget و curl متناسب با نسخه‌ی PHP و مسیر واقعی سایت، و نمایش «آخرین اجرای موفق/ناموفق»، نحوه‌ی اجرا و کار زمان‌بندی‌شده‌ی بعدی. اول کرون سرور را بسازید، بعد wp-cron را خاموش کنید.
- **پیشرفته:**
  - **قطع‌کننده‌ی خودکار:** سروری که چند بار پشت سر هم خطا یا کندی بدهد مدتی بدون انتظار رد می‌شود. لایسنس، پرداخت، پیامک و ایمیل همیشه مستثنا هستند و هنگام پرداخت مشتری هیچ سروری رد نمی‌شود.
  - **ردیابی عمیق:** ثبت اتصال‌های مستقیم PHP (`file_get_contents`، `fopen`) و اسکن مرحله‌به‌مرحله‌ی کد افزونه‌ها برای `curl` و socket، همراه با فایل و آدرس مقصد.
  - **لودر mu-plugin:** یک فایل کوچک تا این افزونه پیش از بقیه اجرا شود.
- **زبان:** رابط به انگلیسی نوشته شده و قابل ترجمه است (ترجمه‌ها از translate.wordpress.org می‌آیند)، با تغییر خودکار راست‌به‌چپ و چپ‌به‌راست.

### مجوز
GPLv2 یا بالاتر.
