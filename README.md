# VersionBell for WordPress

[![Tests](https://github.com/versionbell/versionbell-wordpress/actions/workflows/test.yml/badge.svg)](https://github.com/versionbell/versionbell-wordpress/actions/workflows/test.yml)

Tells [VersionBell](https://versionbell.com) which WordPress, plugins and themes your site runs, with their versions, once a day. When a vulnerability affects one of them, VersionBell writes to you, and says what to update to.

The plugin only reads. It installs no updates, changes none of your files, and adds nothing to the pages that visitors see. All it keeps in your site is its own settings and a daily task.

<p>
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset="docs/site-dark.png">
    <img src="docs/site-light.png" alt="The page of shop.example.com in VersionBell: WooCommerce from 9.9.0 to 11.4.1, Contact Form 7 from 6.0.5 to 6.2.7, and the WP-CLI command that installs the updates.">
  </picture>
</p>

## Install it

1. Download `versionbell-reporter.zip` from the [latest release](https://github.com/versionbell/versionbell-wordpress/releases/latest). Do not unpack it.
2. In your site, open **Plugins › Add Plugin › Upload Plugin**, choose the file, install it and activate it.
3. Open **Settings › VersionBell**, press **Connect**, and then **Allow** on VersionBell. You sign in there, or open an account, free for one system. You do not have to copy a key.

The first list is sent at once. What it has is shown in VersionBell without an alert; you are alerted to what comes after. From then on the plugin reports once a day, and a few minutes after something was installed, updated or deleted. It needs WordPress 5.8 and PHP 7.4, or newer.

The plugin does not update itself. A new release is installed the same way: WordPress asks whether it takes the place of the old one, and your connection stays. **Watch › Custom › Releases** on this page tells you when there is one.

GitHub builds the zip from the code on this page and signs it. For one that you got from here or from versionbell.com, [its own program](https://cli.github.com) says from which commit it comes:

```sh
gh attestation verify versionbell-reporter.zip --repo versionbell/versionbell-wordpress
```

You can read what would be sent before you connect, on the page of the plugin under **Show the data of the next report**, or with WP-CLI:

```sh
wp eval 'foreach ( VersionBell_Reporter_Inventory::build()["components"] as $c ) { echo "$c[name] $c[version]\n"; }'
```

```text
WordPress 7.2
Akismet Anti-spam: Spam Protection 5.7.2
Classic Editor 1.7.0
Contact Form 7 6.0.5
Redirection 5.5.0
VersionBell Reporter 0.4.0
WooCommerce 9.9.0
Ipsum 1.0
Twenty Twenty-Five 1.6
Twenty Twenty-Four 1.7
Twenty Twenty-Three 1.8
PHP 8.3.38
MariaDB 11.8.10
```

## What is sent

- The address of the start page of your site.
- The name and version of the system that the site is made with.
- The name and version of every plugin and every theme. Those that are switched off are included, because their files are still there.
- The versions of PHP and of the database. The site needs both to run.
- You can read the whole text of the next report on the page of the plugin, under “Show the data of the next report”.
- Whether a theme has a folder whose name begins with `page-`: one flaw of WordPress needs it.

And what never is:

- Posts, pages, comments and orders.
- Names, email addresses and passwords of users.
- The settings of your site.
- Anything about your visitors.

## Many sites

With WP-CLI one command installs the plugin on a site, connects it and sends the first list. You get it on the page [Add](https://versionbell.com/add?start=website) of VersionBell: write how many sites you have, and run the same command in the folder of each one.

The plugin is a single PHP file, so it also works as a must-use plugin: copy `versionbell-reporter.php` into `wp-content/mu-plugins`. Two lines in `wp-config.php` take the place of the settings page, and lock its fields:

```php
define( 'VERSIONBELL_URL', 'https://versionbell.com' );
define( 'VERSIONBELL_API_KEY', 'vb_...' );
```

An empty key in the `wp-config.php` of a test copy keeps that copy from reporting. A network of sites reports once, under the address of its main site.

If a site is on a server of your own, [the collector](https://github.com/versionbell/versionbell-collector) reads the files of all its sites, and none of them needs the plugin.

## When no report arrives

The page of the plugin shows the last report, the last error in plain words, and when it reports next. Two things explain most cases:

- WordPress does its daily work when somebody visits the site. With very few visits, or with `DISABLE_WP_CRON`, let the server run `wp cron event run --due-now` regularly.
- Some hosts block connections from a site to other addresses. Ask yours to allow `versionbell.com`.

There is more in [the guide](https://versionbell.com/guide/website).

## Remove it

Remove the plugin first. Otherwise its next report puts the site on your list again. In the administration of your site open “Plugins”. Deactivate the plugin and delete it. Everything that the plugin stored there goes with it: its settings, its key and its daily task. Did you install it with the command? Then also delete the lines with VERSIONBELL_URL and VERSIONBELL_API_KEY from the file wp-config.php of the site. Then open the page of the site on VersionBell. Press “Edit”, then “Delete”. VersionBell asks “Delete shop.example.com?”. Press “Delete” again. The programs of the site and everything we found about them are deleted too. This cannot be undone.

## Work on it

`bash tests/lint.sh` checks the syntax and runs the unit tests on PHP 7.4 and 8.4. `python3 -I tests/e2e.py` installs WordPress in containers, connects the plugin to a stand-in for VersionBell and goes through every page of it, on a single site and on a network. Both need Docker. `sh tests/wordpress-org.sh` makes the package for the plugin directory of WordPress.

## Licence and security

[GPL-2.0-or-later](LICENSE), as WordPress itself.

If you find a security problem, please [write to us](https://versionbell.com/security#disclosure) and do not open an issue.

VersionBell is a [Dynevia](https://dynevia.com/en/) product.
