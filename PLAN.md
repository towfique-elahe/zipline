# Zipline: plan for a WordPress migration plugin

> **Zipline:** Move your WordPress site to any host, fast and smooth, in just a few clicks.

## Context

You build sites locally in **WordPress Studio**. Studio has no MySQL. It runs WordPress on **SQLite** through the `sqlite-database-integration` plugin (v3.2.0, the "MySQL-on-SQLite" driver). That driver is loaded by `wp-content/db.php` and `wp-content/mu-plugins/sqlite-database-integration/`, and the data lives in `wp-content/database/.ht.sqlite`. Live hosts run **MySQL or MariaDB**. Most migration plugins copy the database as-is or rely on `mysqldump`, so they break when they cross engines.

Zipline moves a full site (database, files and URLs) in all four directions:
**SQLite→MySQL, MySQL→SQLite, MySQL→MySQL and SQLite→SQLite**. It does this with a downloadable archive file and also with a direct push/pull between two sites. It must handle sites of several GB on shared hosts with 30-second PHP timeouts.

The repo is empty (only `README.md`). The test bed is this site, `furnible`: WP 7.2, PHP 8.5, SQLite, with Elementor, Pro Elements and WooCommerce. That gives a realistic, demanding test case.

---

## 0. Plugin identity and author

The same information appears everywhere it is declared, so that WordPress, wordpress.org, Composer and npm all show one author.

**Main plugin file header (`zipline.php`):**

```php
<?php
/**
 * Plugin Name:       Zipline
 * Plugin URI:        https://towfiqueelahe.com/zipline
 * Description:       Move your WordPress site to any host, fast and smooth, in just a few clicks.
 * Version:           0.1.0
 * Requires at least: 6.4
 * Requires PHP:      8.1
 * Author:            Towfique Elahe
 * Author URI:        https://towfiqueelahe.com
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       zipline
 * Domain Path:       /languages
 *
 * @package Zipline
 */
```

**Other places it is declared:**

| File | Field |
|---|---|
| `readme.txt` | `=== Zipline ===`, `Contributors:` (your wordpress.org username, still to be confirmed), `Tags: migration, backup, clone, sqlite, move site`, `Requires at least`, `Tested up to: 7.2`, `Requires PHP: 8.1`, `Stable tag`, `License` |
| `composer.json` | `"name": "towfiqueelahe/zipline"`, `"type": "wordpress-plugin"`, `"authors": [{ "name": "Towfique Elahe", "homepage": "https://towfiqueelahe.com" }]`, `"license": "GPL-2.0-or-later"` |
| `app/package.json` | `"name": "zipline-admin"`, `"private": true`, `"author": "Towfique Elahe (https://towfiqueelahe.com)"`, `"license": "GPL-2.0-or-later"` |
| PHP file docblocks | `@package Zipline` and `@author Towfique Elahe <https://towfiqueelahe.com>` |
| Admin UI footer | "Zipline v{version} · by Towfique Elahe", linking to towfiqueelahe.com |
| `LICENSE` | The full GPL-2.0 text |

- **PHP namespace and prefixes:** the namespace is `Zipline\`. Constants use `ZIPLINE_`, options `zipline_`, the REST namespace `zipline/v1`, and the WP-CLI command `wp zipline`.
- **Minimum versions:**
  - PHP 8.1, which gives enums, readonly properties and `never`, and covers nearly all hosts still in use in 2026.
  - WordPress 6.4.
  - Both are checked at activation, with a clear admin notice if the server is too old.

---

## 1. Core idea: an engine-neutral database layer

**The archive always holds MySQL-dialect SQL, whatever engine the source runs on.**

- **Export always goes through `$wpdb`.** On Studio, `$wpdb` is the MySQL-on-SQLite emulation, which already answers `SHOW TABLES`, `SHOW CREATE TABLE` and `information_schema` in MySQL form. It does this in `wp-content/mu-plugins/sqlite-database-integration/wp-includes/database/sqlite/class-wp-mysql-on-sqlite.php`. The same code therefore exports SQLite and MySQL sites. The `.ht.sqlite` file is never read directly.
- **Import picks a target adapter at runtime:**
  - `MySqlTarget` runs the statements natively. It sets a session `sql_mode` without STRICT, `NO_ZERO_DATE` or `NO_ZERO_IN_DATE`, because SQLite sources often contain `0000-00-00 00:00:00`. It also sets `FOREIGN_KEY_CHECKS=0` and `NAMES utf8mb4`, and sizes its batches to `max_allowed_packet`.
  - `SqliteTarget` sends the same MySQL SQL through `$wpdb`, and the driver translates it. Batches are wrapped in `START TRANSACTION … COMMIT` for speed.
- **`SchemaNormalizer`** rewrites each `CREATE TABLE` so it is safe on the target:
  - It keeps the `AUTO_INCREMENT=` counter, so IDs of deleted rows are not reused. (`DEFINER` only appears on views and triggers, which v1 skips.)
  - It sets `ENGINE=InnoDB` and `ROW_FORMAT=DYNAMIC`.
  - It maps collations by target version. For example, `utf8mb4_0900_ai_ci` becomes `utf8mb4_unicode_520_ci` on MariaDB or MySQL 5.7.
  - It adds `(191)` prefix lengths to indexes that would be too long on old row formats.
  - When the target is SQLite, it removes `FULLTEXT` and `SPATIAL` indexes and logs a warning.
- **Scope:** by default, only base tables with the source `$table_prefix`, plus an opt-in for other tables. Views, triggers and routines are skipped with a warning in v1.
- **Row dump:**
  - Rows are read with keyset pagination on the primary key (`WHERE pk > ? ORDER BY pk LIMIT n`). Tables without a primary key fall back to `LIMIT/OFFSET`.
  - Rows are written as multi-row `INSERT`s, using Zipline's own MySQL-style escaping: `\\ ' \0 \n \r \x1a`, `NULL`, and `X'..'` for binary columns.
- **Prefix rewrite:** table names are rewritten to the destination's `$table_prefix`. The prefix-bearing keys are rewritten too: `{prefix}user_roles` in options, and `{prefix}capabilities`, `{prefix}user_level` and others in usermeta.
- **Verification:** after import, the row count of each table is checked against the counts in the manifest.

## 2. Environment-aware files (Studio and host plumbing never travel)

