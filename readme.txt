=== Hera Site Monitor ===
Contributors: herapress
Tags: uptime, error log, site health, broken layout, monitoring
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 7.4
WC requires at least: 8.0
WC tested up to: 11.4.1
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Find what is behind a critical error, a broken page or a problem that starts after an update, explained in plain words.

== Description ==

When your site shows "There has been a critical error on this website", a page loses its design or something breaks right after an update, Hera Site Monitor tells you in plain words what went wrong, which plugin or theme it came from when the error shows it, whether it started right after a change, and what to do. It watches for the problems visitors notice before you do, and counts how often each one happens.

**What it does**

* Records PHP fatal errors on every kind of request, including those on public pages, which WordPress itself does not email you about.
* Names the plugin or theme behind an error when its file shows it, or when the error is raised inside WordPress's own code by a plugin whose code is among the calls that led to it. When PHP stops a request for running out of memory or time, which leaves no trace of the code at fault, it says where PHP stopped instead of naming a culprit.
* Checks your home page and up to nine more pages every hour, picked from suggestions of one page of each kind or by searching your content. The site requests each page as a logged-out visitor, then the page's own stylesheets and scripts, and looks for error pages, blank pages, redirect loops, missing or refused stylesheets and scripts, PHP messages shown to visitors, insecure files on https pages, and pages that lost their design or most of their content.
* Says "Could not check" instead of reporting a broken page when a host, firewall or password stops the site from loading its own page, when the page sends the check on to another address, or when a maintenance or coming soon mode it recognises answers instead.
* Notes every update, installation, activation, theme switch and PHP version change, checks the pages again shortly after an update, and tells you when a problem started right after a change, for example "Started 4 minutes after: Plugin Example updated from 1.2 to 1.3".
* For WooCommerce stores: reports a spike of failed orders, which can mean that a payment method stopped working, or card testing: someone trying stolen card numbers on your checkout. It also reports hours without any order when those hours are usually busy, and checks that the cart page still shows the cart. It reads orders and never places one. Works with High-Performance Order Storage.
* Adds three checks to Tools > Site Health: PHP errors, page checks and failed emails. When WordPress fails to send an email, the error is recorded, never the recipient or content.
* A Site Monitor screen in wp-admin that opens with one status word and one sentence ("Critical problem: /contact/ looks broken. Started 2 minutes after ..."), then shows a tile for each thing it watches with this week's figures, and each problem with what to do and, when it started right after a change, that change.
* A Page checks screen with the last 24 results, status code and load times of each checked page, and a Changes screen that puts each problem under the change in the hour before it.
* Repeats of the same problem are counted on one record instead of filling the list.
* "Mark as fixed" for each problem; a problem that happens again comes back as "Back again". "Ignore until it gets worse" hides a problem until it has happened as many times again, and at least 10 more times.
* The number of critical open problems seen in the last 7 days on the Site Monitor menu item.
* Old problems are removed automatically 30 days after they were last seen.
* Optional: connect the site to a free HeraPress account to keep its problems in your HeraPress dashboard and get an alert by email, and by Telegram once you link a chat, when a fatal error happens or a page breaks. HeraPress also checks from outside whether the site is up, alerts you when it goes down, and takes daily screenshots of its home page, and the Site Monitor screen shows what it saw. HeraPress alerts you at once when a screenshot shows a broken page, and lists other page changes for your review in one daily summary, unless you choose to get each one at once. Nothing is sent until you click Connect. HeraPress has a free plan, and paid plans that keep a longer history.

Everything the plugin records is stored in your own database. It loads no remote script, font or stylesheet, and the page checks only ask your own site for its own pages.

**Documentation**

