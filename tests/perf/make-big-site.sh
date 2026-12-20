#!/usr/bin/env bash
# Makes a WordPress site large, for testing Zipline under shared-host limits.
#
#   tests/perf/make-big-site.sh <wordpress-path> [gigabytes] [posts]
#
# Adds, with WP-CLI and MySQL or MariaDB:
# - wp-content/uploads/zipline-perf/: one 1 GB file (with 2 GB or more), two of
#   200 MB, 5,000 small files of 10 KB, and 1 MB files for the rest. Random
#   bytes, so they do not compress.
# - <posts> posts of type zl_perf (default 100,000) and four meta rows each,
#   holding the site's URL as plain text, in a serialized array and as
#   JSON-escaped text, so an import's address rewrite has real work to do.
#
# Remove it all again with: make-big-site.sh <wordpress-path> --remove
#
# Set WP to another WP-CLI command if needed, such as one with a larger
# memory_limit: WP="php -d memory_limit=1G $(command -v wp)".
set -euo pipefail

site=${1:?Usage: make-big-site.sh <wordpress-path> [gigabytes] [posts] | --remove}
wp() { ${WP:-wp} --path="$site" "$@"; }
dir="$site/wp-content/uploads/zipline-perf"

if [ "${2:-}" = "--remove" ]; then
	rm -rf "$dir"
	wp db query "DELETE m FROM $(wp db prefix)postmeta m JOIN $(wp db prefix)posts p ON p.ID = m.post_id WHERE p.post_type = 'zl_perf'"
	wp db query "DELETE FROM $(wp db prefix)posts WHERE post_type = 'zl_perf'"
	echo "Removed the test files and rows."
	exit 0
fi

gigabytes=${2:-3}
posts=${3:-100000}
mb=$((gigabytes * 1024))

mkdir -p "$dir/large" "$dir/medium" "$dir/small"

random() { head -c "$2" /dev/urandom > "$1"; }

if [ "$gigabytes" -ge 2 ]; then
	random "$dir/large/video-1gb.mp4" $((1024 * 1024 * 1024))
	mb=$((mb - 1024))
fi
for i in 1 2; do
	random "$dir/large/scan-$i.tif" $((200 * 1024 * 1024))
done
mb=$((mb - 400 - 50))

for i in $(seq 1 5000); do
	random "$dir/small/thumb-$i.jpg" 10240
done

for i in $(seq 1 "$mb"); do
	sub="$dir/medium/$((i % 40))"
	mkdir -p "$sub"
	random "$sub/photo-$i.jpg" 1048576
done

prefix=$(wp db prefix)
home=$(wp option get home)

# 1,000,000 numbers from a cross join of digits: works on MySQL and MariaDB.
numbers="(SELECT a.d + b.d * 10 + c.d * 100 + e.d * 1000 + f.d * 10000 + g.d * 100000 + 1 AS n
	FROM (SELECT 0 d UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4 UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9) a,
	(SELECT 0 d UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4 UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9) b,
	(SELECT 0 d UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4 UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9) c,
	(SELECT 0 d UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4 UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9) e,
	(SELECT 0 d UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4 UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9) f,
	(SELECT 0 d UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4 UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9) g) numbers"

wp db query "INSERT INTO ${prefix}posts (post_author, post_date, post_date_gmt, post_content, post_title, post_excerpt, post_status, post_name, to_ping, pinged, post_modified, post_modified_gmt, post_content_filtered, guid, post_type)
	SELECT 1, NOW(), UTC_TIMESTAMP(), CONCAT('<p>Test post ', n, ' links to <a href=\"$home/perf-', n, '/\">itself</a> and shows <img src=\"$home/wp-content/uploads/zipline-perf/small/thumb-', 1 + n % 5000, '.jpg\"></p>'),
		CONCAT('Zipline test post ', n), '', 'publish', CONCAT('zl-perf-', n), '', '', NOW(), UTC_TIMESTAMP(), '', CONCAT('$home/?p=zl-perf-', n), 'zl_perf'
	FROM $numbers WHERE n <= $posts"

for meta in url serialized json number; do
	case $meta in
		url)        value="CONCAT('$home/perf-', p.post_name, '/')" ;;
		serialized) value="CONCAT('a:2:{s:3:\"url\";s:', LENGTH(CONCAT('$home/perf-', p.post_name, '/')), ':\"', '$home/perf-', p.post_name, '/', '\";s:1:\"n\";i:', p.ID, ';}')" ;;
		json)       value="CONCAT('{\"url\":\"', REPLACE('$home', '/', '\\\\/'), '\\\\/perf-', p.post_name, '\\\\/\"}')" ;;
		number)     value="p.ID" ;;
	esac
	wp db query "INSERT INTO ${prefix}postmeta (post_id, meta_key, meta_value) SELECT p.ID, '_zl_perf_$meta', $value FROM ${prefix}posts p WHERE p.post_type = 'zl_perf'"
done

echo "Added $(du -sh "$dir" | cut -f1) of files and $posts posts with $((posts * 4)) meta rows."