Only the content folder travels (`wp-content`, plus plugins or uploads folders a site moved elsewhere). WordPress core comes from the destination's own install; the manifest records the source WordPress version so the import can warn about a mismatch.

`Filesystem\Environment` detects files that belong to the environment, not the site, and never exports or overwrites them:

| File / dir | Rule |
|---|---|
| `wp-content/db.php` | Skipped when it is the SQLite drop-in (it contains `SQLITE_DB_DROPIN_VERSION`). On a SQLite destination, the destination's own copy is kept. Other drop-ins, such as object cache, are configurable. |
| `mu-plugins/sqlite-database-integration/`, `mu-plugins/99-studio-loader.php` | Never exported. Always kept on the destination. |
| `wp-content/database/` (`.ht.sqlite`) | Never exported; the data travels as SQL. |
| `wp-config.php` | Never moved. Custom constants are recorded in the manifest and shown as a notice after import. |
| `wp-content/plugins/zipline/` | The destination keeps its own copy. |
| Default excludes | `cache/`, `upgrade/`, Zipline storage, `ai1wm-backups/`, `updraft/`, `.git`, `node_modules`, `.DS_Store`, `debug.log`. The user can add paths. |

## 3. Search-replace (serialization-safe, no `unserialize`)

- `Replace\ReplacePairs` builds pairs from the old and new `home` and `siteurl`. Each pair comes in several variants:
  - http and https, with and without www, and protocol-relative `//host`
  - JSON-escaped (`https:\/\/`, which Elementor's `_elementor_data` needs)
  - URL-encoded
- `ReplacePairs` also adds pairs for the old ABSPATH and uploads path, so that `/Users/…/Studio/furnible/` becomes `/home/…/public_html/`.
- `Replace\SerializedReplacer` is a token walker over PHP serialized strings. It rewrites the contents of `s:N:"…"` and recomputes N. It never calls `unserialize()`, which keeps it safe and stops classes from unknown plugins being broken. It also handles nested and double-serialized values.
- It runs on the temporary tables (section 4), column by column, in resumable batches. GUIDs are left alone by default, with an option to replace them.
- Rules added in 5.5:
  - A match counts only where the old value ends: `https://shop.com` is left alone inside `https://shop.com.au`, and `/var/www/site` inside `/var/www/site2`.
  - Primary key columns are never rewritten.
  - Serialized values with white space around them are still walked, as WordPress trims them before unserializing.

## 4. Safe import: temp prefix and an atomic swap

1. The import runs into a temporary prefix (`zlt_<rand>_`), so the live site keeps working during the import.
2. Search-replace and the row-count checks run on the temporary tables.
3. Zipline's own options and the connection key are copied in from the destination.
4. **Swap:** the live tables become a `zlb_` backup prefix and the temporary tables become live. On MySQL this is one `RENAME TABLE a TO b, c TO d…`. On SQLite, where the driver cannot rename tables, each table is recreated under its new name and its rows copied, all in one transaction. The backup tables are kept until the user removes them, which gives a one-click rollback.
   - **Files too:** before the import writes a file, `FileSnapshot` moves any existing file aside into `backups/<import job>/` and journals every file and folder it adds. The journal entry is written before the change happens.
   - An import that stops before the swap (failure, cancel, or a request killed mid-write) puts the files back in `cleanup()`. After the swap, the snapshot is kept with the `zlb_` tables.
   - **Rollback** is a resumable `rollback` job with three steps: put files back, swap the database back (`EndsRequest`), then clear caches and delete the used backup.
   - Only the newest backup can be rolled back to. The import's done screen offers "Undo this import", authorized by the import's job token. `GET /backups` and `DELETE /backups/{prefix}` list and delete backups, and the CLI offers `wp zipline rollback` and `wp zipline backups`.
5. Swapping replaces the users table and logs the user out. To keep going, the remaining job ticks authenticate with a **job-scoped token** stored in the job file, not with the cookie. Job state lives on disk, not in the database, so it survives the swap.
6. Post-processing:
   - Flush rewrite rules and object cache (including a persistent cache such as Redis, if one is present).
   - Delete transients.
   - Regenerate Elementor CSS by clearing `_elementor_css` meta and `uploads/elementor/css`.
   - Clear WooCommerce transients.
   - Show the message: "log in with the source site's credentials".
   - Done in 5.1 as `Compat\PostProcessors`, run after every import, pull and rollback. A failing one only warns.
     - **Elementor:** clears generated CSS (meta, options, `uploads/elementor/css`) and lets Elementor clear its own cache when it runs. It rewrites the address inside locally stored Google Fonts CSS rather than deleting it, which would need a download.
     - **WooCommerce:** releases Action Scheduler claims left by the old server's runners (in-progress actions are left to Action Scheduler's timeout, so nothing runs twice) and deletes its lock options. It queues a shop permalink flush and warns when HPOS is on but `wc_orders` is missing. On a non-production site it warns about active webhooks and scheduled subscription payments that could reach real services.
     - **Page caches:** calls the purge function or action of WP Rocket, W3TC, WP Super Cache, LiteSpeed, WP Fastest Cache, SiteGround, Cache Enabler, Breeze, Autoptimize, Hummingbird, Nginx Helper and WP Engine when they run. Whether or not they run, it empties their known cache folders in wp-content, because the host's `advanced-cache.php` stays and would serve the old site's pages. It empties only listed folders and never follows links.

## 5. Archive format: `.zipline`

- A custom streaming container that needs no PHP extensions; `ZipArchive` rewrites the whole file on close and is often missing. The layout is:
  - magic header `ZPL1`
  - one entry per file: header (path, size, mtime, mode, crc32, flags) followed by the bytes, gzip-compressed per entry when zlib is available
  - the manifest
  - a footer with the manifest's offset
- It can be appended to and resumed from a stored byte offset, and it is read as a stream on import.
- **`manifest.json`** records:
  - the source URLs and ABSPATH
  - WordPress, PHP and DB engine versions (`sqlite` or `mysql`/`mariadb`)
  - prefix and charset
  - active theme and plugins
  - each table with its row count
  - the file count and total size
  - exclusions, the wp-config constants and checksums
- The database is stored as `database.sql` inside the archive. `Database\SqlStatementReader` reads it as a stream that understands quotes and escapes, and can be resumed by byte offset.
- Optional AES-256-GCM encryption with a password (sodium/openssl) is planned for v1.1.

## 6. Job engine: chunked and resumable

