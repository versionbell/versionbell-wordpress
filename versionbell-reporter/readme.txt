=== VersionBell Reporter ===
Tags: security, vulnerabilities, inventory, monitoring, multisite
Requires at least: 5.8
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 0.4.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

VersionBell writes to you when WordPress, a plugin or a theme of this site has a known vulnerability, and says which version fixes it.

== Description ==

VersionBell watches the software you run and tells you when a vulnerability affects the version you have: how urgent it is, and which version fixes it. This plugin tells VersionBell what your site is made with. You need an account at https://versionbell.com; the free one is enough for one site.

Once a day, and a few minutes after you install, update, activate, deactivate or delete a plugin or a theme, or update WordPress, the plugin sends the site's software inventory to VersionBell:

* the WordPress version;
* every installed plugin, with its version, active or not (the code of an inactive plugin is still on the server and can still be attacked), and the must-use plugins;
* every installed theme, with its version, active or not, and whether it has a folder whose name begins with "page-" (one flaw of WordPress needs it);
* the PHP version and the database server's product and version (MySQL or MariaDB).

It never sends content, users, comments, orders, settings, options, file contents or URLs other than the site's home address. The exact data that will be sent is shown on the settings page. The plugin updates nothing by itself: it tells you, and you decide.

On a multisite network the plugin reports once for the whole network, under the main site's address; a plugin or theme counts as active when any site uses it.

The plugin works as a regular plugin or as a must-use plugin (the whole plugin is one PHP file), and its settings can be locked in wp-config.php.

== Installation ==

1. Upload the plugin zip under Plugins > Add Plugin > Upload Plugin, and activate it (on a multisite network: Network Activate).
2. In WordPress, open Settings > VersionBell (Network Admin > Settings on a multisite network) and press Connect.
3. Sign in to VersionBell and press Allow. You come back to the settings page, and the first list is sent at once. Afterwards the plugin reports by itself.

With a key of your own: in VersionBell, open API & MCP and make a key for "Sending inventories". Copy it: it is shown only once. On the settings page open "I have a key", enter it and save, then press Send now to check the connection. The service URL is already https://versionbell.com: change it only to connect to another VersionBell instance.

Instead of the settings page you can define the two values in wp-config.php, which locks the fields:

`define( 'VERSIONBELL_URL', 'https://versionbell.com' );`
`define( 'VERSIONBELL_API_KEY', 'vb_...' );`

To install it as a must-use plugin, copy versionbell-reporter.php (only that file) into wp-content/mu-plugins.

== Frequently Asked Questions ==

= What exactly is sent? =

A JSON document with the site's address, and for each component its name, version, type and a few tags (for example "inactive"). On the settings page, "Show the data of the next report" displays it exactly as it will be sent.

= What is never sent? =

No content, no users or e-mail addresses, no comments, no orders, no options or settings, no file contents, no URLs of pages or media, no IP addresses of visitors.

= How often does it report? =

Once a day at a random time, and about five minutes after a change. Several changes in a row give a single report. The schedule uses WP-Cron: on a site with very few visits, or with DISABLE_WP_CRON set, reports run only when WP-Cron runs.

= No report arrives. What can I do? =

Open Settings > VersionBell: it shows the last report, the last error in plain words and when it reports next, and Send now tries at once. Two things explain most cases:

* WordPress does its daily work when somebody visits the site. With very few visits, or with DISABLE_WP_CRON set, let the server run `wp cron event run --due-now` every 15 minutes.
* Some hosts block connections from a site to other addresses. Ask yours to allow versionbell.com.

= What happens when the service is unreachable? =

The report is tried again after 15 minutes, then after an hour, then every 6 hours. When the service asks to slow down (HTTP 429), the plugin waits as long as it is told. After three failed reports in a row administrators see a notice in the dashboard, which they can dismiss.

= Where is the API key stored? =

In the database, encrypted with a key derived from the site's secret keys (the salts in wp-config.php), and it is never shown again on the settings page: only its last four characters. If the salts change, enter the key again. On a site whose wp-config.php has no salts, WordPress keeps them in the database as well, and a copy of the database is then enough to read the key: define the key in wp-config.php there. A key defined in wp-config.php is never stored in the database.

= How do I stop reports on a staging copy? =

Define VERSIONBELL_API_KEY as an empty string in the staging site's wp-config.php, or deactivate the plugin there.

= How do I remove it? =

Deactivate the plugin and delete it under Plugins. Everything it stored goes with it: its settings, its key and its daily task. If you wrote VERSIONBELL_URL and VERSIONBELL_API_KEY in wp-config.php, delete those two lines too. Then open the page of the site in VersionBell and press Edit, then Delete.

A must-use copy has no Delete button: delete the file from wp-content/mu-plugins, then install the regular plugin once and delete it from the Plugins screen, which removes what is left.

== Screenshots ==

1. The settings page, once the site is connected: the last report, the next one, and the exact data it sends.
2. The page of the site in VersionBell: what to update first, and to which version.

== External services ==

This plugin exists to send data to an external service: VersionBell, at https://versionbell.com, or at the address of another VersionBell instance entered on its settings page (or in the VERSIONBELL_URL constant). No inventory is sent until the site is connected or an API key is entered.

What is sent and when: the software inventory described above (WordPress, plugin and theme names and versions, whether a theme has a "page-" folder, PHP and database versions, the site's home address), once a day, a few minutes after plugins, themes or WordPress change, and when an administrator presses Send now. The request carries the API key in its Authorization header.

When an administrator presses Connect, the browser opens VersionBell with the site's home address and the address of the plugin's settings page. After Allow, the site exchanges the one-time code it was given for its API key, and sends its home address with it.

At https://versionbell.com, VersionBell's terms of service (https://versionbell.com/terms) and privacy policy (https://versionbell.com/privacy) apply. Another instance is provided by its own operator, under its own terms.

== Changelog ==

= 0.4.0 =
* A button "Connect" on the settings page: sign in to VersionBell, press Allow, and the site has its key and sends the first list. Nobody copies a key any more; a key typed by hand still works, under "I have a key".
* The settings page shows the name of the system that the site is connected as.

= 0.3.1 =
* When the service refuses the API key, the settings page says why in the service's own words: for example, a key that belongs to another site.
* A theme with a folder whose name begins with "page-" is marked: only a site whose theme has one can be attacked through CVE-2026-87902, so an outdated WordPress there comes first. The folder's name is not sent.

= 0.3.0 =
* First public version.
