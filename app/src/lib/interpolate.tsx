import {
  cloneElement,
  Fragment,
  type ReactElement,
  type ReactNode,
} from "react"

/**
 * Puts React elements into a translated sentence, so translators get the
 * whole sentence and can move the marked words. Tags in the text name the
 * elements: `<name>words</name>` wraps the words in that element, and
 * `<name />` puts the element in as it is. Tags cannot nest, and a tag
 * with no element stays as plain text.
 *
 *   interpolate(
 *     __("Run <code>wp zipline pull</code> for big sites.", "zipline"),
 *     { code: <code /> }
 *   )
 */
export function interpolate(
  text: string,
  elements: Record<string, ReactElement>
): ReactNode {
  const parts: ReactNode[] = []
  const tag = /<(\w+)\s*\/>|<(\w+)>([\s\S]*?)<\/\2>/g
  let last = 0

  for (let match = tag.exec(text); match; match = tag.exec(text)) {
    const name = match[1] ?? match[2]
    const element = elements[name]

    if (!element) {
      continue
    }

    parts.push(text.slice(last, match.index))
    parts.push(
      match[1] !== undefined
        ? cloneElement(element, { key: parts.length })
        : cloneElement(element, { key: parts.length }, match[3])
    )
    last = match.index + match[0].length
  }

  parts.push(text.slice(last))

  return <Fragment>{parts}</Fragment>
}