- **One `Job`** per export, import, push or pull. Its state is a JSON file in a protected storage folder: `wp-content/zipline-<random>/` containing `.htaccess` deny, `index.php` and `web.config`.
- **`Runner`** runs steps in time-boxed slices. Each slice stops at about 20s or about 70% of `memory_limit`, whichever comes first, and records a cursor (table plus last primary key, a file-list offset, or a byte offset).
- **The browser drives the job.** The React UI calls `POST /jobs/{id}/tick` in a loop, so there is no dependency on WP-Cron or loopback requests. WP-CLI runs the same steps in a single loop without time limits.
- **A lock file** prevents two jobs from running at once. Jobs can be cancelled and resumed after a page reload.
- **No cancelling once the swap has begun** (5.5, `PointOfNoReturn`). The imported database is live at that point, and cancelling would put the old files back under it. The swap's own record in the database counts too, even if the request died before the job was saved. The job then runs to its end, and a rollback undoes it.
- **Recovery:** each slice is marked in the job file before it runs, so the next tick knows when a request died. A shutdown hook, plus WordPress's fatal-error message filter, records PHP's fatal error to name the cause (out of memory, time limit).
  - A thrown error or a dead request is retried up to 5 times, after 2, 4, 8 and 16 s.
  - Each failure halves the job's pace: shorter slices and smaller row batches, down to 1/16.
  - Errors that retrying cannot fix (`FatalStepException`) fail the job at once.
  - The final error says what stopped PHP and how to get past it.
- **Guards:** memory is checked after every unit of work. PHP's time limit is extended (never lowered) to give the last unit room. `SAVEQUERIES` logs are dropped between slices.
- **Browser:** the browser waits out the retry pause with a countdown and gives up on a tick after 90 s. It says the job may be stuck when another request holds it for 3 minutes without saving.
- **Compatibility checks** (done in 5.2, `Support\Compatibility`). They are shown on the Overview screen, sent to the other site in the handshake (so the wizard, Connections and `wp zipline connection check` show them), and logged at the start of every export, import, push and pull.
  - Errors stop every job: a multisite network, no storage folder, or under 100 MB of free disk. Multisite is checked first, before any other check, in the REST API and the CLI, and activation is refused on a network.
  - Warnings:
    - less free disk than the site
    - no zlib
    - less than 128 MB of memory after WordPress raises it for Zipline
    - a time limit under 15 s that PHP can't extend
    - outgoing requests blocked, or no cURL/OpenSSL for https
    - MySQL < 5.7, MariaDB < 10.3, or SQLite integration < 2.1
- **Export steps:**
  1. preflight (disk, versions, size estimate)
  2. scan files (a resumable SPL iterator that writes the list to a file)
  3. dump the database
  4. archive the files
  5. write the manifest
  6. finalize
- **Import steps:**
  1. receive the archive (chunked upload or push)
  2. validate the manifest and check compatibility (PHP, WP and engine warnings, free disk)
  3. keep what the import replaces (old tables under `zlb_`, replaced files in a snapshot)
  4. extract the files, applying the environment rules
  5. import the database into the temp prefix
  6. search-replace
  7. verify
  8. swap
  9. post-process
  10. clean up and show the report

## 7. Push and pull (direct site-to-site)

A Studio site usually sits behind NAT, so **the local side always starts the transfer**:
- **Push:** the local site exports, uploads the archive in chunks to the server, and tells the server to import.
  - Done in 4.3: job type `push` (`POST /jobs` `{type: push, options: {connection, confirm, …export options, replace_guids, keep_archive}}`). Steps:
    - `connect` runs first, before any exporting. It handshakes and refuses: this site itself, a multisite, no storage, or a site busy with a job.
    - Then the export steps.
    - `upload` sends signed chunks and saves the offset after each. A 409 offset resumes; a 422 resends; a 413 halves the chunk; an expired upload starts over (or is found complete if only the last answer was lost).
    - `remote_import` starts the import there and drives it with remote ticks that end inside this tick's deadline, mirroring its progress. A lost "start" answer is recovered by recognising the other site's import of this archive.
    - `finish_push` deletes the archive on the other site, and locally unless `keep_archive`.
  - Lost contact is waited out inside the step (2, 4, 8… up to 30 s, or Retry-After) for up to 10 minutes before the job fails. Final refusals fail at once, with messages written for this side.
  - On failure or cancel, the half-sent upload is removed there and a running remote import is cancelled. The finished local archive is kept, so it can still be downloaded and imported by hand.
  - Keys carry the `index.php?rest_route=` address, and the client turns `/wp-json/` addresses into it. An import replaces the destination's permalink settings with the source's (a fresh Studio site has plain ones), and `/wp-json/` would stop working halfway through the push.
- **Pull:** the local site tells the server to export, downloads the chunks, and imports them locally.
  - Done in 4.4: job type `pull`, with the same options as push. The export options apply on the other site, and the import options here. Steps:
    - `connect`.
    - `remote_export` starts the export there with this job's export choices and drives it. A lost "start" answer is recovered by recognising a connected site's export begun since this job started.
    - `download` fetches signed chunks into `uploads/pull-<host>-<time>.zipline.part`, cut back to the saved offset on resume. The whole archive must read back before it is renamed, and the copy there is then deleted. It refuses if free disk is under the archive's size, and warns under 3×.
    - Then every import step, then `finish_pull`, which deletes the local archive unless `keep_archive`.
  - Driven with the job token after the swap, like an import. `POST /jobs/{id}/undo` undoes a pull as it does an import.
  - Cancelling cancels the remote export, or deletes the half-downloaded file and the archive there.
- **Connection key:** the destination generates it as `zipline1_` + base64url JSON of its API address, key id, a 32-byte secret and the expiry, shown in a card with a copy button. It can be replaced and revoked, and it can expire after 1 hour, 1 day, 7 days or 30 days.
  - Done in 4.1: `GET/POST/DELETE /connection-key` (administrators). The key is shown only in the answer that creates it. One key at a time, in `zipline_remote_key` (not autoloaded).
  - Exports never include `zipline_remote_key`, `zipline_connections` or `zipline_link_secret`, so an archive carries no secrets. An import keeps the destination's own key, so a connection survives a push.
