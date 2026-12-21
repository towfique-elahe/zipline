import {
  ArrowLeftRightIcon,
  DownloadIcon,
  HistoryIcon,
  LayoutGridIcon,
  PlugIcon,
  ScrollTextIcon,
  Settings2Icon,
  UploadIcon,
  type LucideIcon,
} from "lucide-react"
import { __, _x } from "@wordpress/i18n"

export type RouteId =
  | "overview"
  | "export"
  | "import"
  | "push-pull"
  | "connections"
  | "backups"
  | "logs"
  | "settings"

export type RouteGroup = "migrate" | "manage"

export type Route = {
  id: RouteId
  /** The screen's name, translated when called (at render time). */
  title: () => string
  /** One line under the title, translated when called. */
  description: () => string
  icon: LucideIcon
  group: RouteGroup
  /** Plan task that builds the real screen (PLAN.md section 13). */
  task: string
}

export const ROUTES: Route[] = [
  {
    id: "overview",
    title: () => __("Overview", "zipline"),
    description: () =>
      __("Your site at a glance, and where to start a move.", "zipline"),
    icon: LayoutGridIcon,
    group: "migrate",
    task: "M0.6",
  },
  {
    id: "export",
    title: () => _x("Export", "noun", "zipline"),
    description: () =>
      __(
        "Pack this site into a .zipline file you can import anywhere.",
        "zipline"
      ),
    icon: DownloadIcon,
    group: "migrate",
    task: "M2.7",
  },
  {
    id: "import",
    title: () => _x("Import", "noun", "zipline"),
    description: () =>
      __("Replace this site with one from a .zipline file.", "zipline"),
    icon: UploadIcon,
    group: "migrate",
    task: "M2.8",
  },
  {
    id: "push-pull",
    title: () => __("Push & Pull", "zipline"),
    description: () =>
      __(
        "Send this site to another Zipline site, or bring one here.",
        "zipline"
      ),
    icon: ArrowLeftRightIcon,
    group: "migrate",
    task: "M4.5",
  },
  {
    id: "connections",
    title: () => __("Connections", "zipline"),
    description: () =>
      __("Link this site with others using a connection key.", "zipline"),
    icon: PlugIcon,
    group: "manage",
    task: "M4.5",
  },
  {
    id: "backups",
    title: () => __("Backups & History", "zipline"),
    description: () =>
      __(
        "Past exports and imports, and backups you can roll back to.",
        "zipline"
      ),
    icon: HistoryIcon,
    group: "manage",
    task: "M3.5",
  },
  {
    id: "logs",
    title: () => __("Logs", "zipline"),
    description: () => __("Step-by-step records of every job.", "zipline"),
    icon: ScrollTextIcon,
    group: "manage",
    task: "M3.5",
  },
  {
    id: "settings",
    title: () => __("Settings", "zipline"),
    description: () =>
      __("Storage, speed and what to leave out by default.", "zipline"),
    icon: Settings2Icon,
    group: "manage",
    task: "M3.5",
  },
]

/** A navigation group's heading. */
export function groupLabel(group: RouteGroup): string {
  return group === "migrate"
    ? _x("Migrate", "navigation group", "zipline")
    : _x("Manage", "navigation group", "zipline")
}

export const DEFAULT_ROUTE: RouteId = "overview"

export function findRoute(id: string): Route | undefined {
  return ROUTES.find((route) => route.id === id)
}
