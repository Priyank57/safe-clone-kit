=== Safe Clone Kit ===
Contributors: priyank57
Tags: staging, anonymize, gdpr, woocommerce, development
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Copy a live site to staging or your laptop without emailing customers, charging cards, firing webhooks or exposing personal data.

== Description ==

A copy of a live site carries real customers, real orders and live API keys. One page load on that copy can email customers, renew subscriptions, push orders to a CRM or call a payment API. Safe Clone Kit makes the copy safe in one plugin.

It works out on its own that a site is a copy, and on a copy it:

* **Stops email.** Mail is dropped and logged, or redirected to one test inbox. Mail to domains you allow (your own team) is delivered with a [CLONE] subject prefix. A PHPMailer backstop catches mail that skips the normal filters.
* **Pauses scheduled jobs.** WP-Cron runs nothing and the Action Scheduler queue (used by WooCommerce and many other plugins) is stopped. Nothing is deleted, so jobs resume if the site goes live.
* **Blocks outbound calls.** Requests through the WordPress HTTP API to hosts that are not on your allow list are refused. Requests back to the live site are always refused. Redirects follow the same rules.
* **Switches off online payments.** Only offline WooCommerce gateways (bank transfer, cheque, cash on delivery) are offered at checkout, unless you allow others. WooCommerce Subscriptions is told it is on a duplicate site.
* **Stops WooCommerce webhooks.**
* **Keeps search engines out** with a noindex tag and X-Robots-Tag header.
* **Shows a red CLONE MODE badge** in the admin bar so nobody confuses the copy with the live site.

It also gives you tools to clean the copy:

* **Anonymiser.** Replaces personal data with obviously fake values: user accounts, user meta, comments, WooCommerce orders (HPOS and post storage), addresses, order notes, refund reasons, the analytics customer table, shop sessions, download permissions and download logs. It also empties this plugin's own mail log. Add your own user meta keys, order meta keys and table columns. Keep chosen users real, together with their orders, so you can reproduce one customer's problem. Administrators are kept by default.
* **Secrets scanner.** Finds options that look like API keys, tokens or passwords, plus WooCommerce saved payment tokens and webhook secrets. It blanks only those entries, leaving the rest of each plugin's settings alone. Saved cards stay listed on the copy but can no longer be charged from it.
* **WP-CLI commands** for scripted refreshes.

= How copies are detected =

When you activate the plugin on the live site it records the live address as a one-way hash. A database search and replace cannot rewrite a hash, so a copy at any other address sees the mismatch and turns clone mode on before anything else runs. Clone mode also turns on when WP_ENVIRONMENT_TYPE is local, development or staging, or when you mark a site as a copy.

Install the optional must-use loader (one click on the Status tab) and the guards keep running even if someone deactivates the plugin on the copy.

= What it cannot stop =

* Plugins that talk to services with their own SDK or raw cURL instead of the WordPress HTTP API. Use the Secrets tab to blank their API keys, or swap in sandbox keys.
* Server cron jobs and commands such as "wp cron event run".
* Webhook subscriptions configured on the other service's side.

The Status tab lists these so you can check them.

The anonymiser does not read free text, so personal details typed into comments or reviews stay. Data stored by other plugins needs your own rules.

= Privacy =

Safe Clone Kit sends no data anywhere and has no tracking. Anonymising helps you meet data protection rules such as UK GDPR when you work on copies, but it does not guarantee compliance on its own. Check your own obligations and any agreements with your clients.

== Installation ==

1. Install and activate the plugin on the **live** site. It records the live address.
2. Go to Tools > Safe Clone Kit > Settings, add your team's email domain and any sandbox API hosts, and save. Copies inherit these settings.
3. Optional: click Install loader on the Status tab.
4. Copy the site as usual. On the copy, confirm the Status tab says Clone mode is ON.
5. Before sharing the copy, use the Anonymise and Secrets tabs, or the WP-CLI commands below.

= Typical local refresh with WP-CLI =

`wp db import live.sql`
`wp search-replace https://www.example.com https://example.local --all-tables --precise --skip-columns=guid`
`wp safe-clone status`
`wp safe-clone anonymize --keep=123 --yes`
`wp safe-clone scan-secrets --clear --yes`

If you run commands before the search and replace, set WP_ENVIRONMENT_TYPE to local in wp-config.php or run `wp safe-clone mark-copy` first.

== Frequently Asked Questions ==

= Will it ever block things on my live site? =

Only if the live site's address changes, for example a move to a new domain. Clone mode then turns on as a precaution and a notice appears in the admin. Click "This is the live site" on the Status tab to record the new address. Changing between http and https, or adding or removing www, does not count as a new address.

= How do I switch everything off in an emergency? =

Add `define( 'SAFE_CLONE_KIT_DISABLE', true );` to wp-config.php. To force a mode, use `define( 'SAFE_CLONE_KIT_MODE', 'clone' );` or `define( 'SAFE_CLONE_KIT_MODE', 'production' );`.

= Can I still test emails on the copy? =

Yes. Either redirect all mail to one test inbox, or add your team's domain to the allowed domains. With a local tool such as Mailpit you can also leave mail blocked and read the log on the Logs tab.

= Can the anonymiser run on the live site? =

No. It refuses unless clone mode is on, and it refuses when WP_ENVIRONMENT_TYPE is explicitly production.

= Does it support multisite? =

The guards work on multisite. The anonymiser does not support multisite yet.

= How do I anonymise data from another plugin? =

On the Settings tab add user meta keys (for example `date_of_birth:date`), order meta keys, or table columns (for example `gf_entry.ip:ip`). Developers can also use the `safe_clone_kit_usermeta_rules` and `safe_clone_kit_ordermeta_rules` filters and the `safe_clone_kit_after_anonymize` action.

== Screenshots ==

1. Status tab showing clone mode and each protection.
2. Settings tab.
3. Anonymise tab.

== Changelog ==

= 1.0.0 =
* First release.

== Upgrade Notice ==

= 1.0.0 =
First release.