- **Signing:** each remote request is HMAC-SHA256 signed over the key id, method, REST route, sorted query, timestamp, nonce and body hash, in `X-Zipline-*` headers (hosts often strip `Authorization`). The route rather than the URL path is signed, so `/wp-json/` and `?rest_route=` sign the same.
  - Done in 4.1 (`Remote\Signer`, `Verifier`, `Auth`). Refusals:
    - timestamps more than ±5 minutes off (401, with the server's time)
    - a changed body (400) or a bad signature (401)
    - a replaced, revoked or expired key, each with its own code
    - reused nonces (401); nonces are kept as files per 5-minute window, so they survive the table swap
  - Rate limits: 10 failed attempts lock an address out for 5 minutes (429 with `Retry-After`). Unsigned requests, and any request to a site without a key, are not counted. A key may make 3,000 requests a minute.
  - The answer to a signed request is signed too (over the request's nonce, the status and the body), so the client can trust it over plain HTTP. Answers to signed requests are `no-store`.
- **Remote endpoints** (done in 4.2, `Rest\RemoteController`). Every route needs a signed request, and every answer is signed.
  - `POST /remote/handshake` returns the protocol and Zipline versions, site addresses, WordPress, PHP and database engine versions, table prefix, multisite, free disk, upload and download chunk sizes, PHP limits, the server's clock and any job in progress.
  - Push: `POST /remote/uploads` `{name, size}`, `GET /remote/uploads/{id}` (offset, to resume), and `POST /remote/uploads/{id}?offset=` (one chunk as the raw body, with its SHA-256). Then `DELETE /remote/uploads/{id}` abandons an upload. Chunks are sized under `post_max_size` and memory, as for browser uploads.
  - Pull: `GET /remote/archives/{name}` (size), `GET /remote/archives/{name}/chunk?offset=&length=` (raw bytes, at most 8 MB or an eighth of `memory_limit`, signed like JSON answers), and `DELETE /remote/archives/{name}`. An archive an export is still writing gets 409.
  - Jobs: `POST /remote/jobs` `{type: export|import, options}`, then `GET /remote/jobs/{id}`, `POST …/tick`, `POST …/cancel`, `POST …/undo` and `GET …/log`. These behave as `/jobs` does, with the same answers.
    - Jobs started this way are marked `origin: remote`. The site's administrators see them in their history; the other site sees only those.
    - Job tokens are never returned: the key already authorizes the other site, and over plain HTTP a token could be read on the way.
    - The connection key survives the import's table swap, so the other site keeps ticking after it.
- **Fallback:** if the handshake fails (firewall, Basic Auth or WAF), the UI offers "Download archive instead" to use the file workflow.
- **Security review (done in 5.4).** Rules the code now keeps:
  - The verifier checks the signature before the clock. A clock refusal is signed, and the client only adjusts its clock from a signed one, so no one on the way can get requests signed for later and replay them.
  - The failure lockout per address refuses only requests that fail; correctly signed ones still get in (behind a proxy, every client shares one address).
  - Chunks are capped at 8 MB whatever the other site says, and answers at 16 MB.
  - Exports leave out every `zipline_*` option, including the storage folder's name. Export and pull archive names end in a random part.
  - A rollback keeps the current `zipline_*` options, so a key revoked after an import stays revoked.
  - Imports run only `INSERT … VALUES` with literal rows (`Database\InsertValues`). A table outside the archive's prefix may not take a name with this site's prefix, `zlt_` or `zlb_`.
  - Extraction compares protected paths without case, never replaces a folder with a file, and stops decompressing as soon as an entry is bigger than it says. Manifests are capped at 16 MB.
  - Uninstall drops the `zlb_` backups and leftover `zlt_` tables.
  - Accepted: column definitions in `CREATE TABLE` pass through (they can only affect their own table), and symlinks the site owner made are followed when extracting.

## 8. Internal REST API (for the admin UI)

- Protection: cookie plus `wp_rest` nonce, with `manage_options` required.
- `GET /site` returns the engine, size breakdown and environment.
- `GET /jobs` lists jobs. `POST /jobs` takes `{type, options}` and returns the job with its one-time token; an import needs `options.archive` (a file name in the storage folder, never a path) and `options.confirm: true`.
- `GET /jobs/{id}`, `POST /jobs/{id}/tick`, `POST /jobs/{id}/cancel` and `GET /jobs/{id}/log` also accept the job token in `X-Zipline-Job-Token`, sent without the nonce, so an import keeps running after the swap logs the admin out. The token works for its own job only, is stored hashed, and expires an hour after the job stops. `DELETE /jobs/{id}` (admins only) removes a stopped job's working files.
- Job responses carry `Cache-Control: no-store`; a busy job answers 409 with `Retry-After`. `POST /jobs/{id}/tick?seconds=N` asks for a shorter slice (the admin screen uses 5 s, for livelier progress).
- `POST /uploads` `{name, size}` starts an upload; `POST /uploads/{id}?offset=N` takes one chunk as the raw body (sized under `post_max_size`; the browser halves it on 413); a chunk at the wrong offset gets 409 with the server's offset, so uploads resume, even after a reload. Each chunk carries its SHA-256 in `X-Zipline-Chunk-Sha256` (422 when it doesn't match, and the browser resends; a pure-JS SHA-256 covers plain-HTTP sites without `crypto.subtle`). The first chunk must start with the archive magic (415 otherwise), and the finished file must have a readable footer and manifest (422 otherwise) before it becomes an archive in storage `uploads/`. Chunks aim at ~4 s each, start at 1 MB, at most double, never exceed the server's size or a size a proxy refused, and a chunk stalled for 2 minutes is resent at half size. Abandoned uploads are pruned after two days.
- `GET /archives` lists archives in storage; `GET /archives/{name}` reads one archive's manifest for the import review (source and destination, counts, warnings, address/folder replacements); `GET /archives/{name}/download` streams it, with the REST nonce as `?_wpnonce=`.
  - **Signed links:** `POST /archives/{name}/link?ttl=` returns a link that downloads without logging in, for wget on the new server and later for pull.
    - The signature is HMAC-SHA256 with the `zipline_link_secret` option, over the archive's name, size and modification time plus the expiry.
    - The default lifetime is 1 hour (from 60 s up to 24 h). A link stops working when it expires, when the archive is deleted or replaced, or when every link is revoked by rotating the secret. Anonymous checks never create the secret.
  - **Resumable downloads:** a single `Range` gets 206 or 416, so an interrupted multi-GB download carries on with `curl -C -` or `wget -c`.
  - **Deleting:** `DELETE /archives/{name}` refuses (409) an archive the job in progress reads or writes.
  - **CLI:** `wp zipline archives [list|link|delete|revoke-links]`.
- `GET/POST /connections` and `GET/DELETE /connections/{id}` (done in 4.3). `POST` takes a pasted key, checks it with a handshake and saves it; a key for a site already connected replaces its key. `GET /connections/{id}` handshakes again. Keys are stored in `zipline_connections` (never exported) and never sent back.
- `GET/POST /settings` and `POST /settings/revoke-links`. Settings live in the `zipline_settings` option, which survives import swaps like every `zipline_*` option, and each one takes effect:
  - `slice_seconds` (5–20) caps each tick from the admin screen.
  - `upload_chunk_mb` (0 = automatic) caps upload chunks.
  - `exclude` prefills the export screen and is the default for `wp zipline export`.
  - `keep_jobs_days` (default 30) deletes old finished jobs when jobs are listed.
  - `keep_backups` (0 = all) deletes older import backups after each import.
- GET also reports storage use, free space and the PHP limits.

## 9. WP-CLI

In Studio these run as `studio wp zipline …`. The commands run the same job steps as the admin screen, with no time limit, printing the job's log as it goes. They are the most reliable path for very large sites and drive the integration tests.

- `wp zipline export [<file>] [--skip-media] [--skip-inactive-plugins] [--skip-inactive-themes] [--skip-spam] [--skip-revisions] [--skip-transients] [--exclude-paths=<patterns>]` writes a .zipline archive; `--db-only` writes a .sql dump instead.
- `wp zipline import <file> [--dry-run] [--replace-guids] [--yes]` shows the review (from/to, contents, rewrites, warnings), asks to confirm, then imports. `--dry-run` runs a *check* job: import, rewrite and count in temporary tables, then discard; no files are written. `--db-only` imports a .sql dump.
- `wp zipline jobs`, `resume [<job>]` and `cancel [<job>]` follow up on jobs, including one interrupted by Ctrl+C, a lost SSH session or a closed admin tab.
- `wp zipline rollback [<backup>]` and `backups [--delete=<backup>]` manage the database backups imports keep.
- Push, pull and connection commands arrive in M4.6.

Done in 4.6 for push and pull:
- `wp zipline connection [list|add|check|remove|create-key|revoke-key]`. `add` reads the key from STDIN by default, so it stays out of shell history. `create-key --expires=… --porcelain` prints only the key. Connections can be named by id, name, host or host:port.
- `wp zipline push <connection>` and `wp zipline pull <connection>` take the export flags plus `--replace-guids`, `--keep-archive` and `--yes`. They handshake and show From/To before asking, then run the job with live output.
- `wp zipline undo-push [<job>]` undoes a push; `wp zipline rollback` undoes a pull.
- An interrupted push or pull carries on with `wp zipline resume`.
- When the other site can't be reached as a Zipline site, the error says how to move the site by file instead. A failed push prints where its archive is kept.

## 10. Admin UI: React plus shadcn, preset `b6sUj34d9`

**Stack:**
- Vite, React 19, TypeScript, Tailwind v4 and shadcn/ui.
- Initialise with `npx shadcn@latest init --preset b6sUj34d9`, inside `app/`. The exact preset flag syntax gets checked at scaffold time.
- The build goes to `build/` and is loaded by `Admin\AdminPage` with `wp_localize_script` (REST root, nonce, site info).

**Design system** (from the preset and the screenshots):
- **Style Maia, base/theme/chart color Olive:**
  - background: a warm off-white canvas
  - cards: white, `rounded-2xl`, hairline border, generous padding
  - charts: olive tones, as in the Contribution History, Traffic channels and Sleep Report cards
- **Font:** Geist for headings and body. The woff2 files are bundled locally, with no CDN, so the UI works offline in Studio.
- **Icons:** Lucide.
- **Buttons:** pill-shaped. The primary button is near-black, and secondary and outline buttons are soft gray.
- **Inputs:** filled with muted pill or rounded fields.
- **Labels:** small, muted, uppercase and tracked, such as "RETIREMENT" or "UPCOMING".
- **Badges:** small pills, for example "Pending Setup" with a dot.
- **Menu:** Inverted/Translucent with a Subtle accent. The left nav is a dark rounded panel, like the "Menu" sidebar in the screenshots, with a subtle highlight on the active item.
- **Radius:** the shadcn default.

**Isolation from WP admin:**
- The app mounts in `#zipline-root`.
- Tailwind preflight is scoped under `.zipline`.
- On Zipline's page, the WP admin notices and footer are hidden and the page is styled full-bleed, so it reads as its own app inside wp-admin.

**Translations** (done in 5.3):
- PHP uses `__()` and friends with the `zipline` text domain: screens, REST errors, exception messages, job logs and WP-CLI output.
- The app imports `@wordpress/i18n`, which the build leaves out: the script uses WordPress's `wp-i18n`, and `wp_set_script_translations()` gives it the JSON translations.
- The calls stay readable in `build/zipline-app.js`, with their `translators:` comments (a small Vite plugin turns them into JSDoc comments, which Rolldown keeps), so `wp i18n make-pot` and translate.wordpress.org find every string.
- REST calls send `_locale=user`, so errors come back in the admin's language. Numbers and dates use the language on `<html lang>`.
- `composer i18n` writes `languages/zipline.pot` (build the app first).
- There is no `load_plugin_textdomain()` call (removed in 5.6, as Plugin Check asks). WordPress loads the translations itself from `wp-content/languages/plugins`, where translate.wordpress.org's language packs go.

**Screens** (each one maps to a card pattern in the screenshots):
1. **Overview:** a site card with an engine badge ("SQLite · Studio" or "MySQL 8.0"), a size-breakdown bar chart (Contribution History style), a recent-jobs list (Recent Transactions style), and quick actions: Export, Import, Push and Pull.
2. **Export:** toggle options for excluding media, spam comments, revisions, transients, inactive plugins and themes, and custom paths. Then a live stepper with a progress bar, ETA, cancel, and download at the end.
3. **Import:** a dropzone (File Upload style) with chunked upload progress, then a manifest review:
   - a "SQLite → MySQL" engine diagram with version-compatibility warnings
   - a URL and path replace preview that can be edited
   - a **Danger Zone** confirm card, as in the screenshot's Account Access card
   - the progress stepper, ending with a "Log in again" screen
4. **Connections:** on the destination, generate the key in a copy field (as in the "share invite link" card). On the source, paste the key, test the connection, and show the remote site's info.
5. **Push / Pull:** a wizard: pick the connection, choose options, run, follow progress, done.
   - Done in 4.5:
     - Connections shows this site's key (create with an expiry, shown once with a copy button; replace; revoke), the sites it connects to (check, push, pull, remove), and "Add a site", which checks a pasted key before saving it.
     - Push & Pull has a direction toggle and a site picker, then a live handshake showing both sites (engine, WordPress, free disk, a busy job there), the export choices and a danger-zone confirm. It follows the job and ends with log-in links and "Undo this push/pull".
     - Undoing a push is a job of its own (`undo_push`: connect, then `remote_rollback` drives the other site's rollback).
     - Fallback to files: a connection that can't be reached explains how to export and import instead, and a push that fails after packing offers "Download archive instead" and a signed link.
     - History marks jobs another site started.
6. **Backups & History:**
   - backups with their kept files, roll back (the newest only) and delete
   - archives with download, a signed link and delete
   - a history table of every job, with a link to its log
7. **Settings:** time per request, upload piece size, default exclusions, job and backup retention, storage and PHP facts, and "Revoke all links".
8. **Logs:** pick any job (`#/logs?job=<id>`), filter to warnings or errors, download as text; a running job's log updates live.

## 11. Plugin layout

```
zipline/
  zipline.php            header (section 0), constants, autoloader, activation (creates storage dir)
  uninstall.php          removes options, storage, connections
  readme.txt             wordpress.org readme (author: Towfique Elahe)
  LICENSE                GPL-2.0
  languages/             zipline.pot
  composer.json          dev: phpunit, WPCS, PHPStan; runtime uses a tiny PSR-4 autoloader (no vendor at runtime)
  phpcs.xml.dist         WordPress-Extra + WordPress-Docs, text domain "zipline", prefixes zipline/Zipline
  phpstan.neon.dist      level 6 with szepeviktor/phpstan-wordpress
  .wp-env.json           MariaDB/MySQL test site with this plugin mounted
  .claude/skills/        agent skills installed for this project (section 12)
  .gitignore             vendor/, node_modules/, app/node_modules, *.zipline, .DS_Store
  src/
    Plugin.php
    Admin/AdminPage.php
    Rest/{SiteController,JobsController,UploadsController,ArchivesController,ConnectionsController,RemoteController}.php
    Jobs/{Job,JobStore,Runner,Lock,Cursor}.php
    Jobs/Steps/{Preflight,ScanFiles,DumpDatabase,ArchiveFiles,WriteManifest,ReceiveArchive,Validate,
                BackupDestination,ExtractFiles,ImportDatabase,SearchReplace,Verify,SwapTables,PostProcess,Cleanup}.php
    Archive/{Format,Writer,Reader,Manifest}.php
    Filesystem/{Scanner,Exclusions,Environment}.php
    Database/{EngineDetector,Exporter,Importer,SchemaNormalizer,RowEscaper,SqlStatementReader,PrefixRewriter,TableSwapper}.php
    Database/Target/{TargetInterface,MySqlTarget,SqliteTarget}.php
    Replace/{ReplacePairs,SerializedReplacer,TableReplacer}.php
    Remote/{ConnectionKey,Signer,Client,Verifier}.php
    Cli/Command.php
    Support/{Storage,Logger,Limits,Http}.php
  app/                   React + shadcn source (components/ui, screens, lib/api.ts, hooks/useJob.ts)
  build/                 compiled assets (shipped in the release zip)
  tests/php/             PHPUnit unit + integration, fixtures (serialized/Elementor/Woo samples)
  bin/                   release.sh, docker-compose.yml (MySQL 8.0 / 5.7 / MariaDB 11 matrix)
```

`EngineDetector` checks `SQLITE_DB_DROPIN_VERSION` and `DB_ENGINE`, and otherwise reads `$wpdb->db_server_info()` to tell MySQL from MariaDB and get the version.

## 12. Required skills

### 12a. Agent skills to install (task 0.3)

These skills are installed into the project so that every session loads the same WordPress and shadcn knowledge. Each one is used by the tasks named in section 13.

**WordPress skills** come from the official [WordPress/agent-skills](https://github.com/WordPress/agent-skills) repo:

```bash
npx skills add WordPress/agent-skills --skill \
  wordpress-router wp-project-triage wp-plugin-development wp-rest-api \
  wp-wpcli-and-ops wp-performance wp-phpstan wp-env wp-playground \
  wp-plugin-directory-guidelines
```

**The shadcn skill** comes from the official [shadcn/ui skill](https://ui.shadcn.com/docs/skills):

```bash
npx skills add shadcn/ui
```

| Skill | Source | Used for |
|---|---|---|
| `wordpress-router`, `wp-project-triage` | WordPress | Detecting project type and tooling at the start of each session |
| `wp-plugin-development` | WordPress | Bootstrap, hooks, activation/uninstall, admin page, Settings, security (nonces, capabilities, escaping) |
| `wp-rest-api` | WordPress | The internal and remote REST controllers, schemas, `permission_callback`, the job-token and HMAC auth |
| `wp-wpcli-and-ops` | WordPress | The `wp zipline` commands, and search-replace behaviour that matches `wp search-replace` |
| `wp-performance` | WordPress | Batch sizes, memory and time budgets, keyset pagination, large-table import speed |
| `wp-phpstan` | WordPress | PHPStan setup and keeping the codebase clean at level 6 |
| `wp-env` | WordPress | The MariaDB/MySQL test destination (`.wp-env.json`) |
| `wp-playground` | WordPress | A second SQLite test target (Playground runs on SQLite), for quick SQLite↔SQLite and MySQL→SQLite runs |
| `wp-plugin-directory-guidelines` | WordPress | The release checklist for readme, licensing, no remote assets and prefixing |
| `shadcn` | shadcn/ui | Applying preset `b6sUj34d9`, adding components, theming tokens, Tailwind v4 setup |
| `code-review`, `security-review`, `simplify`, `run` | Built into Claude Code | Reviewing at the end of each milestone, security review of the remote and REST code, and running Studio to check changes |

The skills are third-party code. Read each SKILL.md before installing, especially any that run shell commands.

### 12b. Technical knowledge the work depends on

- **WordPress internals:**
  - `$wpdb`, `dbDelta`, options and usermeta prefixes
  - drop-ins (`db.php`, `object-cache.php`), mu-plugins, rewrite rules, the Settings and REST APIs, WP-CLI
- **Databases:**
  - MySQL and MariaDB DDL, collations and charsets, `sql_mode`, `max_allowed_packet`, `RENAME TABLE`
  - SQLite, and how the MySQL-on-SQLite driver translates queries (`class-wp-mysql-on-sqlite.php`)
- **PHP:**
  - streams, `SplFileObject` and SPL iterators, zlib, `hash_hmac`, sodium and openssl
  - memory and time budgeting, and the PHP serialization format, which the token walker parses
- **Security:**
  - capabilities, nonces, HMAC request signing with replay protection
  - storage that cannot be reached from the web, signed download links, path traversal guards on extract
- **Front end:** React 19, TypeScript, Vite, Tailwind v4, shadcn/ui, Lucide, TanStack Query for polling jobs, and accessible forms and dialogs.
- **Plugin compatibility:**
  - Elementor data (`_elementor_data` JSON, the CSS cache)
  - WooCommerce (HPOS tables, Action Scheduler, sessions)
  - common caching plugins
- **Testing and DevOps:** PHPUnit, PHPStan, PHPCS with WPCS, wp-env, Playground CLI, Docker, and the Studio CLI (`studio wp …`).

## 13. Tasks and commit messages

**How we work:**
- Tasks are done one at a time, in order.
- After **each** task, Claude stops and gives:
  1. a short summary of what changed
  2. the files touched
  3. how the task was verified
  4. a **ready-to-paste commit message**
- You make the commits yourself. Claude does not commit unless you ask.
- Commit messages follow [Conventional Commits](https://www.conventionalcommits.org/): `type(scope): subject`, in the imperative mood with no more than 72 characters. A body of bullets says what changed and why. A `Refs: M<x>.<y>` trailer names the task.
- **Example** of the full format, as delivered after task 1.6:

```
feat(replace): add serialization-safe search-replace with URL/path variants

- Add SerializedReplacer: walks s:N:"…" tokens and recomputes lengths, never unserializes
- Add ReplacePairs: http/https, www, protocol-relative, JSON-escaped and URL-encoded variants
- Add TableReplacer: batched, resumable column-by-column replace on temp tables
- Add PHPUnit fixtures for nested, double-serialized, multibyte and Elementor data

Refs: M1.6
```

### M0 — Scaffold

| # | Task | Skills | Commit subject |
|---|---|---|---|
| 0.1 | `zipline.php` header (section 0), constants, PSR-4 autoloader, `Plugin`, activation checks, storage directory, `uninstall.php`, `readme.txt`, `LICENSE` | wp-plugin-development | `feat(core): bootstrap plugin with header, autoloader and storage dir` |
| 0.2 | `composer.json` (author block), PHPCS + WPCS, PHPStan, PHPUnit, `.gitignore`, `.editorconfig` | wp-phpstan | `chore(tooling): add composer, PHPCS, PHPStan and PHPUnit config` |
| 0.3 | Install the agent skills (section 12a) into `.claude/skills/` | — | `chore(skills): add WordPress and shadcn agent skills` |
| 0.4 | `app/`: Vite, React, TypeScript, Tailwind v4, shadcn `--preset b6sUj34d9`, local Geist fonts, preflight scoped to `.zipline` | shadcn | `feat(ui): scaffold admin app with shadcn preset b6sUj34d9` |
| 0.5 | `Admin\AdminPage` (menu, enqueue, `#zipline-root`, localized data, full-bleed page), app shell with the inverted sidebar, routing, footer credit | wp-plugin-development, shadcn | `feat(admin): add Zipline admin page and app shell` |
| 0.6 | `EngineDetector`, `GET /site`, and the Overview screen (engine badge, size chart, quick actions) | wp-rest-api, shadcn | `feat(site): detect database engine and show site overview` |

### M1 — Database core

| # | Task | Skills | Commit subject |
|---|---|---|---|
| 1.1 | `RowEscaper` and the streaming, resumable `SqlStatementReader`, with tests | wp-performance | `feat(db): add portable row escaper and streaming SQL reader` |
| 1.2 | `SchemaNormalizer` with per-target snapshot tests | — | `feat(db): normalize CREATE TABLE output per target engine` |
| 1.3 | `Exporter`: table discovery, `SHOW CREATE TABLE` via `$wpdb`, keyset pagination | wp-performance | `feat(db): export tables as MySQL-dialect SQL via wpdb` |
| 1.4 | `TargetInterface`, `MySqlTarget`, `SqliteTarget`, and an `Importer` that loads into the temp prefix | — | `feat(db): import SQL into temp prefix on MySQL and SQLite` |
| 1.5 | `PrefixRewriter` for table names and prefixed option/usermeta keys | — | `feat(db): rewrite table prefix and prefixed meta keys` |
| 1.6 | `SerializedReplacer`, `ReplacePairs`, `TableReplacer`, with fixtures | wp-wpcli-and-ops | `feat(replace): add serialization-safe search-replace with URL/path variants` |
| 1.7 | `TableSwapper`: atomic swap, `zlb_` backups, rollback | — | `feat(db): swap imported tables atomically with rollback` |
| 1.8 | `wp zipline export --db-only` and `import --db-only` | wp-wpcli-and-ops | `feat(cli): add db-only export and import commands` |
| 1.9 | Test all four directions with Studio, wp-env and Playground, and fix what breaks | wp-env, wp-playground | `test(db): verify migrations across SQLite and MySQL in all directions` |

### M2 — Files, archive and jobs

| # | Task | Skills | Commit subject |
|---|---|---|---|
| 2.1 | `.zipline` `Format`, `Writer`, `Reader` and `Manifest`, with round-trip and resume tests | — | `feat(archive): add resumable .zipline streaming archive format` |
| 2.2 | `Environment`, `Exclusions` and a resumable `Scanner` | wp-plugin-development | `feat(fs): scan site files with environment-aware exclusions` |
| 2.3 | `Job`, `JobStore`, `Runner`, `Lock`, `Cursor`, `Limits`, `Logger` | wp-performance | `feat(jobs): add time-boxed resumable job runner` |
| 2.4 | Export steps: Preflight, then ScanFiles, DumpDatabase, ArchiveFiles, WriteManifest | — | `feat(export): run full-site export as a resumable job` |
| 2.5 | Import steps: Validate, then ExtractFiles, ImportDatabase, SearchReplace, Verify, SwapTables, PostProcess, Cleanup | — | `feat(import): run full-site import with safe table swap` |
| 2.6 | Jobs REST API and the job-scoped token that keeps ticks working after the swap | wp-rest-api | `feat(rest): add jobs API with job-scoped token auth` |
| 2.7 | Export screen: options and the live progress stepper | shadcn | `feat(ui): add export screen with live progress` |
| 2.8 | Import screen: dropzone, manifest review, replace preview, danger-zone confirm, "log in again" | shadcn | `feat(ui): add import screen with review and confirm steps` |
| 2.9 | Full-site `wp zipline export` and `wp zipline import` | wp-wpcli-and-ops | `feat(cli): add full-site export and import commands` |

### M3 — Large sites, backups and settings

| # | Task | Skills | Commit subject |
|---|---|---|---|
| 3.1 | Resumable chunked uploads with sha256 per chunk and adaptive chunk size | wp-rest-api | `feat(upload): add resumable chunked uploads with checksums` |
| 3.2 | Harden the Runner: retries, backoff, kill and timeout recovery, memory guard | wp-performance | `fix(jobs): harden runner against timeouts and memory limits` |
| 3.3 | Snapshot the destination before import, plus one-click rollback | — | `feat(backup): snapshot destination and support rollback` |
| 3.4 | Archives API with signed, short-lived download links | wp-rest-api | `feat(archives): list, download and delete archives` |
| 3.5 | Backups & History, Logs and Settings screens | shadcn | `feat(ui): add backups, history, logs and settings screens` |
| 3.6 | A multi-GB test under shared-host limits (section 14) | wp-performance, wp-env | `test(perf): validate multi-GB migration under host limits` |

### M4 — Remote push and pull

| # | Task | Skills | Commit subject |
|---|---|---|---|
| 4.1 | `ConnectionKey`, `Signer`, `Verifier`: HMAC signing, nonce replay cache, rate limit | wp-rest-api | `feat(remote): add connection keys and signed requests` |
| 4.2 | Remote endpoints: handshake, upload, download, import, export, jobs | wp-rest-api | `feat(remote): add handshake, transfer and remote job endpoints` |
| 4.3 | `Client` and the push job | — | `feat(push): push local site to a remote Zipline site` |
| 4.4 | Pull job | — | `feat(pull): pull a remote site into the local install` |
| 4.5 | Connections screen, Push and Pull wizards, fallback to file download | shadcn | `feat(ui): add connections and push/pull wizards` |
| 4.6 | `wp zipline push`, `pull` and `connection` | wp-wpcli-and-ops | `feat(cli): add push, pull and connection commands` |

### M5 — Compatibility, hardening and release

| # | Task | Skills | Commit subject |
|---|---|---|---|
| 5.1 | Post-processors for Elementor, WooCommerce (HPOS, Action Scheduler) and cache plugins | wp-performance | `feat(compat): add Elementor, WooCommerce and cache post-processors` |
| 5.2 | Block multisite, and show compatibility warnings in preflight | wp-plugin-development | `feat(preflight): block multisite and show compatibility warnings` |
| 5.3 | i18n for PHP and JS (`wp_set_script_translations`, `zipline.pot`) | wp-plugin-development | `feat(i18n): make PHP and JS strings translatable` |
| 5.4 | Security review, then fixes | security-review | `fix(security): address security review findings` |
| 5.5 | Get PHPCS and PHPStan clean, then a code-review pass | wp-phpstan, code-review | `refactor: satisfy WPCS and PHPStan level 6` |
| 5.6 | Finish `readme.txt` (author, FAQ, screenshots), changelog, `bin/release.sh`, then the directory guidelines check | wp-plugin-directory-guidelines | `chore(release): add readme, changelog and release script` |
| 5.7 | Bump the version and tag | — | `chore(release): v1.0.0` |

## 14. Verification

- **PHPUnit unit tests:**
  - `SerializedReplacer`: nested, double-serialized, multibyte, objects of unknown classes, and Elementor JSON
  - `SchemaNormalizer`: snapshots per target
  - `RowEscaper` and `SqlStatementReader` round trips: quotes, backslashes, NULL bytes, binary data, and statements split across chunks
  - an archive write/read round trip with resume from an offset
- **Integration matrix**, using `wp-env` (MariaDB, the everyday destination), `bin/docker-compose.yml` (MySQL 8.0, MySQL 5.7, MariaDB 11) and Playground CLI (a quick SQLite target), across PHP 8.1 to 8.5:
  - **SQLite→MySQL:** export this `furnible` Studio site and import it into a Docker MySQL WordPress. Then:
    - log in with the source credentials
    - Elementor pages render, with CSS regenerated
    - WooCommerce products, orders and cart work
    - media URLs and permalinks resolve
    - no `localhost:888x` strings remain (`SELECT … LIKE`)
    - row counts match the manifest
  - **MySQL→SQLite:** export the Docker site and import it into a fresh Studio site (`studio site create`, then `studio wp zipline import`). Run the same checks.
  - **MySQL→MySQL:** between two Docker containers with different prefixes and collations.
  - **SQLite→SQLite:** between two Studio sites.
- **Shared-host simulation:**
  - PHP with `max_execution_time=30`, `upload_max_filesize=2M`, `memory_limit=128M` and `set_time_limit` disabled, on a site of about 3 GB of uploads and about 500k rows. Tools and results are in `tests/perf/` (`make-big-site.sh`, `request-log.php`, `summarize.php`, `migrate.mjs`, README).
  - The export, import, push and pull all have to finish.
  - Done in 3.6 for export, download, upload, import and undo, MariaDB to MariaDB through the admin screens: 5.5 minutes on one machine, no failed request, at most 5.9 s and 44 MB per request. Also MariaDB to SQLite with WP-CLI: 3 min 11 s. Push and pull follow in M4.
- **Failure injection:**
  - kill PHP during the database import, then resume
  - corrupt an upload chunk, which the sha256 check must reject
  - fail the import before the swap, after which the live site must be untouched
  - roll back from the `zlb_` backup tables
- **UI:** a manual walk through every screen in a running Studio site (`studio start`), compared against the screenshots and preset tokens in light and dark mode.
- **Every task:** before Claude hands over the commit message, the task's own check must pass (unit tests, `composer lint`, `composer phpstan`, `npm run build`, or a `studio wp zipline …` run), and the result is reported with it.
