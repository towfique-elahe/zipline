# Multi-GB migrations under shared-host limits

These tools check that Zipline moves a large site on a host with tight PHP
limits, and measure how long each stage takes. They are for test sites
only: the generator fills a site with junk, and the logger records every
Zipline request.

| File | What it does |
|---|---|
| `make-big-site.sh` | Adds about N GB of incompressible files (one 1 GB file, two of 200 MB, 5,000 small ones, the rest 1 MB) and 100,000 posts with 400,000 meta rows. 300,000 of those rows hold the site's address as plain text, inside serialized arrays and JSON-escaped, so the address rewrite has real work to do. `--remove` takes it all out again. |
| `request-log.php` | Must-use plugin that logs each `zipline/v1` request: status, seconds, peak memory and the limits in force, to `wp-content/cache/zipline-perf-requests.jsonl` (exports leave `cache/` out). |
| `summarize.php` | Turns that log into a table per kind of request: count, failures, slowest, 95th percentile, highest memory. |
| `migrate.mjs` | Drives both admin screens with Playwright: export on the source, download, upload to the destination, import. Prints each stage's time. |

## Running it

```bash
# 1. Two test sites with Zipline active; make the source big.
tests/perf/make-big-site.sh /path/to/source 3

# 2. The logger on both sites.
cp tests/perf/request-log.php /path/to/source/wp-content/mu-plugins/
cp tests/perf/request-log.php /path/to/destination/wp-content/mu-plugins/

# 3. Serve both with shared-host limits, for example with PHP's own server:
php -d memory_limit=128M -d max_execution_time=30 \
    -d upload_max_filesize=2M -d post_max_size=2M \
    -d disable_functions=set_time_limit \
    -S 127.0.0.1:8894 -t /path/to/source router.php
#    (and WP_MEMORY_LIMIT / WP_MAX_MEMORY_LIMIT of 128M in wp-config.php,
#    or WordPress raises the limit itself)

# 4. Migrate (needs `npm i playwright-core` and Chrome).
SOURCE=http://127.0.0.1:8894 DEST=http://127.0.0.1:8895 WP_PASS=secret \
CHROME="/Applications/Google Chrome.app/Contents/MacOS/Google Chrome" \
node tests/perf/migrate.mjs

# 5. What each request cost.
php tests/perf/summarize.php /path/to/destination/wp-content/cache/zipline-perf-requests.jsonl
```

Then check the destination against the source. These are the checks run
for the results below: the row count of every table, no old address left
outside GUIDs, every serialized and JSON value still valid, the files'
checksums, and the home page.

## Results, 20 December 2026 (task 3.6)

The source was a copy of the Furnible test site (WordPress 7.2, WooCommerce,
Elementor and Pro Elements) made 3.5 GB with `make-big-site.sh 3`:
6,601 extra files and 500,000 extra rows. Both sites ran on MariaDB 13.1 and
PHP 8.5, on one Mac with an SSD, so there was no real network between them.
On a real host, uploading and downloading take as long as the connection
needs; the requests themselves stay as cheap as below.

Limits on both sites: `memory_limit` 128M, `max_execution_time` 30 s,
`upload_max_filesize` and `post_max_size` 2M, and `set_time_limit` disabled,
as strict hosts do. WP-CLI was not used.

| Stage | Time | Requests | Slowest request | Highest memory |
|---|---|---|---|---|
| Export (3.3 GB archive) | 23 s | 5 ticks | 5.6 s | 41 MB |
| Download from the source | 6.9 s | 1 | 3.3 s | 27 MB |
| Upload to the destination | 3 min 51 s | 1,788 pieces of 1.8 MB | 0.33 s | 28.5 MB |
| Import (database, addresses, files, swap) | 53 s | 11 ticks | 5.9 s | 43.8 MB |
| Undo the import (Backups screen) | 6.5 s | — | 5.5 s | 27 MB |

No request failed, none was retried, and none came near either limit: the
slowest used a fifth of the time limit and the hungriest a third of the
memory.

What the destination held afterwards:

- Every table had the source's row count, except the two an import clears
  on purpose: 24 cached transients in `wp_options` and the one WooCommerce
  session.
- No old address anywhere but in the 100,000 post GUIDs, which an import
  leaves alone by default, as WordPress advises. 300,000 meta rows carried
  the new address; all 100,000 serialized values unserialized, and all JSON
  values decoded.
- All 6,601 test files matched the source's MD5 checksums.
- The home page answered 200 with the new address.

Undoing the import removed the 6,601 files it added, put back the 11,161 it
replaced and restored the old database, leaving no backup tables behind.

### The same archive into SQLite (WordPress Studio)

Studio sites run on SQLite and have no shared-host limits, so the archive
went in the way Studio users would run it, with WP-CLI
(`studio wp zipline import`), at `memory_limit` 256M. The site used the
SQLite drop-in from Studio (sqlite-database-integration, drop-in 1.8.0).

| Stage | Result |
|---|---|
| Import into temporary tables | 501,432 rows in 59 tables |
| Address rewrite | 400,051 rows updated |
| Files | 17,762 written (3.4 GB) |
| Total | 3 min 11 s, under the 256M limit |

The checks gave the same answers as on MariaDB: matching row counts (but for
transients and the session), no old address outside GUIDs, every serialized
value intact, all test files identical, and a working home page. It took
3 min 11 s against 53 s for the MariaDB import above. 183 s of that was PHP
working flat out, most likely the SQLite driver, which translates every
MySQL statement in PHP; it was not profiled further.

## Things learned

- At 128M, WP-CLI itself can run out of memory: Elementor 4.4 loads its icon
  catalog on every request and needs more. Web requests to Zipline peaked
  at 44 MB. Run WP-CLI with `php -d memory_limit=512M $(which wp)` on such
  hosts.
- A download streams the archive in one request. With `set_time_limit`
  disabled it still finished, because `max_execution_time` counts CPU time on
  Linux and macOS, and streaming a file uses little. Hosts that cut requests
  off by wall-clock time can stop a long download; `wget -c` (or `curl -C -`)
  with a signed link carries on where it stopped.
- Must-use plugins travel with the site, like any other file. That is why
  the logger writes to `cache/`, which exports leave out: anywhere else, the
  import would replace the destination's log with the source's.
