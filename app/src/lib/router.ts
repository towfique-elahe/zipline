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

function readQuery(): string {
  const hash = window.location.hash
  const start = hash.indexOf("?")

  return start < 0 ? "" : hash.slice(start + 1)
}

function subscribeToHash(onChange: () => void): () => void {
  window.addEventListener("hashchange", onChange)

  return () => window.removeEventListener("hashchange", onChange)
}

/** A parameter of the current screen, as in #/logs?job=export-20261220-1a2b3c. */
export function useHashParam(name: string): string | null {
  const query = useSyncExternalStore(subscribeToHash, readQuery)

  return new URLSearchParams(query).get(name)
}

/** Link to a screen with parameters. */
export function screenHref(
  id: RouteId,
  params: Record<string, string>
): string {
  return `${routeHref(id)}?${new URLSearchParams(params).toString()}`
}

/** Changes a parameter of the current screen without adding a history entry. */
export function replaceHashParam(name: string, value: string | null): void {
  const hash = window.location.hash
  const base = hash.split("?")[0] || routeHref(DEFAULT_ROUTE)
  const params = new URLSearchParams(readQuery())

  if (value === null) {
    params.delete(name)
  } else {
    params.set(name, value)
  }

  const query = params.toString()
  window.history.replaceState(null, "", query ? `${base}?${query}` : base)
  window.dispatchEvent(new HashChangeEvent("hashchange"))
}
