=== Zipline ===
Contributors: towfiqueelahe
Tags: migration, backup, clone, sqlite, move site
Requires at least: 6.4
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 0.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Move your WordPress site to any host, fast and smooth, in just a few clicks.

== Description ==

Zipline moves a whole WordPress site (database, files and URLs) from one place to another. It is built for sites made locally with WordPress Studio, which run on SQLite, and moved to live hosts that run MySQL or MariaDB. It works in every direction:

* SQLite to MySQL / MariaDB (Studio to your host)
* MySQL / MariaDB to SQLite (your host to Studio)
* MySQL to MySQL (host to host)
* SQLite to SQLite (Studio to Studio)

Zipline is in early development. The migration features described here are being built and are not available yet.

== Installation ==

1. Upload the `zipline` folder to `/wp-content/plugins/`, or install it from the Plugins screen.
2. Activate Zipline from the Plugins screen.

== Frequently Asked Questions ==

= Where does Zipline keep its files? =

In a private folder named `zipline-` followed by random letters, inside `wp-content` (or inside `wp-content/uploads` if `wp-content` is not writable). Deleting the plugin deletes this folder.

== Changelog ==

= 0.1.0 =
* Plugin bootstrap: requirements check, autoloader and private storage folder.

== Credits ==

Zipline is made by Towfique Elahe — https://towfiqueelahe.com
