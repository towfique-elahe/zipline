import { MoonIcon, SunIcon, ZapIcon } from "lucide-react"
import { __, sprintf } from "@wordpress/i18n"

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
import { groupLabel, ROUTES, type Route, type RouteGroup } from "@/routes"

const GROUPS: RouteGroup[] = ["migrate", "manage"]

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
            <SidebarGroupLabel>{groupLabel(group)}</SidebarGroupLabel>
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
                        <span>{route.title()}</span>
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
            {sprintf(
              /* translators: 1: Zipline's version number, 2: the author's name. */
              __("v%1$s · by %2$s", "zipline"),
              config.version,
              AUTHOR.name
            )}
          </a>
          <Button
            variant="ghost"
            size="icon-sm"
            aria-label={
              isDark
                ? __("Switch to light mode", "zipline")
                : __("Switch to dark mode", "zipline")
            }
            onClick={() => setTheme(isDark ? "light" : "dark")}
          >
            {isDark ? <SunIcon /> : <MoonIcon />}
          </Button>
        </div>
      </SidebarFooter>
    </Sidebar>
  )
}
