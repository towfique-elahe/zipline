let cached: string | null | undefined

/**
 * The admin's language as a BCP 47 tag ("de-DE"), for Intl formatting.
 * WordPress puts the user's locale on <html lang>. Some WordPress locales
 * are not valid tags ("pt-PT-ao90"), so those fall back to language and
 * region. Undefined lets Intl use the browser's language.
 */
export function locale(): string | undefined {
  if (cached === undefined) {
    cached = null
    // globalThis: the format tests run this in Node, with no document.
    const page = globalThis as {
      document?: { documentElement: { lang: string } }
    }
    const tag = page.document?.documentElement.lang ?? ""

    for (const candidate of [tag, tag.split("-").slice(0, 2).join("-")]) {
      try {
        if (candidate) {
          cached = Intl.getCanonicalLocales(candidate)[0] ?? null
          break
        }
      } catch {
        // Not a valid tag: try the shorter one.
      }
    }
  }

  return cached ?? undefined
}
