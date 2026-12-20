import { apiFetch, apiUrl } from "@/lib/api"
import { config } from "@/lib/config"

/** Job types and statuses, as src/Jobs/Pipelines.php and Job.php define them. */
export type JobType =
  "export" | "import" | "check" | "rollback" | "push" | "pull" | "undo_push"
export type JobStatus = "queued" | "running" | "done" | "failed" | "cancelled"

export type ExportResult = {
  archive: { name: string; size: number } | null
}

export type ImportResult = {
  archive: string
  source: string | null
  files: number | null
  bytes: number | null
  warnings: string[]
  /** Once true, the site runs on the imported users: everyone logs in again. */
  swapped: boolean
  backup: string | null
  /** Files the import replaced (kept for rollback) and added. */
  replaced: number
  added: number
}

export type RollbackResult = {
  backup: string
  /** Files put back and files removed so far. */
  restored: number
  removed: number
  /** Whether the database from before the import is live again. */
  database: boolean
}

/** The other site in a push, pull or undo_push. */
export type RemoteInfo = { home: string; name: string; engine: string }

export type PushResult = {
  connection: string
  remote: RemoteInfo | null
  /** The archive here, while it exists (after a failed push, to download instead). */
  archive: { name: string; size: number } | null
  /** Bytes sent so far. */
  sent: number
  /** The import job on the other site. */
  remoteJob: string | null
  swapped: boolean
  backup: string | null
  warnings: string[]
  done: boolean
}

export type PullResult = Omit<ImportResult, "archive"> & {
  connection: string
  remote: RemoteInfo | null
  remoteJob: string | null
  downloaded: number
  size: number | null
  kept: boolean
  archive: string
}

/** A job as GET /jobs/{id} returns it. */
export type Job = {
  id: string
  type: JobType
  status: JobStatus
  step: string | null
  steps: string[]
  progress: number
  message: string
  error: string | null
  created: number
  updated: number
  finished: number | null
  /**
   * Set while the current step waits to be tried again after it failed (or
   * its request was killed): the attempt that failed, the most allowed, and
   * seconds until the next. Each retry runs at a slower pace.
   */
  retry: { attempt: number; of: number; in: number } | null
  /** Started here, or by another site over a connection key. */
  origin?: "local" | "remote"
  /** `archive` is the export's (or a push's) archive; imports and pulls name theirs as a string. */
  result: Partial<
    ExportResult &
      Omit<ImportResult, "archive"> &
      RollbackResult &
      Omit<PushResult, "archive"> &
      Omit<PullResult, "archive">
  >
}

export type ExportOptions = {
  exclude?: string[]
  skip_media?: boolean
  skip_inactive_plugins?: boolean
  skip_inactive_themes?: boolean
  skip_spam?: boolean
  skip_revisions?: boolean
  skip_transients?: boolean
}

export type ImportOptions = {
  /** File name of an archive in Zipline's storage folder. */
  archive: string
  /** Must be true: the import replaces the database and overwrites files. */
  confirm: true
  replace_guids?: boolean
}

/** A push or pull: export choices apply to the site being sent. */
export type RemoteJobOptions = ExportOptions & {
  /** A connection id from GET /connections. */
  connection: string
  /** Must be true: a push replaces the other site, a pull this one. */
  confirm: true
  replace_guids?: boolean
  /** Keep the archive on this site afterwards. */
  keep_archive?: boolean
}

export type JobLogEntry = {
  time: number | null
  level: "info" | "warning" | "error"
  message: string
}

export function isFinished(job: Pick<Job, "status">): boolean {
  return (
    job.status === "done" ||
    job.status === "failed" ||
    job.status === "cancelled"
  )
}

// Job tokens live for the browser tab, so a reload mid-import can still
// drive the job after the swap has logged the admin out.
const TOKEN_KEY = "zipline:job-token:"

export function saveJobToken(id: string, token: string): void {
  try {
    window.sessionStorage.setItem(TOKEN_KEY + id, token)
  } catch {
    // Storage disabled: the token still lives in memory for this page.
  }
}

export function jobToken(id: string): string | undefined {
  try {
    return window.sessionStorage.getItem(TOKEN_KEY + id) ?? undefined
  } catch {
    return undefined
  }
}

export function forgetJobToken(id: string): void {
  try {
    window.sessionStorage.removeItem(TOKEN_KEY + id)
  } catch {
    // Nothing to forget.
  }
}

export function listJobs(perPage = 20): Promise<Job[]> {
  return apiFetch<Job[]>("jobs", { params: { per_page: String(perPage) } })
}

/** Starts a job and keeps its token for later calls. */
export async function createJob(
  request:
    | { type: "export"; options?: ExportOptions }
    | { type: "import"; options: ImportOptions }
    | { type: "rollback"; options: { backup: string; confirm: true } }
    | { type: "push" | "pull"; options: RemoteJobOptions }
): Promise<Job> {
  const job = await apiFetch<Job & { token: string }>("jobs", {
    method: "POST",
    body: JSON.stringify(request),
  })
  const { token, ...rest } = job

  saveJobToken(rest.id, token)

  return rest
}

// The calls below use the job's token when this tab has one, and the
// admin's cookie and nonce otherwise.
export function getJob(id: string): Promise<Job> {
  return apiFetch<Job>(`jobs/${id}`, { jobToken: jobToken(id) })
}

/**
 * A tick that has not answered after this long is taken for lost. The
 * server works for 20 seconds at most and lets PHP run a minute past that,
 * so only a request the server stopped answering takes longer.
 */
export const TICK_TIMEOUT_MS = 90_000

/**
 * Works on the job for one slice: up to `seconds`, or the server's own limit
 * (about 20 seconds) when that is lower. Gives up after TICK_TIMEOUT_MS.
 */
export function tickJob(id: string, seconds?: number): Promise<Job> {
  return apiFetch<Job>(`jobs/${id}/tick`, {
    method: "POST",
    params: seconds ? { seconds: String(seconds) } : undefined,
    jobToken: jobToken(id),
    signal: AbortSignal.timeout(TICK_TIMEOUT_MS),
  })
}

/**
 * Undoes a finished import: starts a rollback job to the backup the import
 * made, and keeps that job's token. Works with the import's token, so it
 * works after the import logged the administrator out.
 */
export async function undoImport(id: string): Promise<Job> {
  const job = await apiFetch<Job & { token: string }>(`jobs/${id}/undo`, {
    method: "POST",
    jobToken: jobToken(id),
  })
  const { token, ...rest } = job

  saveJobToken(rest.id, token)

  return rest
}

export function cancelJob(id: string): Promise<Job> {
  return apiFetch<Job>(`jobs/${id}/cancel`, {
    method: "POST",
    jobToken: jobToken(id),
  })
}

export function jobLog(id: string, lines = 200): Promise<JobLogEntry[]> {
  return apiFetch<JobLogEntry[]>(`jobs/${id}/log`, {
    params: { lines: String(lines) },
    jobToken: jobToken(id),
  })
}

export async function deleteJob(id: string): Promise<void> {
  await apiFetch(`jobs/${id}`, { method: "DELETE" })
  forgetJobToken(id)
}

/**
 * Link that downloads an archive. A link cannot send headers, so the REST
 * nonce travels as ?_wpnonce=, which WordPress accepts the same way.
 */
export function archiveDownloadUrl(name: string): string {
  return apiUrl(`archives/${encodeURIComponent(name)}/download`, {
    _wpnonce: config.nonce,
  })
}
