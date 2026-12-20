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
// API's options read "skip".
export const TOGGLES: Toggle[] = [
  {
    key: "skip_media",
    title: "Media library",
    description: (site) => {
      const media = site?.size.parts.find((part) => part.key === "media")
      return `Images and files in wp-content/uploads${media ? ` (${formatBytes(media.bytes)})` : ""}.`
    },
  },
  {
    key: "skip_inactive_plugins",
    title: "Inactive plugins",
    description: () => "Plugins that are installed but switched off.",
  },
  {
    key: "skip_inactive_themes",
    title: "Inactive themes",
    description: () => "Every theme except the active one and its parent.",
  },
  {
    key: "skip_spam",
    title: "Spam and trashed comments",
    description: () => "Comments marked as spam or moved to the bin.",
  },
  {
    key: "skip_revisions",
    title: "Post revisions",
    description: () => "Earlier saved versions of posts and pages.",
  },
  {
    key: "skip_transients",
    title: "Cached data",
    description: () =>
      "Transients that plugins rebuild on their own. The import clears them anyway.",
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
