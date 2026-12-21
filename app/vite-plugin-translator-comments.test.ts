import assert from "node:assert/strict"
import { test } from "node:test"

import { rewriteTranslatorComments } from "./vite-plugin-translator-comments.ts"

test("turns block translator comments into JSDoc comments", () => {
  assert.equal(
    rewriteTranslatorComments('/* translators: %s: host. */ __("At %s")'),
    '/** translators: %s: host. */ __("At %s")'
  )
  assert.equal(
    rewriteTranslatorComments("/*translators: %d: count. */"),
    "/**translators: %d: count. */"
  )
})

test("turns line translator comments into JSDoc comments", () => {
  assert.equal(
    rewriteTranslatorComments('  // translators: %s: name.\n  __("Hi %s")'),
    '  /** translators: %s: name. */\n  __("Hi %s")'
  )
})

test("leaves other comments and JSDoc translator comments alone", () => {
  const code = [
    "/* a note */",
    "// another note",
    "/** translators: %s: already JSDoc. */",
  ].join("\n")
  assert.equal(rewriteTranslatorComments(code), code)
})
