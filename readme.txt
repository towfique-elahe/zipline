=== Zipline ===
Contributors: towfiqueelaheofficial
Tags: migration, move site, sqlite, clone, backup
Requires at least: 6.4
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Move your WordPress site to any host, fast and smooth, in just a few clicks.

== Description ==

Zipline moves a whole WordPress site, with its database, files and URLs, from one place to another. It is made for sites built locally with WordPress Studio, which run on SQLite, and moved to live hosts that run MySQL or MariaDB. It works in every direction:

* **Studio to your host:** SQLite to MySQL or MariaDB
* **Your host to Studio:** MySQL or MariaDB to SQLite
* **Host to host:** MySQL to MySQL
* **Studio to Studio:** SQLite to SQLite

Most migration plugins copy the database as it is, so they break when the two sites use different database engines. Zipline writes the database out in a neutral form and rebuilds it for the destination's engine, version and table prefix.

= Two ways to move a site =

* **With a file.** Export the site to a `.zipline` archive, download it, and import it on the other site. Uploads go up in small pieces that resume after a dropped connection, so large archives work on hosts with small upload limits.
* **Directly, site to site.** Create a connection key on the live site, paste it into your Studio site, then push or pull. Your Studio site starts every transfer, so it does not need to be reachable from the internet.

= Safe to use on a live site =

* The import goes into temporary tables while the site keeps running. Only once everything has arrived and been checked does Zipline swap them in, in one step.
* The previous database and every file the import replaced are kept. One click on **Backups & History** puts the site back as it was.
* `wp-config.php` is never moved or overwritten. Constants the source site set there are listed after the import, so you can add the ones you need.
* Studio's SQLite plumbing, caches and other plugins' backup folders stay where they are.
* Zipline's own connection keys and settings never travel in an archive.

= Built for big sites and small hosts =

* Every export, import, push and pull runs in short, resumable steps, so it finishes under a 30-second PHP time limit and survives a closed tab or a server restart.
* Sites of several gigabytes move without raising memory or upload limits.
* For the biggest sites, the same steps run without time limits from WP-CLI: `wp zipline export`, `import`, `push`, `pull`, `rollback` and more.

= Takes care of the details =

