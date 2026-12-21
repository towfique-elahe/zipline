import { resolve } from "node:path"
import tailwindcss from "@tailwindcss/vite"
import react from "@vitejs/plugin-react"
import { defineConfig } from "vite"

import translatorComments from "./vite-plugin-translator-comments.ts"
import wpScope from "./vite-plugin-wp-scope.ts"

// Builds the Zipline admin app into ../build for wp-admin to enqueue:
// one classic (IIFE) script, one stylesheet and the Geist font files.
// `npm run dev` serves index.html standalone for UI work.
//
// Translations: @wordpress/i18n is not bundled. The script uses WordPress's
// own copy (the wp-i18n script, global wp.i18n), which AdminPage loads with
// the JSON translations. Calls stay as `(0,t.__)("…","zipline")` in the
// bundle and "translators:" comments are kept (as JSDoc comments, the only
// kind Rolldown keeps; terser then drops all but these), so `wp i18n
// make-pot` and translate.wordpress.org find every string, with its
// comment, in build/zipline-app.js.
export default defineConfig({
  plugins: [translatorComments(), react(), tailwindcss(), wpScope()],
  resolve: {
    alias: {
      "@": resolve(import.meta.dirname, "./src"),
    },
  },
  // Relative URLs, so CSS finds its fonts wherever the plugin is installed.
  base: "./",
  publicDir: false,
  build: {
    outDir: resolve(import.meta.dirname, "../build"),
    emptyOutDir: true,
    cssCodeSplit: false,
    modulePreload: false,
    minify: "terser",
    terserOptions: {
      format: { comments: /translators:/i },
    },
    rolldownOptions: {
      input: resolve(import.meta.dirname, "src/main.tsx"),
      external: ["@wordpress/i18n"],
      output: {
        format: "iife",
        globals: { "@wordpress/i18n": "wp.i18n" },
        comments: { jsdoc: true },
        // Not "zipline-admin.js": `wp i18n make-json` treats any name ending
        // in "?min.js" as minified (its pattern is /.min.js$/, dots not
        // escaped) and names the translation file after "zipline-a.js",
        // which WordPress then never loads.
        entryFileNames: "zipline-app.js",
        assetFileNames: (asset) =>
          asset.names.some((name) => name.endsWith(".css"))
            ? "zipline-app.css"
            : "assets/[name]-[hash][extname]",
      },
    },
  },
})
