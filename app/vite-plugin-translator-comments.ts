import type { Plugin } from "vite"

/**
 * Turns every translator comment in the app's source into a JSDoc comment:
 *
 *   /* translators: %s: name. *\/   →   /** translators: %s: name. *\/
 *   // translators: %s: name.      →   /** translators: %s: name. *\/
 *
 * Rolldown drops plain comments from its output but keeps JSDoc ones, and
 * `wp i18n make-pot` reads the comment just before each __() call in the
 * built file. Source code can then use the usual WordPress style.
 */
export function rewriteTranslatorComments(code: string): string {
  return code
    .replace(/\/\*(?!\*)(\s*translators:)/gi, "/**$1")
    .replace(
      /\/\/\s*(translators:[^\n]*?)\s*$/gim,
      (_, text: string) => `/** ${text.replace(/\*\//g, "* /")} */`
    )
}

export default function translatorComments(): Plugin {
  return {
    name: "zipline:translator-comments",
    enforce: "pre",
    transform: {
      filter: { id: /\/src\/.*\.tsx?$/ },
      handler(code) {
        return /translators:/i.test(code)
          ? { code: rewriteTranslatorComments(code), map: null }
          : null
      },
    },
  }
}
