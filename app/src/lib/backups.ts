import { apiFetch } from "@/lib/api"

/** A backup an import kept (GET /backups; see src/Support/Backups.php). */
export type Backup = {
  /** Table prefix, such as zlb_ab12cd_. */
  backup: string
  /** When the import made it; null for stray tables without a record. */
  created: number | null
  /** The site that was imported over this one. */
  source: string | null
  tables: number
  job: string | null
  /** The files the import replaced and added; null if it kept none. */
  files: { replaced: number; added: number; bytes: number } | null
  latest: boolean
  /** Only the newest backup, with its tables, can be rolled back to. */
  restorable: boolean
}

export const BACKUPS_KEY = ["backups"] as const

export function listBackups(): Promise<Backup[]> {
  return apiFetch<Backup[]>("backups")
}

/** Deletes a backup's tables, kept files and record. */
export async function deleteBackup(backup: string): Promise<void> {
  await apiFetch(`backups/${encodeURIComponent(backup)}`, { method: "DELETE" })
}
