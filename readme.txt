=== NIVA Guard ===
Contributors: alimohajer
Tags: performance, http, notices, heartbeat, 404
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 2.7.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

See and control every outgoing connection of your plugins and themes: log with timing, block ads and notices, cache licenses, fast 404.

== Description ==

See and control every outgoing connection of your WordPress plugins and themes. Log each connection with its timing, block ads and promotional notices, cache license checks instead of cutting them off, limit how long a slow server may keep your site waiting, skip unreachable hosts automatically, turn WP-Cron into a real server cron, and answer addresses that do not exist with a fast static 404.

Many plugins and themes call home on every page load or in the dashboard: advertising feeds, news widgets, license checks, update checks, usage tracking. On a slow or filtered network (some hosting regions cannot reach many foreign servers at all) each of those calls can wait 5 to 15 seconds and slow down the whole site.

NIVA Guard shows which plugin connects to which address and how much time it costs, then lets you decide for each connection: leave it, block it, give it a time limit, or (for licenses) cache the answer. It also counts how much waiting this has saved. Nothing is blocked by default: every switch is off until you turn it on.

**Connections**

* Logs every outgoing HTTP connection made through the WordPress HTTP API, with the caller (plugin, must-use plugin or theme), the address, the context (site, admin, cron, AJAX, REST) and the time it took. Keys and tokens in an address are never stored.
* The Overview shows where the time goes: how long your site waited for other servers, by plugin, and the slowest addresses.
* Who waited is recorded as well: visitors of the site, people in the dashboard, or background work such as the cron. So you see first what slows down your visitors.
* Time saved: an estimate of the waiting your settings have avoided, with a comparison without and with the plugin and the last 30 days.
* One table holds a built-in list of more than 50 known connections (advertising, news feeds, update checks, license checks, tracking), each with an explanation, a type and a separate switch, together with every other address that was seen on your site. It is sorted by the time each address costs. "Relevant to this site" lists only what matches your active plugins and themes.
* Block a connection completely, or **cache** a license response for a few hours instead of cutting it off. Blocking a license, payment, SMS or plugin-function connection shows a warning first.
* Block on trial: choose an hour, a day, three days or a week. If you do not confirm the block, it opens again by itself.
* Time limit per server: instead of 10 to 30 seconds, a plugin waits only as long as you allow. Payment, SMS and email services and downloads always keep their own time.
* Take a whole plugin offline: everything it sends out is closed except wordpress.org.
* Automatic circuit breaker: a host that fails or answers slowly several times in a row is skipped for a while, so an unreachable server no longer adds seconds to every page. License, payment, SMS and email services and the hosts you choose are never skipped.
* Optional deep tracking of direct PHP connections (`file_get_contents( 'http…' )`, `fopen`) and a static scan of plugin code for `curl` and `fsockopen`.
* A warning on the Dashboard screen when the scheduled tasks of WordPress stop running, or while the circuit breaker skips a server. It can be hidden for a week or turned off.
* Reports: counters (connections, total wait, avoided connections, time saved), a downloadable text log and summary, and a list of the slowest connections.

**Dashboard and admin clean-up**

* Remove the dashboard widgets you choose; the widget code does not run and its feed is not fetched.
* Hide admin menu items (only hidden, not removed; Dashboard, Settings and Plugins are protected so you cannot lock yourself out).
* Hide promotional admin notices by keyword. Error notices and "new version" notices always stay visible.

**Server tools (each one is optional and off until you enable it)**

* Heartbeat control: slow down or turn off the WordPress Heartbeat separately for the dashboard, the post editor, other admin pages and the front-end.
* Fast 404: every address that does not exist gets one light static page. Scanner probes (`.env`, backups, fake PHP files) are answered before WordPress is loaded, and other missing pages get the same page instead of the 404 page of the theme. Files that exist (`wp-login.php`, `wp-comments-post.php`, `wp-signup.php`, your own scripts), redirects of pages and short links keep working. A backup of `.htaccess` is kept and restored automatically if the site returns a server error.
* WordPress cron: turn off the built-in wp-cron (adds `DISABLE_WP_CRON` to `wp-config.php`) and get a ready cron command for cPanel, CloudLinux, DirectAdmin, Plesk, WP-CLI, wget and curl, matched to your PHP version and your real path, with a sensible interval from 1 minute to 6 hours. The settings page also shows the last successful run, the last failed run and the next scheduled task.
* On a multisite network only the network administrator can use the tools that change shared files, in the settings of the main site.

