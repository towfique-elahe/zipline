import { __, sprintf } from "@wordpress/i18n"

import type { SiteInfo } from "@/hooks/use-site"
import { formatBytes } from "@/lib/format"
import type { ExportOptions } from "@/lib/jobs"

/**
 * What an export can leave out, shared by the export screen and the push and
 * pull wizards (where it applies to the site being sent).
 */
export type Toggle = {
  key: keyof Omit<ExportOptions, "exclude">
  title: string
  /** The site's own sizes, when known (not for the other site in a pull). */
  description: (site?: SiteInfo) => string
}

// Switches read "include", which is how people think about an export; the
// API's options read "skip". Titles are getters so they are translated when
// a screen reads them, not when this module loads.
export const TOGGLES: Toggle[] = [
  {
    key: "skip_media",
    get title() {
      return __("Media library", "zipline")
    },
    description: (site) => {
      const media = site?.size.parts.find((part) => part.key === "media")

      if (!media) {
        return __("Images and files in wp-content/uploads.", "zipline")
      }

      return sprintf(
        /* translators: %s: size of the media library, such as 336 MB. */
        __("Images and files in wp-content/uploads (%s).", "zipline"),
        formatBytes(media.bytes)
      )
    },
  },
  {
    key: "skip_inactive_plugins",
    get title() {
      return __("Inactive plugins", "zipline")
    },
    description: () =>
      __("Plugins that are installed but switched off.", "zipline"),
  },
  {
    key: "skip_inactive_themes",
    get title() {
      return __("Inactive themes", "zipline")
    },
    description: () =>
      __("Every theme except the active one and its parent.", "zipline"),
  },
  {
    key: "skip_spam",
    get title() {
      return __("Spam and trashed comments", "zipline")
    },
    description: () =>
      __("Comments marked as spam or moved to the bin.", "zipline"),
  },
  {
    key: "skip_revisions",
    get title() {
      return __("Post revisions", "zipline")
    },
    description: () =>
      __("Earlier saved versions of posts and pages.", "zipline"),
  },
  {
    key: "skip_transients",
    get title() {
      return __("Cached data", "zipline")
    },
    description: () =>
      __(
        "Transients that plugins rebuild on their own. The import clears them anyway.",
        "zipline"
      ),
  },
]

export const DEFAULT_SKIPS: Record<Toggle["key"], boolean> = {
  skip_media: false,
  skip_inactive_plugins: false,
  skip_inactive_themes: false,
  skip_spam: false,
  skip_revisions: false,
  skip_transients: true,
}
