/**
 * Scopes Zipline's compiled CSS to its own DOM so it can live inside wp-admin.
 *
 * Tailwind and shadcn assume they own the page: preflight resets every
 * element, and all rules sit in cascade layers. In wp-admin that goes wrong
 * both ways. Preflight would restyle the WordPress menu and notices, and
 * wp-admin's own unlayered CSS (forms.css, common.css) would always beat
 * layered Tailwind rules, whatever their specificity.
 *
 * This plugin rewrites the CSS after Tailwind has compiled it:
 *
 * - Every top-level selector is prefixed with the scope, so styles only reach
 *   elements inside #zipline-root (the app) and #zipline-portal (dialogs,
 *   popovers and other overlays).
 * - `:root`, `:host`, `html` and `body` become the scope elements themselves,
 *   so theme variables and base styles land on the app root.
 * - `.dark` matches the scope itself (set by the theme provider) and any
 *   descendant, so a section can be inverted with a `dark` class.
 * - Cascade layers are unwrapped. The scope's ID gives Zipline's rules enough
 *   specificity to win over wp-admin's element and class selectors, while
 *   Tailwind's own order (theme, base, components, utilities) is kept.
 *
 * @author Towfique Elahe <https://towfiqueelahe.com>
 */
import postcss, {
  type AtRule,
  type Container,
  type Node,
  type Rule,
} from "postcss"
import type { Plugin } from "vite"

export const ZIPLINE_SCOPE = ":is(#zipline-root, #zipline-portal)"

const ROOT_SELECTOR = /^(?::root|:host|html|body)(?![\w-])/
const CSS_FILE = /\.css(?:\?.*)?$/
const SKIP_QUERY = /[?&](?:raw|url|inline)\b/

function ancestors(node: Node): Node[] {
  const list: Node[] = []
  for (
    let parent = node.parent as Node | undefined;
    parent;
    parent = parent.parent as Node | undefined
  ) {
    list.push(parent)
  }
  return list
}

function isInsideAtRule(node: Rule, names: string[]): boolean {
  return ancestors(node).some(
    (parent) =>
      parent.type === "atrule" && names.includes((parent as AtRule).name)
  )
}

function isNestedRule(node: Rule): boolean {
  return ancestors(node).some((parent) => parent.type === "rule")
}

export function scopeSelector(selector: string, scope: string): string {
  const trimmed = selector.trim()

  // Theme variables for `.dark` apply on the scope element itself (set by the
  // theme provider) and on any inverted section inside it, like the sidebar.
  if (trimmed === ".dark") {
    return `${scope}.dark, ${scope} .dark`
  }

  if (ROOT_SELECTOR.test(trimmed)) {
    return trimmed.replace(ROOT_SELECTOR, scope)
  }

  return `${scope} ${trimmed}`
}

export function scopeCss(css: string, scope: string = ZIPLINE_SCOPE): string {
  const root = postcss.parse(css)

  root.walkRules((rule) => {
    if (
      isNestedRule(rule) ||
      isInsideAtRule(rule, ["keyframes", "-webkit-keyframes"])
    ) {
      return
    }
    rule.selectors = rule.selectors.map((selector) =>
      scopeSelector(selector, scope)
    )
  })

  // Unwrap layers innermost first, keeping their rules in place and in order.
  const layers: AtRule[] = []
  root.walkAtRules("layer", (atRule) => {
    layers.push(atRule)
  })
  for (const atRule of layers.reverse()) {
    if (atRule.nodes && atRule.nodes.length > 0) {
      atRule.replaceWith(...(atRule as Container).nodes!)
    } else {
      atRule.remove()
    }
  }

  return root.toString()
}

export default function wpScope(scope: string = ZIPLINE_SCOPE): Plugin {
  return {
    name: "zipline:wp-scope",
    // No `enforce`: normal plugins run after Vite's CSS plugin has compiled the
    // file (Tailwind runs earlier, as a "pre" plugin) and before vite:css-post
    // turns it into a JS module, so the code seen here is final CSS.
    transform: {
      filter: { id: { include: [CSS_FILE], exclude: [SKIP_QUERY] } },
      handler(code) {
        return { code: scopeCss(code, scope), map: null }
      },
    },
  }
}