**Privacy and safety**

* The plugin makes no external connections of its own and sends no data anywhere. The log stays on your site.
* Files outside the plugin folder are created only after you enable the related option and save; they are removed when you turn the option off or deactivate the plugin.
* The settings page is written in English, is fully translatable (translations are managed on translate.wordpress.org) and adapts to left-to-right and right-to-left languages.

Source code and issue tracker: https://github.com/Ali-MR-23/niva-guard

== Installation ==

1. Upload the plugin to `/wp-content/plugins/niva-guard/` or install it from the Plugins screen.
2. Activate it. Nothing is written outside the plugin folder at this point.
3. Open **Settings → NIVA Guard**, review the options and save.
4. Browse the site and the dashboard for a few minutes so connections are recorded, then open the **Connections** tab and review the list. For licenses use **Cache** instead of **Block**.
5. Optional: turn on **Load before other plugins** in the **Advanced** tab so no plugin can connect before the logger starts.

== Frequently Asked Questions ==

= Does the plugin send any data to another server? =

No. It does not connect to any external service. The only requests it makes go to your own site: the home page, the login page, `admin-ajax.php` and the comment form, before and after it changes `.htaccess` or `wp-config.php`. If one of them stops working, the change is undone. The connection log is stored only on your own site (database and a text file in the uploads folder).

= Which files does it create outside its own folder? =

Only if you turn the related option on and save the settings:

* `wp-content/mu-plugins/niva-guard-loader.php` — "Load before other plugins", so no connection escapes the logger.
* `wp-content/mu-plugins/niva-guard-heartbeat.php`, `niva-guard-fast-404.php` — the server tools.
* `404.html` in the site root and a block between `# BEGIN NIVA WP Guard` and `# END NIVA WP Guard` in `.htaccess` — Fast 404. A backup of `.htaccess` is saved first and restored automatically if the site returns a server error afterwards.
* `wp-config.php` — only if you turn on "Disable the built-in WordPress cron": one marked line `define( 'DISABLE_WP_CRON', true );` is added (and removed again when you turn the option off or deactivate the plugin). If the site returns a server error afterwards, the file is restored automatically.

The log folder `wp-content/uploads/niva-guard/` is created when the first connection is logged. If WordPress cannot write these files, the settings page shows download buttons and manual instructions instead.

Deactivating the plugin removes all of these files and lines and keeps your settings. Deleting it also removes the settings, the report, the stored license answers, the log folder and the `.htaccess` backups.

= Can blocking a connection break something? =

Blocking "license", "payment / SMS" or "plugin function" connections can lock a theme or stop orders, login codes and emails. For licenses use "cache" instead of "block". The settings page warns you before you block these.

= I am not sure whether I can block an address. What should I do? =

Tick the block and choose "on trial" next to the save button. The block works at once, and the Connections tab shows how long it still runs. If something does not work any more, press "Open now". If you do nothing, it opens by itself when the time is over; to keep it, press "Keep the block".

= How is the time saved calculated? =

It is an estimate. For every address the plugin remembers how long an answer usually took on your site. Each connection that is blocked, answered from the cache or skipped counts with that time; a connection that is cut short counts with the difference. If an address was never measured, the usual time of the same server is used; if there is none, nothing is counted and the page tells you so.

= What happens when a server reaches its time limit? =

The plugin that asked gets the same error as if the server had not answered in its own, longer time, so it usually tries again later. Choose more than the usual time of the server; the settings page shows it next to the limit. Payment, SMS and email services, downloads, updates of WordPress itself and everything that happens while a customer is paying are never limited.

= I renewed a license. How do I make the plugin read the new answer? =

Only valid answers are stored, so an expired or inactive license is asked again on the next check. After you renew or change a license you can also press "Forget the stored answers" in the Connections tab; the next check then goes to the license server at once.

= With Fast 404, why do I see a plain page instead of the 404 page of my theme? =

That is what Fast 404 is for: a missing page costs almost nothing. If you want your own design, put your own `404.html` in the main folder of the site; the plugin uses it and does not change it.

= An old .php address of my site used to redirect. What about Fast 404? =

An address that ends in `.php`, `.asp` or a similar extension and does not exist as a file looks like a scanner probe, so it is answered before redirect plugins are loaded. Write such addresses under Server and 404 → "Addresses that WordPress should answer itself", one per line; an asterisk stands for anything, for example `/old-shop/*`. Redirects of normal pages work without this.

