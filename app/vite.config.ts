import { resolve } from "node:path"
import tailwindcss from "@tailwindcss/vite"
import react from "@vitejs/plugin-react"
import { defineConfig } from "vite"

import wpScope from "./vite-plugin-wp-scope.ts"

// Builds the Zipline admin app into ../build for wp-admin to enqueue:
// one classic (IIFE) script, one stylesheet and the Geist font files.
// `npm run dev` serves index.html standalone for UI work.
export default defineConfig({
  plugins: [react(), tailwindcss(), wpScope()],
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
    rolldownOptions: {
      input: resolve(import.meta.dirname, "src/main.tsx"),
      output: {
        format: "iife",
        entryFileNames: "zipline-admin.js",
        assetFileNames: (asset) =>
          asset.names.some((name) => name.endsWith(".css"))
            ? "zipline-admin.css"
            : "assets/[name]-[hash][extname]",
      },
    },
  },
})
