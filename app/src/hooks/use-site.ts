import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query"

import { apiFetch } from "@/lib/api"

export type SizePartKey = "database" | "media" | "plugins" | "themes"

/** Response of GET /zipline/v1/site (see src/Rest/SiteController.php). */
export type SiteInfo = {
  name: string
  url: string
  wpVersion: string
  phpVersion: string
  environment: string
  multisite: boolean
  theme: string
  plugins: number
  engine: {
    type: "sqlite" | "mysql" | "mariadb"
    name: string
    version: string
    driverVersion: string
    host: string
    label: string
  }
  database: {
    prefix: string
    tables: number
  }
  size: {
    total: number
    complete: boolean
    measuredAt: number
    parts: { key: SizePartKey; bytes: number; files: number }[]
  }
  storage: {
    ready: boolean
  }
}

const SITE_KEY = ["site"] as const

export function useSite() {
  return useQuery({
    queryKey: SITE_KEY,
    queryFn: () => apiFetch<SiteInfo>("site"),
  })
}

/** Measures the site size again, bypassing the 15-minute server cache. */
export function useRefreshSiteSize() {
  const queryClient = useQueryClient()

  return useMutation({
    mutationFn: () =>
      apiFetch<SiteInfo>("site", { params: { refresh: "true" } }),
    onSuccess: (site) => queryClient.setQueryData(SITE_KEY, site),
  })
}
