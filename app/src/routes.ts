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

export type RouteId =
  | "overview"
  | "export"
  | "import"
  | "push-pull"
  | "connections"
  | "backups"
  | "logs"
  | "settings"

export type Route = {
  id: RouteId
  title: string
  description: string
  icon: LucideIcon
  group: "Migrate" | "Manage"
  /** Plan task that builds the real screen (PLAN.md section 13). */
  task: string
}

export const ROUTES: Route[] = [
  {
    id: "overview",
    title: "Overview",
    description: "Your site at a glance, and where to start a move.",
    icon: LayoutGridIcon,
    group: "Migrate",
    task: "M0.6",
  },
  {
    id: "export",
    title: "Export",
    description: "Pack this site into a .zipline file you can import anywhere.",
    icon: DownloadIcon,
    group: "Migrate",
    task: "M2.7",
  },
  {
    id: "import",
    title: "Import",
    description: "Replace this site with one from a .zipline file.",
    icon: UploadIcon,
    group: "Migrate",
    task: "M2.8",
  },
  {
    id: "push-pull",
    title: "Push & Pull",
    description: "Send this site to another Zipline site, or bring one here.",
    icon: ArrowLeftRightIcon,
    group: "Migrate",
    task: "M4.5",
  },
  {
    id: "connections",
    title: "Connections",
    description: "Link this site with others using a connection key.",
    icon: PlugIcon,
    group: "Manage",
    task: "M4.5",
  },
  {
    id: "backups",
    title: "Backups & History",
    description: "Past exports and imports, and backups you can roll back to.",
    icon: HistoryIcon,
    group: "Manage",
    task: "M3.5",
  },
  {
    id: "logs",
    title: "Logs",
    description: "Step-by-step records of every job.",
    icon: ScrollTextIcon,
    group: "Manage",
    task: "M3.5",
  },
  {
    id: "settings",
    title: "Settings",
    description: "Storage, speed and what to leave out by default.",
    icon: Settings2Icon,
    group: "Manage",
    task: "M3.5",
  },
]

export const DEFAULT_ROUTE: RouteId = "overview"

export function findRoute(id: string): Route | undefined {
  return ROUTES.find((route) => route.id === id)
}
