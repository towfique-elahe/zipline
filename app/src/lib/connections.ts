import { __ } from "@wordpress/i18n"

import type { ServerCheck } from "@/hooks/use-site"
import { apiFetch } from "@/lib/api"

/** This site's own connection key (see src/Rest/ConnectionKeyController.php). */
export type SiteKeyStatus = {
  exists: boolean
  id: string | null
  api: string | null
  created: number | null
  /** Unix time, or null when it never expires. */
  expires: number | null
  expired: boolean
}

/** Only in the answer that creates a key: the key itself, shown once. */
export type CreatedSiteKey = SiteKeyStatus & { key: string }

/** Lifetimes the server accepts, in seconds (0: never expires). */
export function keyLifetimes(): { seconds: number; label: string }[] {
  return [
    { seconds: 0, label: __("Never expires", "zipline") },
    { seconds: 3600, label: __("Expires in 1 hour", "zipline") },
    { seconds: 86400, label: __("Expires in 1 day", "zipline") },
    { seconds: 604800, label: __("Expires in 7 days", "zipline") },
    { seconds: 2592000, label: __("Expires in 30 days", "zipline") },
  ]
}

export const SITE_KEY_KEY = ["connection-key"] as const
export const CONNECTIONS_KEY = ["connections"] as const

export function getSiteKey(): Promise<SiteKeyStatus> {
  return apiFetch<SiteKeyStatus>("connection-key")
}

export function createSiteKey(expiresIn: number): Promise<CreatedSiteKey> {
  return apiFetch<CreatedSiteKey>("connection-key", {
    method: "POST",
    body: JSON.stringify({ expires_in: expiresIn }),
  })
}

export function revokeSiteKey(): Promise<SiteKeyStatus> {
  return apiFetch<SiteKeyStatus>("connection-key", { method: "DELETE" })
}

/** What the last handshake said about the other site. */
export type RemoteSite = {
  name: string
  home: string
  engine: string
  zipline: string
  wordpress: string
  php: string
}

/** A site this one connects to (see src/Remote/Connections.php). Never the key. */
export type Connection = {
  id: string
  label: string
  api: string
  keyId: string
  expires: number | null
  /** Whether the connection is encrypted (https). */
  secure: boolean
  added: number
  checked: number
  site: Partial<RemoteSite>
}

/** A fresh handshake, as POST /connections and GET /connections/{id} add it. */
export type Handshake = {
  site: { name: string; home: string; siteurl: string; api: string } | null
  zipline: string | null
  wordpress: string | null
  php: string | null
  engine: { type: "sqlite" | "mysql" | "mariadb"; label: string } | null
  multisite: boolean | null
  storage: { ready: boolean; free: number | null } | null
  limits: {
    upload_chunk: number
    download_chunk: number
    slice_seconds: number
    max_execution_time: number
    memory_limit: string
  } | null
  /** A job in progress there, which blocks a push or pull. */
  job: { id: string; type: string; origin: "local" | "remote" } | null
  /** What may stop or slow a move on that server. */
  checks?: ServerCheck[]
  /** Seconds the other site's clock is ahead of this one. */
  clockOffset: number
}

export type CheckedConnection = Connection & { handshake: Handshake }

export function listConnections(): Promise<Connection[]> {
  return apiFetch<Connection[]>("connections")
}

/** Checks a pasted key with a handshake and saves the connection. */
export function addConnection(
  key: string,
  label = ""
): Promise<CheckedConnection> {
  return apiFetch<CheckedConnection>("connections", {
    method: "POST",
    body: JSON.stringify({ key, label }),
  })
}

/** Shakes hands again: is the other site there, and ready? */
export function checkConnection(id: string): Promise<CheckedConnection> {
  return apiFetch<CheckedConnection>(`connections/${id}`)
}

export async function removeConnection(id: string): Promise<void> {
  await apiFetch(`connections/${id}`, { method: "DELETE" })
}

/** A connection's name for people. */
export function connectionName(connection: Connection): string {
  return connection.label || connection.site.name || host(connection.api)
}

export function host(url: string): string {
  try {
    return new URL(url).host
  } catch {
    return url
  }
}

/**
 * Whether a handshake error means the other site can't be reached as a
 * Zipline site at all (a firewall, password protection, the plugin missing),
 * so moving the site by file is the way forward.
 */
export function needsFileFallback(code: string): boolean {
  return [
    "zipline_remote_unreachable",
    "zipline_remote_unexpected",
    "zipline_remote_unsigned_answer",
    "zipline_remote_missing",
    "zipline_remote_moved",
    "zipline_remote_protocol",
  ].includes(code)
}
