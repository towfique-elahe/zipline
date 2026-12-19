/**
 * Hash routing: admin.php?page=zipline#/export. The hash keeps wp-admin's own
 * query string untouched and needs no server-side routes.
 */
import { useSyncExternalStore } from "react"

import { DEFAULT_ROUTE, findRoute, type Route, type RouteId } from "@/routes"

function readRoute(): Route {
  const id = window.location.hash.replace(/^#\/?/, "").split(/[/?]/)[0]

  return findRoute(id) ?? findRoute(DEFAULT_ROUTE)!
}

let current = readRoute()

function subscribe(onChange: () => void): () => void {
  const handle = () => {
    current = readRoute()
    onChange()
  }

  window.addEventListener("hashchange", handle)

  return () => window.removeEventListener("hashchange", handle)
}

export function useRoute(): Route {
  return useSyncExternalStore(subscribe, () => current)
}

export function routeHref(id: RouteId): string {
  return `#/${id}`
}
