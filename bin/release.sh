#!/usr/bin/env bash
#
# Builds the release zip: dist/zipline-<version>.zip
#
#   bin/release.sh [--skip-checks] [--allow-dirty]
#
# Checks that every place naming the version agrees, runs the PHP and app
# checks, builds the admin app, rebuilds the translation template, and zips
# only what a site needs (plus the app's source, as the plugin directory
# asks). Development files (tests, tools, configs, vendor, node_modules)
# never go in.
#
# @package Zipline
# @author  Towfique Elahe <https://towfiqueelahe.com>

set -euo pipefail

root="$(cd "$(dirname "$0")/.." && pwd)"
cd "$root"

skip_checks=0
allow_dirty=0

for arg in "$@"; do
	case "$arg" in
		--skip-checks) skip_checks=1 ;;
		--allow-dirty) allow_dirty=1 ;;
		-h | --help)
			sed -n '2,12p' "$0" | sed 's/^# \{0,1\}//'
			exit 0
			;;
		*)
			echo "Unknown option: $arg" >&2
			exit 2
			;;
	esac
done

fail() {
	echo "Release stopped: $*" >&2
	exit 1
}

step() {
	echo
	echo "== $*"
}

# 1. One version everywhere.
step "Checking the version"

version="$(sed -n 's/^ \* Version: *\([^ ]*\).*$/\1/p' zipline.php | head -n 1)"
[ -n "$version" ] || fail "no Version: line in zipline.php."

constant="$(sed -n "s/^define( 'ZIPLINE_VERSION', '\([^']*\)' );$/\1/p" zipline.php)"
stable="$(sed -n 's/^Stable tag: *\([^ ]*\).*$/\1/p' readme.txt)"
package="$(sed -n 's/^  "version": "\([^"]*\)",$/\1/p' app/package.json | head -n 1)"

[ "$constant" = "$version" ] || fail "ZIPLINE_VERSION is $constant, the header says $version."
[ "$stable" = "$version" ] || fail "readme.txt's Stable tag is $stable, the header says $version."
[ "$package" = "$version" ] || fail "app/package.json's version is $package, the header says $version."
grep -q "^= $version =$" readme.txt || fail "readme.txt's changelog has no entry for $version."
grep -q "^## \[$version\]" CHANGELOG.md || fail "CHANGELOG.md has no entry for $version."

echo "Version $version in zipline.php, ZIPLINE_VERSION, readme.txt and app/package.json."

# 2. Built from what is committed.
if [ "$allow_dirty" -eq 0 ] && [ -n "$(git status --porcelain)" ]; then
	fail "the working tree has uncommitted changes. Commit them, or pass --allow-dirty."
fi

# 3. Checks.
if [ "$skip_checks" -eq 0 ]; then
	step "PHP checks (PHPCS, PHPStan, PHPUnit)"
	composer check

	step "App checks (types, lint, tests)"
	(cd app && npm ci --no-audit --no-fund && npm run typecheck && npm run lint && npm test)
fi

# 4. Build.
step "Building the admin app"
[ -d app/node_modules ] || (cd app && npm ci --no-audit --no-fund)
(cd app && npm run build)
[ -f build/zipline-app.js ] && [ -f build/zipline-app.css ] || fail "the app build is missing from build/."

step "Rebuilding the translation template"
if command -v wp > /dev/null 2>&1; then
	# Parsing the 1 MB app bundle needs more than PHP's usual 128 MB. WP-CLI
	# is usually a phar PHP can run directly with a higher limit.
	wp_cli="$(command -v wp)"
	new_pot="$(mktemp)"
	if head -n 1 "$wp_cli" | grep -q php; then
		php -d memory_limit=1G "$wp_cli" i18n make-pot . "$new_pot" --exclude=app,bin,tests,vendor,node_modules,dist
	else
		wp i18n make-pot . "$new_pot" --exclude=app,bin,tests,vendor,node_modules,dist
	fi

	# Keep the committed file when only its creation date would change, so a
	# release leaves the working tree clean.
	if diff -q <(grep -v '^"POT-Creation-Date:' languages/zipline.pot) <(grep -v '^"POT-Creation-Date:' "$new_pot") > /dev/null; then
		echo "languages/zipline.pot is up to date."
		rm -f "$new_pot"
	else
		cat "$new_pot" > languages/zipline.pot
		rm -f "$new_pot"
		echo "languages/zipline.pot has changed strings: commit it with the release."
	fi
else
	echo "WP-CLI is not installed; keeping languages/zipline.pot as it is."
fi

# 5. Stage only what ships.
step "Packing"
stage="$(mktemp -d)"
trap 'rm -rf "$stage"' EXIT
mkdir "$stage/zipline"

cp zipline.php uninstall.php readme.txt LICENSE "$stage/zipline/"
rsync -a src build languages "$stage/zipline/"
rsync -a \
	--exclude node_modules \
	--exclude '*.tsbuildinfo' \
	--exclude '.*' \
	app/ "$stage/zipline/app/"
find "$stage/zipline" -name '.*' -delete

mkdir -p dist
zip_file="$root/dist/zipline-$version.zip"
rm -f "$zip_file"
(cd "$stage" && zip -rqX "$zip_file" zipline)

# 6. Check what went in.
step "Checking the zip"
listing="$(unzip -Z1 "$zip_file")"

for required in zipline/zipline.php zipline/uninstall.php zipline/readme.txt zipline/LICENSE zipline/src/autoload.php zipline/build/zipline-app.js zipline/build/zipline-app.css zipline/languages/zipline.pot zipline/app/package.json; do
	grep -qx "$required" <<< "$listing" || fail "the zip is missing $required."
done

if grep -E '^zipline/(tests|bin|vendor)/|/\.|node_modules|\.zipline$|PLAN\.md|phpunit|phpstan|phpcs' <<< "$listing"; then
	fail "the zip holds development files (listed above)."
fi

size="$(du -h "$zip_file" | cut -f1)"
files="$(grep -vc '/$' <<< "$listing")"

echo
echo "Built dist/zipline-$version.zip ($size, $files files)."
