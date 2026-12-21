# Zipline

Move your WordPress site to any host, fast and smooth, in just a few clicks.

Zipline moves whole WordPress sites between WordPress Studio (SQLite), MySQL and MariaDB, with an archive file or directly from site to site. The user-facing description is in [readme.txt](readme.txt); the design is in [PLAN.md](PLAN.md); changes are in [CHANGELOG.md](CHANGELOG.md).

By [Towfique Elahe](https://towfiqueelahe.com). GPL-2.0-or-later.

## Layout

| Path | What it is |
|---|---|
| `zipline.php` | Plugin header, requirements check, bootstrap |
| `src/` | PHP, PSR-4 under `Zipline\` (no Composer at runtime) |
| `app/` | Admin app source: React, TypeScript, Vite, Tailwind, shadcn/ui |
| `build/` | The built admin app (not in git; `npm run build` makes it) |
| `languages/` | `zipline.pot` |
| `tests/php/` | PHPUnit tests, run without WordPress |
| `bin/` | Development tools and the release script |

## Development

Needs PHP 8.1+, Composer, Node 20.19+ and WP-CLI.

```sh
composer install
(cd app && npm ci && npm run build)
```

Then activate the plugin on a local site, such as a WordPress Studio site with this folder in `wp-content/plugins`.

| Command | What it does |
|---|---|
| `composer check` | PHPCS (WordPress coding standards), PHPStan level 6 and PHPUnit |
| `composer i18n` | Rebuilds `languages/zipline.pot` from `src/` and `build/` |
| `npm run dev` (in `app/`) | The admin app on its own, for UI work |
| `npm run build` (in `app/`) | Builds the app into `build/` |
| `npm run typecheck`, `npm run lint`, `npm test` (in `app/`) | App checks |

Translator comments in the app use the usual `/* translators: … */` form, directly before the `__()` call. The build keeps them so that `make-pot` finds them in `build/zipline-app.js`.

## Releasing

```sh
bin/release.sh
```

The script checks that the version in `zipline.php`, `ZIPLINE_VERSION`, `readme.txt` (`Stable tag`) and `app/package.json` agree, and that the readme's changelog has an entry for it. It runs every check, builds the app, rebuilds the POT file, and writes `dist/zipline-<version>.zip`.

The zip holds only what a site needs, plus the app's source, as the plugin directory asks: `zipline.php`, `uninstall.php`, `readme.txt`, `LICENSE`, `src/`, `build/`, `languages/` and `app/` without `node_modules`.

Options:

- `--skip-checks`: skip PHPCS, PHPStan, PHPUnit and the app checks.
- `--allow-dirty`: build from a working tree with uncommitted changes.

Screenshots for the plugin directory are in `.wordpress-org/`. They go in the plugin's SVN `assets` folder, not in the zip.

## Plugin Check

[Plugin Check](https://wordpress.org/plugins/plugin-check/), run on the unzipped release, reports no errors or warnings apart from these known false positives:

- `inlined_react_dom` (error) in `build/zipline-app.js`. The app bundles React 19.3 on purpose: it is built for React 19, and WordPress still ships React 18. The check looks for the `"react.element"` symbol of React 18 and older, but React 19's own `react-dom` also contains it, to recognise old elements. The bundle runs in its own root on Zipline's screen only and shares nothing with WordPress's copy.
- `WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude` (9 warnings). These are Zipline's own `exclude` option (folders and file patterns to leave out of an export), not `get_posts()` arguments.

Direct file functions and unescaped exception messages are allowed per file, with a `phpcs:disable` comment that gives the reason: archives are streamed at byte offsets, which `WP_Filesystem` cannot do, and exception messages are plain text that is never printed as HTML.
