import { apiFetch } from "@/lib/api"

/** Zipline's settings (see src/Support/Settings.php). */
export type Settings = {
  /** Most seconds one request from the admin screen works on a job (5-20). */
  slice_seconds: number
  /** Largest upload chunk in MB (1-64); 0 sizes chunks from the server's limits. */
  upload_chunk_mb: number
  /** Paths every export leaves out unless changed for that export. */
  exclude: string[]
  /** Days to keep finished jobs and their logs; 0 keeps them. */
  keep_jobs_days: number
  /** Import backups to keep, newest first; 0 keeps them all. */
  keep_backups: number
}

/** GET /settings: the settings and the facts they act on. */
export type SettingsInfo = {
  settings: Settings
  defaults: Settings
  storage: {
    path: string
    free: number | null
    archives: { count: number; bytes: number }
    backups: number
    jobs: number
  }
  php: {
    version: string
    max_execution_time: number
    memory_limit: string
    upload_max_filesize: string
    post_max_size: string
    /** Seconds a slice really gets, after PHP's own limit. */
    slice_seconds: number
    /** Bytes per upload chunk, after every limit. */
    upload_chunk: number
  }
}

export const SETTINGS_KEY = ["settings"] as const

export const RANGES: Record<
  Exclude<keyof Settings, "exclude">,
  [number, number]
> = {
  slice_seconds: [5, 20],
  upload_chunk_mb: [0, 64],
  keep_jobs_days: [0, 3650],
  keep_backups: [0, 100],
}

export function getSettings(): Promise<SettingsInfo> {
  return apiFetch<SettingsInfo>("settings")
}

export function saveSettings(
  changes: Partial<Settings>
): Promise<SettingsInfo> {
  return apiFetch<SettingsInfo>("settings", {
    method: "POST",
    body: JSON.stringify(changes),
  })
}

/** Makes every download link handed out so far stop working. */
export async function revokeLinks(): Promise<void> {
  await apiFetch("settings/revoke-links", { method: "POST" })
}