The user guide is at [herapress.com/docs](https://herapress.com/docs/category/site-monitor/).

**Credits**

The QR code for linking Telegram is drawn by QR Code Generator for JavaScript, copyright Kazuhiko Arase, under the MIT license (`admin/js/vendor/qrcode-generator/LICENSE`). QR Code is a registered trademark of DENSO WAVE INCORPORATED.

== Installation ==

1. Upload the `hera-site-monitor` folder to `/wp-content/plugins/`, or upload the zip via Plugins > Add Plugin > Upload Plugin.
2. Activate the plugin through the "Plugins" screen.
3. Open "Site Monitor" in the admin menu, or click "Open Site Monitor" on the plugin's row of the Plugins screen.

== Frequently Asked Questions ==

= Who can see the Site Monitor screen? =

Users who can manage options: administrators, and on a multisite network each site's administrators. Shop managers, editors and other roles see no menu item, screen or count, and cannot use its buttons. The three checks in Tools > Site Health show to whoever can open that screen: administrators, and on a multisite network only network administrators. Alerts from HeraPress go to your HeraPress account's email address and to the Telegram chats linked to the site, not to WordPress users. To let a shop manager hear about failed orders, link a Telegram group that you and they are in, which counts as one chat.

= Why does a page say "Could not check"? =

Most often your host, a firewall, a security plugin, a password or Cloudflare's browser check stopped the site from loading its own page; allowing the site to request its own pages fixes it. A page also says so when it sends the check on to another address, such as a WooCommerce checkout with an empty cart, when it answers with a status the check cannot read, such as 406, and when a maintenance or coming soon mode the plugin recognises answers instead. Each page says why, and nothing is reported as broken in these cases.

= Will it email me when something breaks? =

Not on its own. Without a HeraPress account the plugin shows what it finds on its Site Monitor screen, as a count on its menu item and in Tools > Site Health. Connect the site to a free HeraPress account to get alerts by email, and on Telegram once you link a chat. HeraPress also sends three emails of its own, by email only: "Site offline" when it has not heard from the plugin for 6 hours, for example while the plugin is deactivated, "Site back online" when it hears from it again, and "Problem on" the site about a fatal error, a broken page or a burst of failed orders while its monitoring servers are not reading what the plugin reports.

= When do the page checks run? =

Every hour, through WordPress's scheduled tasks (WP-Cron), which run when someone visits the site. Where WP-Cron is switched off, a task on the server has to run them. When WP-Cron does not run them, the Site Monitor screen says so, and Site Health says the checks have not started or are late.

= Does it check the checkout and pages that need a login? =

No. Pages are checked as a logged-out visitor with an empty cart, so the checkout, account pages and members-only pages are not checked the way a customer or a member sees them. Such a page says "Could not check" when it sends visitors to a login page, asks for WordPress's page password or refuses them, and is otherwise checked as what a logged-out visitor sees. PHP errors are still recorded on every page, the checkout included.

= Does it work on multisite? =

Yes, site by site: each site has its own Site Monitor screen, problems and settings, and connects to HeraPress on its own. "Catch errors earlier" can be turned on only by a network administrator.

= Does it record PHP warnings, notices and deprecation messages? =

No. It records fatal errors, which stop the page, scheduled task or background request they happen on. Warnings, notices and deprecation messages do not stop anything, and WordPress can write them to its own debug log (WP_DEBUG_LOG). When one is printed into a checked page, where visitors see it, the page checks report it.

= Does the plugin write files outside its own folder? =

Only if an administrator who can install plugins ticks "Catch errors earlier" under Site Monitor > Settings, and never on a site that does not allow file changes (DISALLOW_FILE_MODS). It then copies one file, hera-site-monitor-early.php, into the must-use plugins folder (wp-content/mu-plugins on most sites), creating that folder if the site has none, so fatal errors raised while other plugins load are recorded too. The file loads no other file: it keeps such an error in the database, and the plugin records it the next time it loads. The file is removed when you untick the box, deactivate the plugin or delete it, and the folder with it if the plugin created it and nothing else is in it; on a multisite network, when the plugin is deactivated for the whole network or deleted. Activating the plugin again while the box is still ticked copies the file back; on a multisite network, once a network administrator opens the dashboard of a site where the box is ticked.

= Does the plugin send anything to HeraPress? =

Only after an administrator clicks "Connect to HeraPress", and only what the External services section lists. Without Connect the plugin works fully on its own.

= What does connecting cost? =

Nothing, for up to 3 live sites per HeraPress account. Local and staging sites, such as example.local or staging.example.com, don't count.

= What happens to my data when I delete the plugin? =

Deleting the plugin from the Plugins screen removes its table, its settings, its scheduled tasks and, if you turned it on, the early catcher file. A connected site also tells HeraPress it leaves. Deactivating it keeps the table, the settings and the connection. While it is deactivated, a connected site sends HeraPress nothing, so HeraPress emails you that the site is offline after 6 hours, and ends the connection after 30 days.

== External services ==

Hera Site Monitor can connect your site to HeraPress, the service of the plugin's author at herapress.com, which keeps the site's problems in your HeraPress dashboard, checks from outside whether the site is up, takes screenshots of its home page and alerts you by email and Telegram. The plugin works without it, and nothing leaves your site until an administrator clicks "Connect to HeraPress" on the Site Monitor screen. From then on, every request the site sends to api.herapress.com names the plugin's and WordPress's version numbers in its User-Agent header, besides what is listed here:

* Clicking Connect opens app.herapress.com in your browser with your site's address, the address of your site that HeraPress sends your browser back to, which carries a WordPress security code, the plugin's name, and the plugin's and WordPress's version numbers. There you sign in to HeraPress or create a free account and approve the connection. HeraPress then sends your browser back to your site with a one-time code.
* Your site sends that code to api.herapress.com to finish the connection, with the plugin's and WordPress's version numbers and the web server software as your server reports it (up to 64 characters, such as "Apache/2.4.62"). HeraPress answers with the connection's own key, which replaces the code; the site keeps it in its database and sends it with every later request.
* Every 15 minutes while connected, the site sends api.herapress.com its PHP, WordPress and plugin versions and reads the state of its connection.
* For 30 minutes after an administrator opens a Site Monitor screen, the site also reads the state of its connection from api.herapress.com, at most every 30 seconds, so a disconnect in the HeraPress dashboard shows within a minute. While HeraPress does not answer, the screen asks less often.
* Every 15 minutes, and while a Site Monitor screen is open and the last copy is more than 5 minutes old (30 seconds while new screenshots it asked for are on their way or a Telegram code waits to be used), the site reads from api.herapress.com what HeraPress saw of it from outside: whether it is up, its uptime and outages over the days the site's plan keeps, its latest screenshots with their results, how many alerts were sent and how many could not be delivered, and how many test alerts are left today. Nothing about your visitors is in it.
* Once HeraPress has screenshots of your site, the Site Monitor screen shows them, as a copy of each whole page or of its first screen, and "Open full size" opens the full-size picture, which a high-resolution screen also loads for the desktop screenshot. Your browser loads them from HeraPress's image storage at Hetzner Online (your-objectstorage.com) through short-lived links, so Hetzner sees your browser's IP address, as any web server does. Hetzner Online's [Terms and Conditions](https://www.hetzner.com/legal/terms-and-conditions/) and [Privacy Policy](https://www.hetzner.com/legal/privacy-policy/) apply to that storage.
* When an administrator clicks "Take new screenshots" on the Site Monitor screen, the site asks api.herapress.com to capture its home page from outside now. The request carries nothing but the connection, and HeraPress limits how often it can be made.
* When an administrator clicks "Send a test alert" on the Site Monitor screen, the site asks api.herapress.com to send one test alert to every email address and Telegram chat the site's alerts go to. The request carries nothing but the connection, and HeraPress limits how often it can be made.
* When an administrator clicks "Connect Telegram", the site asks api.herapress.com for a one-time code that links a Telegram chat to the site's alerts, and shows it only in that administrator's browser, with a QR code drawn there. Scanning the code or opening its link takes the administrator to Telegram (t.me), where HeraPress's bot asks them to confirm. The plugin itself never contacts Telegram. Telegram's [Terms of Service](https://telegram.org/tos) and [Privacy Policy](https://telegram.org/privacy) apply to the chat.
* With those requests, or at once after a fatal error, the site sends api.herapress.com summaries of PHP errors (the message with email addresses, IP addresses and the query part of web addresses replaced, the file relative to the WordPress folder, the line, the plugin, theme or must-use plugin the error is attributed to, if any, how many times it happened and the kind of request), plugin installations and the updates of plugins, themes and WordPress with their version numbers, the other changes (plugins activated, deactivated or deleted, a theme switch, a PHP version change), the results of the checks of your own pages (the page's path, the result, the HTTP status and the kinds of problems found), whether a maintenance or coming soon mode is on, with the plugin that turned it on, or WordPress while it installs updates, and, as counts only, a spike of failed WooCommerce orders, hours without any order and emails WordPress could not send. The first send, about a minute after Connect, also includes these records from up to 6 days before Connect. A problem HeraPress already knows goes again at most once an hour, with how many times it happened since. A PHP error or a page problem that an administrator chose to ignore goes marked as ignored, so HeraPress lists it as ignored and sends no alert for it, and clicking "Ignore until it gets worse" or "Stop ignoring" is sent within a minute.
* Clicking Disconnect, or deleting the plugin while connected, tells api.herapress.com that the site leaves. A copy of the site on another address, such as a staging or local copy, keeps the connection of the site it was copied from: it sends HeraPress nothing at all, and its Disconnect or deletion forgets the connection on the copy only.

Before it stores the text of a problem, the plugin replaces email addresses and IP addresses in it with [email] and [ip], and in a PHP error message the query part of a web address with ?[query]; any other text an error message quotes is kept and sent as it is. The plugin sends no orders, no customer records and no content of your pages. HeraPress keeps the events the plugin sends, the results of its checks from outside and its screenshots for as long as the site's plan keeps history: 7 days on the free plan, longer on a paid plan, and 30 more days after a paid plan ends. The approved look of each page stays while it is the approved one. HeraPress's monitoring servers keep their own records of the checks and of the alerts they sent, which include the addresses alerts went to, for 90 days, and delete them as soon as a site disconnects; their daily backups, which still hold them, are deleted after 14 days. When a site disconnects, HeraPress keeps each page's approved look and the latest screenshot on each device for 30 days, in case the same HeraPress account connects it again, and deletes its other screenshots at once. After 30 days it deletes the rest, or sooner if you delete them from the site's page in your HeraPress dashboard. HeraPress's [Terms of Service](https://herapress.com/terms/), [Privacy Policy](https://herapress.com/privacy-policy/) and [Data Processing Agreement](https://herapress.com/dpa/) apply, and the companies that process this data for HeraPress are listed on its [Sub-processors](https://herapress.com/sub-processors/) page.

== Screenshots ==

1. The Site Monitor screen: the status Critical problem with a sentence that names the plugin update a broken contact page started after, a tile for each thing watched with a way to its screen, the open problems marked Critical, Worth a look or For information with the change they started after, and the HeraPress card.
2. Site Monitor > Page checks: every page on the list with its result, status code, last 24 checks told apart by colour and shape, load times and what was found, a page that could not be checked included.
3. Site Monitor > Changes: every update, installation, activation and theme switch on record, with the problems that started within the hour after each.
4. Site Monitor > Settings: the pages to check, chosen from suggestions of one page of each kind or by searching, the Catch errors earlier option and the HeraPress connection, not connected.
5. Tools > Site Health, where the plugin's checks, marked Site Monitor, report a PHP fatal error and a broken page among the critical issues.
6. The HeraPress card on the Site Monitor screen: what a check from outside adds, uptime every 5 minutes, daily screenshots and alerts by email, with an example from a demo site, and the button that connects the site to a free HeraPress account. Nothing is sent until you connect.

== Changelog ==

= 1.0.0 =
* First version.
