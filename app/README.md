# Zipline admin app

The React app behind Zipline's wp-admin screen. Built with Vite, React 19,
TypeScript, Tailwind CSS v4 and shadcn/ui (Base UI), using shadcn preset
[`b6sUj34d9`](https://ui.shadcn.com/create?preset=b6sUj34d9): Maia style, Olive
colours, Geist font, Lucide icons, inverted-translucent menu with a subtle accent.

## Commands

| Command | What it does |
|---|---|
| `npm run build` | Type-checks, then builds into `../build/` for WordPress to load |
| `npm run watch` | Rebuilds `../build/` on every change (use while working in wp-admin) |
| `npm run dev` | Serves the app standalone at the Vite dev URL, outside WordPress |
| `npm test` | Unit tests for the CSS scoping plugin |
| `npm run lint` / `npm run typecheck` | ESLint / TypeScript |

## Output

`../build/` holds `zipline-admin.js` (one classic IIFE script), `zipline-admin.css`
and `assets/` (Geist font files, bundled locally: no CDN, so the screen also works
offline in Studio). It is not committed; the release script builds it.

## Living inside wp-admin

wp-admin's own CSS is unlayered and styles bare elements, while Tailwind assumes
it owns the page. `vite-plugin-wp-scope.ts` rewrites the compiled CSS so that:

- every rule only reaches `#zipline-root` (the app) and `#zipline-portal` (overlays);
- `:root`, `html` and `body` rules apply to those two elements instead;
- cascade layers are removed, and the ID scope outranks wp-admin's selectors.

Two rules follow from this:

1. **Overlays must portal into `#zipline-portal`.** Base UI portals default to
   `document.body`, which is outside the scope. Every `*.Portal` in
   `src/components/ui` gets `container={getPortalContainer()}` from `@/lib/portal`.
   Check this each time a component is added with `npx shadcn@latest add`.
2. **Dark mode is a class on the scope elements**, set by `ThemeProvider`, never
   on `<html>`, so the rest of wp-admin is untouched.

---

Part of Zipline by [Towfique Elahe](https://towfiqueelahe.com). GPL-2.0-or-later.
