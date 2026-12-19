import assert from "node:assert/strict"
import { test } from "node:test"

import {
  scopeCss,
  scopeSelector,
  ZIPLINE_SCOPE,
} from "./vite-plugin-wp-scope.ts"

const S = ZIPLINE_SCOPE

test("prefixes ordinary selectors with the scope", () => {
  assert.equal(scopeSelector(".flex", S), `${S} .flex`)
  assert.equal(scopeSelector("*", S), `${S} *`)
  assert.equal(
    scopeSelector("input::placeholder", S),
    `${S} input::placeholder`
  )
})

test("maps document-level selectors onto the scope itself", () => {
  assert.equal(scopeSelector(":root", S), S)
  assert.equal(scopeSelector(":host", S), S)
  assert.equal(scopeSelector("html", S), S)
  assert.equal(scopeSelector("body", S), S)
  assert.equal(scopeSelector(".dark", S), `${S}.dark, ${S} .dark`)
})

test("does not mistake longer names for root selectors", () => {
  assert.equal(scopeSelector("html-thing", S), `${S} html-thing`)
  assert.equal(scopeSelector(".body", S), `${S} .body`)
})

test("unwraps cascade layers and keeps their order", () => {
  const out = scopeCss(
    "@layer theme, base;@layer base{h1{margin:0}}@layer utilities{.p-2{padding:1px}}"
  )
  assert.doesNotMatch(out, /@layer/)
  assert.ok(out.indexOf(`${S} h1`) < out.indexOf(`${S} .p-2`))
})

test("leaves nested rules, keyframes and font faces alone", () => {
  const out = scopeCss(
    ".a{&:hover{color:red}}@keyframes spin{from{opacity:0}to{opacity:1}}@font-face{font-family:x}"
  )
  assert.match(out, new RegExp(`${escape(S)} \\.a\\{&:hover`))
  assert.match(out, /@keyframes spin\{from\{/)
  assert.match(out, /@font-face\{font-family:x\}/)
})

test("scopes rules inside media queries", () => {
  const out = scopeCss("@media (min-width:40rem){.sm\\:flex{display:flex}}")
  assert.match(out, new RegExp(`\\{${escape(S)} \\.sm`))
})

function escape(value: string): string {
  return value.replace(/[.*+?^${}()|[\]\\]/g, "\\$&")
}