= Does it work on Nginx? =

The logger, circuit breaker and Heartbeat control work everywhere. Fast 404 cannot edit `.htaccess` on Nginx; the settings page gives you the equivalent Nginx snippet instead.

= Where is the human-readable source? =

All PHP, CSS and JavaScript files in the plugin are unminified and readable.

== Screenshots ==

1. Overview: the time saved, and where the time goes for visitors, the dashboard and background work.
2. Connections: blocks on trial, and known and seen addresses in one table, sorted by the time they cost, with a block or cache switch for each.
3. Dashboard clean-up: widgets, admin menu items and promotional notices.
4. Server tools: Fast 404, Heartbeat control and the WordPress cron with a ready server command.
5. Advanced: the automatic circuit breaker, deep tracking and the scan of plugin code.
6. The same settings on a phone, in a right-to-left language.

== Changelog ==

= 2.7.1 =
* Fixed: on sites with a persistent object cache the settings could be replaced by empty ones when the cache wrongly reported that there were none.
* Deleting the plugin now keeps your settings, so they are back when you install it again. A new switch on the Advanced tab deletes them too.
* Deleting the old copy in the folder niva-wp-guard while this version is active no longer stops with an error.
* The warning on the dashboard has its buttons opposite the text, also in right-to-left languages.

= 2.7.0 =
* New: time saved. The Overview compares the waiting without and with the plugin and shows the last 30 days. It is an estimate based on the usual time of each address on your site.
* New: time limit per server, as a milder choice than blocking. Payment, SMS and email services, downloads and everything that happens while a customer is paying keep their own time.
* New: block on trial for an hour, a day, three days or a week. Without your confirmation the block opens again by itself.
* New: the report tells who waited: visitors, the dashboard or background work. The connections table can be filtered and sorted by it.
* New: a warning on the Dashboard screen and a number in the menu when the scheduled tasks stop running, when their last run broke off with an error, or while the circuit breaker skips a server. It can be hidden for a week or turned off.

= 2.6.6 =
* Fast 404: files that exist are never closed. The login page, admin-ajax.php, wp-comments-post.php, wp-signup.php and wp-cron.php now also work when WordPress is in its own folder or on a multisite network; where the login page was closed, the first visit after the update opens it again. A new box takes old addresses that you redirect, such as `/old-product.php`.
* Multisite: only the network administrator can use the tools that change shared files (mu-plugins, .htaccess, wp-config.php).
* Circuit breaker: payment, SMS and email services are never skipped, and nothing is skipped while a customer is paying.
* License cache: only valid answers are stored, so an "expired" or "inactive" answer is asked again. New button to forget the stored answers after you renew a license.
* Keys and tokens in an address are no longer written to the log and the report; existing entries are cleaned during the update.
* Safer file changes: `.htaccess` and `wp-config.php` can no longer be left half written when the disk is full, and there is no fatal error on hosts where WordPress uses FTP for files.
* Heartbeat: "Slow down" now also works in the post editor and the post lists.
* The connections of must-use plugins and of plugins that consist of a single file are recorded.
* Addresses that differ only in a number, such as an order number, share one row of the report.
* Promotional notices: the keyword filter looks at the visible text, so a warning is no longer hidden because of the address of a link in it.
* The plugin code scan works in short steps, so it also finishes on large sites.
* The report has its own database table and the plugin needs fewer queries.
* New settings page: five tabs instead of nine, one table of connections sorted by the time they cost, and usable on a phone, with the keyboard and with a screen reader.
* Deleting the plugin also removes the stored license answers and the `.htaccess` backups.

= 2.6.5 =
* Fixed a fatal error on the settings page when the stored connection report contained entries from an older version.
* Promotional notices by keyword: the dismiss button text no longer makes every notice count as an error, and spaces and half-spaces are ignored when matching a keyword. Real error notices always stay visible.
* New connection entries: plugin and theme update checks from api.wordpress.org and the plugin file checksums fetched by security plugins (all can be cached).
* Admin menu list: notification counters are no longer recorded as part of an item's name.

= 2.6.4 =
* File locations are now taken from WordPress functions (uploads folder, mu-plugins folder, site root, plugin folder) instead of constants and fixed names.
* The 404 page template is a separate file (templates/404.html).
* The log folder is now uploads/niva-guard; the previous folder and log file are moved automatically.
* New connection entries for caching plugins.

