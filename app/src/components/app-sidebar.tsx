import { MoonIcon, SunIcon, ZapIcon } from "lucide-react"

import { useTheme } from "@/components/theme-provider"
import { Button } from "@/components/ui/button"
import {
  Sidebar,
  SidebarContent,
  SidebarFooter,
  SidebarGroup,
  SidebarGroupContent,
  SidebarGroupLabel,
  SidebarHeader,
  SidebarMenu,
  SidebarMenuButton,
  SidebarMenuItem,
} from "@/components/ui/sidebar"
import { AUTHOR, config } from "@/lib/config"
import { routeHref } from "@/lib/router"
import { ROUTES, type Route } from "@/routes"

const GROUPS = ["Migrate", "Manage"] as const

/**
 * Zipline's navigation: a dark ("inverted") rounded panel, as in the preset's
 * inverted-translucent menu. The `dark` class flips the semantic tokens for
 * everything inside it.
 */
export function AppSidebar({ active }: { active: Route }) {
  const { theme, setTheme } = useTheme()
  const isDark = theme === "dark"

  return (
    <Sidebar
      collapsible="none"
      className="dark h-auto w-full shrink-0 rounded-3xl bg-sidebar/95 backdrop-blur-xl md:h-full md:w-60"
    >
      <SidebarHeader className="p-3">
        <div className="flex items-center gap-3 px-1 py-1">
          <div className="flex size-9 items-center justify-center rounded-xl bg-sidebar-foreground text-sidebar">
            <ZapIcon />
          </div>
          <div className="flex min-w-0 flex-col">
            <span className="font-heading text-base font-medium">Zipline</span>
            <span className="truncate text-xs text-sidebar-foreground/60">
              {config.site.name}
            </span>
          </div>
        </div>
      </SidebarHeader>

      <SidebarContent>
        {GROUPS.map((group) => (
          <SidebarGroup key={group}>
            <SidebarGroupLabel>{group}</SidebarGroupLabel>
            <SidebarGroupContent>
              <SidebarMenu>
                {ROUTES.filter((route) => route.group === group).map(
                  (route) => (
                    <SidebarMenuItem key={route.id}>
                      <SidebarMenuButton
                        isActive={route.id === active.id}
                        render={<a href={routeHref(route.id)} />}
                      >
                        <route.icon />
                        <span>{route.title}</span>
                      </SidebarMenuButton>
                    </SidebarMenuItem>
                  )
                )}
              </SidebarMenu>
            </SidebarGroupContent>
          </SidebarGroup>
        ))}
      </SidebarContent>

      <SidebarFooter className="p-3">
        <div className="flex items-center justify-between gap-2 px-1">
          <a
            href={AUTHOR.url}
            target="_blank"
            rel="noreferrer"
            className="truncate text-xs text-sidebar-foreground/60 hover:text-sidebar-foreground"
          >
            v{config.version} · by {AUTHOR.name}
          </a>
          <Button
            variant="ghost"
            size="icon-sm"
            aria-label={isDark ? "Switch to light mode" : "Switch to dark mode"}
            onClick={() => setTheme(isDark ? "light" : "dark")}
          >
            {isDark ? <SunIcon /> : <MoonIcon />}
          </Button>
        </div>
      </SidebarFooter>
    </Sidebar>
  )
}