* URLs and paths are replaced everywhere, including inside serialized data, JSON (such as Elementor's) and URL-encoded values, without ever unserializing plugin data.
* After a move, Zipline clears transients and regenerates Elementor's CSS. It hands WooCommerce's pending scheduled actions to the new server, and empties common page caches. On a copy of a shop, it warns about webhooks and subscription renewals that could reach the real world.
* Before a move starts, Zipline checks both servers and tells you what could slow it down or stop it: disk space, memory, PHP time limits, blocked outgoing requests, database versions.

= Translations =

Zipline is ready for translation. Every screen, message and log line can be translated on translate.wordpress.org.

== Installation ==

1. Install Zipline on both sites: the one you move from and the one you move to. From the Plugins screen, search for "Zipline", or upload the `zipline` folder to `/wp-content/plugins/`.
2. Activate it. A **Zipline** item appears in the admin menu.

**To move with a file:** on the site you move from, open **Zipline → Export** and download the archive. On the site you move to, open **Zipline → Import**, upload the archive, check what will happen, and confirm.

**To move directly:** on the site that can be reached from the internet (usually the live one), open **Zipline → Connections** and create a connection key. On your Studio site, paste that key under **Connections**, then use **Push & Pull**.

== Frequently Asked Questions ==

= Does Zipline work with WordPress Studio? =

Yes. That is what it was made for. Studio runs WordPress on SQLite; Zipline moves Studio sites to MySQL and MariaDB hosts and back, and between Studio sites.

= Do I need to log in again after an import? =

Yes. The import replaces the users too, so log in with a user name and password from the site you moved from. Zipline keeps the import running while you are logged out, and shows a log-in button when it is done.

= Can I undo an import? =

Yes. Zipline keeps the previous database and every file the import replaced. Open **Backups & History** and roll back the newest import, or run `wp zipline rollback`. A push can be undone from the site that pushed. Backups stay until you delete them, or you can set Zipline to keep only the newest few under **Settings**.

= How big a site can Zipline move? =

Sites of several gigabytes, on ordinary shared hosting. Work happens in short steps that resume, so time and memory limits are not a problem. The archive needs free disk space on both sites, and Zipline checks for it before starting.

= Does my Studio site need to be online for push and pull? =

No. Your Studio site always starts the transfer and talks to the live site, never the other way round.

= Is a direct push or pull secure? =

Every request between the two sites is signed with the connection key, and so is every answer. A request that was changed, replayed or signed with an old key is refused. Over `https`, the data is also encrypted on the way; over plain `http`, Zipline warns you that it could be read. A connection key gives full control over the site that made it, so share it only with yourself, and revoke it under **Connections** when you no longer need it.

= What does Zipline leave behind? =

* `wp-config.php`, which holds each server's database details.
* Studio's SQLite database file and its database integration.
* Caches, and the backup folders of other backup plugins.
* Zipline itself: each site keeps its own copy and settings.

When exporting, you can also leave out media, inactive plugins and themes, spam comments, post revisions and transients. Folders and file patterns can be left out for a single export, or for every export under **Settings**.

= Does it work on multisite? =

Not yet. Zipline 1.0 moves single sites, and it will not activate on a multisite network.

= Where does Zipline keep its files? =

In a private folder named `zipline-` followed by random letters, inside `wp-content` (or `wp-content/uploads` when `wp-content` is not writable). It holds archives, logs and the files replaced by imports. Apache and IIS servers are told to refuse requests for it. On nginx, the random name is what keeps it private, so do not share it. Deleting the plugin deletes this folder and Zipline's database backups.

= Which plugins does Zipline know about? =

* **Elementor:** its CSS is regenerated for the new address.
* **WooCommerce:** pending scheduled actions are handed to the new server, and missing order tables are reported. On a copy of a shop, Zipline warns about webhooks and subscription renewals that could reach the real world.
* **Page caches:** the caches of WP Rocket, W3 Total Cache, WP Super Cache, LiteSpeed Cache, WP Fastest Cache and other common cache plugins are emptied.

Everything else moves as ordinary data.

= Can I use it from the command line? =

Yes. `wp zipline export`, `import`, `push`, `pull`, `undo-push`, `rollback`, `connection`, `archives`, `backups`, `jobs`, `resume` and `cancel`. In WordPress Studio, run them as `studio wp zipline …`. Run `wp help zipline` for details.

== External services ==

Zipline connects to another website only when you ask it to: when you add a connection, push to it, pull from it, or undo a push. That website is one you chose, running Zipline, identified by a connection key you created on it. Zipline sends it signed requests: a handshake with this site's address and versions, and the site's archive when pushing. The other site's own owner and privacy terms apply to what it receives.

Zipline does not contact any other service. It sends no data to its author or to anyone else, has no tracking, and loads no fonts or scripts from other servers.

== Screenshots ==

1. The overview: your site's database engine, size and recent moves, and anything on this server worth knowing about.
2. Exporting a site to an archive, step by step.
3. Checking an archive before importing it: where it comes from, what changes, and how URLs will be replaced.
4. Pulling a live site into WordPress Studio.
5. Connections: create a key on one site and add it on the other.
6. Backups & History: roll back an import, and keep or delete archives.

== Changelog ==

= 1.0.0 =
* First public release.
* Export a site to a `.zipline` archive and import it on another, in any direction between SQLite (WordPress Studio), MySQL and MariaDB.
* Push to and pull from another site directly, with signed requests and connection keys.
* Import into temporary tables and swap them in at once; keep the previous database and replaced files for one-click rollback.
* Serialization-safe URL and path replacement, including JSON and URL-encoded values.
* Resumable uploads, downloads and jobs that work under short PHP time limits.
* Clean-up after a move for Elementor, WooCommerce and page caches.
* Server checks before every move; multisite networks are refused.
* WP-CLI commands for every task.
* Fully translatable.

= 0.1.0 =
* Plugin bootstrap: requirements check, autoloader and private storage folder.

== Upgrade Notice ==

= 1.0.0 =
First public release.

== Credits ==

Zipline is made by [Towfique Elahe](https://towfiqueelahe.com).
