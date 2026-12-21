# Changelog

All notable changes to Zipline. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and versions follow [Semantic Versioning](https://semver.org/). The same list, shorter, is in `readme.txt` for wordpress.org.

## [1.0.0] — 2026-12-21

First public release.

### Moving sites

- Export a site to a `.zipline` archive: the database as engine-neutral SQL, then the files, then a manifest, written in resumable steps.
- Import an archive into any of SQLite (WordPress Studio), MySQL or MariaDB. Table definitions are adjusted for the destination's engine and version, and the table prefix and prefixed option and user meta keys are renamed.
- Push a site to another Zipline site, or pull one from it, with no file to download. The local site always starts, so a Studio site need not be reachable.
- Connection keys, created on the site that can be reached. Each one can be revoked and can be set to expire.
- WP-CLI commands for everything: `export`, `import`, `push`, `pull`, `undo-push`, `rollback`, `connection`, `archives`, `backups`, `jobs`, `resume` and `cancel`.

### Safety

- The import goes into temporary tables, which are checked row by row against the manifest and then swapped in at once. The previous database and replaced files are kept for one-click rollback.
- `wp-config.php`, Studio's SQLite plumbing, caches and other backup plugins' folders are never moved or overwritten.
- After the database swap, an import can no longer be cancelled half-way; it finishes and can then be rolled back.
- Requests between sites are signed with HMAC-SHA256, and so are their answers. Replays, changed requests and old keys are refused. Only signed clock corrections are believed.
- A dump may only add rows of literal values to its own tables. Archives are checked for unsafe paths, impossible sizes and decompression bombs.
- Zipline's own options, secrets and storage folder name are never exported.
- Multisite networks are refused, at activation and for every job.

### Data

- URL and path replacement inside serialized data (without unserializing it), JSON, and URL-encoded values. A match must end where the old value ends.
- After a move: transients are cleared, Elementor's CSS is regenerated, WooCommerce's scheduled actions are handed to the new server, and page caches are emptied.

### Large sites and small hosts

- Jobs run in time-boxed, resumable steps, with retries, back-off and recovery after a killed request.
- Chunked, checksummed uploads and downloads that resume after a dropped connection.
- Server checks before every move: disk space, memory, time limits, outgoing requests, database and SQLite driver versions.

### Admin app

- Screens for Overview, Export, Import, Push & Pull, Connections, Backups & History, Logs and Settings, built with React and shadcn/ui.
- Every string translatable in PHP and JavaScript, with `languages/zipline.pot`.

## [0.1.0]

- Plugin bootstrap: requirements check, autoloader and private storage folder.