= 2.6.3 =
* The static 404 page no longer contains a script; the "go back" button was replaced by the plain link to the home page.

= 2.6.2 =
* Translation files are no longer bundled; translations are delivered through translate.wordpress.org.

= 2.6.1 =
* Notice keywords are now passed to the inline script with the JSON_HEX_* flags, so no keyword can close the script tag.

= 2.6.0 =
* Renamed to "NIVA Guard" (folder and text domain "niva-guard"). Settings, log and menu choices are kept automatically; deactivate the old "niva-wp-guard" copy if it is still active.
* The mu-plugin files are now named "niva-guard-*.php"; the old files are removed automatically.
* Plugin Check clean-up: sanitised form input, no raw third-party addresses in the code.

= 2.5.1 =
* The "hide menu items" list now includes menus other plugins add very late.
* Cron card: full crontab line with the schedule, "Copy command only" for the cPanel form, and more command variants (cPanel, CloudLinux, DirectAdmin, Plesk, WP-CLI, wget, curl).
* Intervals up to 6 hours for the server cron job.
* Neutral wording in the circuit breaker description; vip-themes.com is shown as "VIP Theme".
* Packaging: the installable zip no longer contains development files.

= 2.5.0 =
* New: switch off the built-in WordPress cron from the "Server and 404" tab and copy a ready cron job command for cPanel (schedule and PHP path matched to your site).
* New: the cron card shows the last successful (and last failed) cron run, how it was started (server command or web request) and the next scheduled task.
* Fix: admin menu items added very late by other plugins now appear in the "hide menu items" list and can be hidden.

= 2.4.1 =
* The plugin no longer has a shortlink option and does not touch WordPress shortlinks. The Fast 404 file only carries the rule that keeps `?p=ID` links working while Fast 404 is on; the old separate shortlink file is removed automatically.

= 2.4.0 =
* Unique `nivawpg` prefix for all PHP names, options and actions; settings of earlier versions are migrated automatically.
* Nothing is created outside the plugin folder until you ask for it in the settings.
* Files outside the plugin folder are written through the WordPress filesystem API.
* Admin styles and scripts are enqueued instead of printed inline.
* Readme, license header and coding-standard fixes.

= 2.3.1 =
* Fast 404 no longer interferes with redirects (old slugs, guessed URLs, SEO redirect plugins, sitemaps) and always keeps `?p=ID` shortlinks working.

= 2.3.0 =
* New "Server and 404" tab: Heartbeat control and Fast 404.

= 2.2.1 =
* "Relevant to this site" / "All connections" sub-tabs.

= 2.1.0 =
* Nine languages and full right-to-left / left-to-right support.

= 2.0.0 =
* Renamed from NIVA HTTP Guard. Settings are migrated automatically.

== Upgrade Notice ==

= 2.7.1 =
Keeps your settings safe with an object cache and when the plugin is deleted and installed again. Use the update button; do not delete the old version first.

= 2.7.0 =
Shows how much waiting you have saved and who waited, adds a time limit per server and blocks on trial, and warns you when the scheduled tasks stop. Your settings and your report are kept; nothing new is blocked or limited by itself.

= 2.6.6 =
Fixes Fast 404 on multisite and where WordPress is in its own folder, keeps payment and SMS services out of the circuit breaker, hides keys in the log and brings a new settings page. Your settings are kept.

= 2.6.5 =
Fixes a settings page error on sites that kept data from an older version, and makes the keyword filter for promotional notices work.

= 2.6.4 =
The log folder is renamed to niva-guard; your log and settings are kept. If you use the early loader or Fast 404, they are refreshed automatically.

= 2.6.3 =
The generated 404.html is simplified (no script). Use "Regenerate 404.html" to refresh an existing file.

= 2.6.2 =
The interface is shown in English until a translation for your language is available on translate.wordpress.org. Settings are kept.

= 2.6.1 =
Security hardening of the notice keyword filter. Settings are kept.

= 2.6.0 =
The plugin folder is now niva-guard. Deactivate the old niva-wp-guard copy first; your settings are shared.

= 2.5.1 =
Small fixes and a more complete cron card. Settings are kept.

= 2.4.1 =
Internal names changed to a unique prefix. Your settings are migrated automatically; deactivate any old "NIVA HTTP Guard" copy first.
