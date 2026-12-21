import { useEffect } from "react"
import { __, sprintf } from "@wordpress/i18n"

import { AppSidebar } from "@/components/app-sidebar"
import { ServerChecks } from "@/components/server-checks"
import { useSite } from "@/hooks/use-site"
import { SidebarProvider } from "@/components/ui/sidebar"
import { useRoute } from "@/lib/router"
import { Backups } from "@/screens/backups"
import { ComingSoon } from "@/screens/coming-soon"
import { Connections } from "@/screens/connections"
import { Export } from "@/screens/export"
import { Import } from "@/screens/import"
import { Logs } from "@/screens/logs"
import { Overview } from "@/screens/overview"
import { PushPull } from "@/screens/push-pull"
import { Settings } from "@/screens/settings"

// wp-admin's own title, e.g. "Zipline ‹ My Site — WordPress".
const BASE_TITLE = document.title

/**
 * The app shell: dark navigation panel on the left, and a soft canvas on the
 * right where each screen's white cards sit. Sized to the space wp-admin
 * leaves below its toolbar.
 */
export function App() {
  const route = useRoute()
  const site = useSite()
  const blockers = (site.data?.checks ?? []).filter(
    (check) => check.level === "error"
  )

  useEffect(() => {
    document.title = sprintf(
      /* translators: 1: the screen's name, such as Export, 2: wp-admin's own page title. */
      __("%1$s ‹ %2$s", "zipline"),
      route.title(),
      BASE_TITLE
    )
  }, [route])

  return (
    <SidebarProvider className="min-h-0 gap-3 bg-background p-3 max-md:flex-col md:h-[calc(100svh-var(--wp-admin--admin-bar--height,0px))]">
      <AppSidebar active={route} />

      <main className="min-w-0 flex-1 overflow-y-auto rounded-3xl bg-muted p-4 md:p-8">
        <div className="mx-auto flex max-w-6xl flex-col gap-6">
          <header className="flex flex-col gap-1">
            <h1 className="font-heading text-2xl font-medium">
              {route.title()}
            </h1>
            <p className="text-sm text-muted-foreground">
              {route.description()}
            </p>
          </header>

          {route.id !== "overview" && <ServerChecks checks={blockers} />}

          {route.id === "overview" ? (
            <Overview />
          ) : route.id === "export" ? (
            <Export />
          ) : route.id === "import" ? (
            <Import />
          ) : route.id === "push-pull" ? (
            <PushPull />
          ) : route.id === "connections" ? (
            <Connections />
          ) : route.id === "backups" ? (
            <Backups />
          ) : route.id === "logs" ? (
            <Logs />
          ) : route.id === "settings" ? (
            <Settings />
          ) : (
            <ComingSoon route={route} />
          )}
        </div>
      </main>
    </SidebarProvider>
  )
}

export default App
