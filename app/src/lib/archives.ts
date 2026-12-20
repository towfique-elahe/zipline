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
