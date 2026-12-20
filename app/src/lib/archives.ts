import { apiFetch } from "@/lib/api"

/** An archive in Zipline's storage folder (GET /archives). */
export type ArchiveSummary = {
  name: string
  /** Made by an export on this site, or uploaded to it. */
  origin: "export" | "upload"
  size: number
  modified: number
}

export type SiteFacts = {
  home: string
  wpVersion: string
  phpVersion: string
  engine: { type: string; label: string }
  prefix: string
}

/** What an archive holds and what importing it here changes (GET /archives/{name}). */
export type ArchiveDetails = ArchiveSummary &
  (
    | { importable: false; problem: string }
    | {
        importable: boolean
        problem: string | null
        created: string
        generator: string
        source: SiteFacts & {
          theme: string
          plugins: number
          woocommerce: string | null
        }
        destination: SiteFacts
        database: { tables: number; rows: number }
        files: { count: number; bytes: number }
        warnings: string[]
        replacements: { kind: "url" | "path"; from: string; to: string }[]
      }
  )

export const ARCHIVES_KEY = ["archives"] as const

export function listArchives(): Promise<ArchiveSummary[]> {
  return apiFetch<ArchiveSummary[]>("archives")
}

export function getArchive(name: string): Promise<ArchiveDetails> {
  return apiFetch<ArchiveDetails>(`archives/${encodeURIComponent(name)}`)
}

/** A signed link that downloads an archive without logging in, until it expires. */
export type ArchiveLink = {
  name: string
  url: string
  /** Unix time. */
  expires: number
}

/** Default lifetime of a download link, in seconds (the server's default). */
export const LINK_TTL = 3600

export function createArchiveLink(
  name: string,
  ttl = LINK_TTL
): Promise<ArchiveLink> {
  return apiFetch<ArchiveLink>(`archives/${encodeURIComponent(name)}/link`, {
    method: "POST",
    params: { ttl: String(ttl) },
  })
}

/** Deletes an archive. The server refuses (409) while a job uses it. */
export async function deleteArchive(name: string): Promise<void> {
  await apiFetch(`archives/${encodeURIComponent(name)}`, { method: "DELETE" })
}
