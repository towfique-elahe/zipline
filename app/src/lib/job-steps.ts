/**
 * What each job step is called on screen, and roughly how much of the job's
 * time it takes. The server counts every step as an equal share of
 * progress; packing files takes far longer than writing the manifest, so the
 * screen re-weights progress to make the bar and the time estimate honest.
 */
export type StepInfo = {
  label: string
  /** Share of a typical job's time, relative to the other steps. */
  weight: number
}

export const STEPS: Record<string, StepInfo> = {
  // Export (src/Jobs/Pipelines.php).
  preflight: { label: "Check the site", weight: 1 },
  scan: { label: "Find files", weight: 4 },
  database: { label: "Export the database", weight: 15 },
  archive: { label: "Pack files", weight: 75 },
  manifest: { label: "Finish the archive", weight: 5 },
  // Import.
  validate: { label: "Check the archive", weight: 3 },
  unpack: { label: "Unpack the database", weight: 4 },
  import: { label: "Import the database", weight: 25 },
  rewrite: { label: "Update addresses", weight: 10 },
  verify: { label: "Check the data", weight: 3 },
  files: { label: "Write files", weight: 45 },
  swap: { label: "Switch to the new database", weight: 5 },
  finish: { label: "Clean up", weight: 5 },
  // Check (a dry-run import, from the command line).
  discard: { label: "Discard the trial import", weight: 2 },
  // Rollback.
  restore_files: { label: "Put files back", weight: 60 },
  restore_database: { label: "Restore the database", weight: 30 },
  finish_rollback: { label: "Clean up", weight: 10 },
  // Push, pull and undoing a push: the other site's work is followed from here.
  connect: { label: "Connect to the other site", weight: 1 },
  upload: { label: "Send the archive", weight: 40 },
  remote_import: { label: "Import on the other site", weight: 60 },
  finish_push: { label: "Clean up", weight: 1 },
  remote_export: { label: "Export the other site", weight: 60 },
  download: { label: "Download the archive", weight: 40 },
  finish_pull: { label: "Clean up", weight: 1 },
  remote_rollback: { label: "Roll back the other site", weight: 50 },
}

export function stepLabel(name: string): string {
  return STEPS[name]?.label ?? name
}

type JobProgress = {
  steps: string[]
  step: string | null
  progress: number
}

/**
 * The job's progress weighted by how long each step usually takes, 0 to 1.
 * The server reports (finished steps + share of the current step) / steps.
 */
export function weightedProgress(job: JobProgress): number {
  const count = job.steps.length

  if (count === 0 || job.step === null) {
    return Math.min(1, Math.max(0, job.progress))
  }

  const index = Math.max(0, job.steps.indexOf(job.step))
  const within = Math.min(1, Math.max(0, job.progress * count - index))
  const weights = job.steps.map((name) => STEPS[name]?.weight ?? 1)
  const total = weights.reduce((sum, weight) => sum + weight, 0)
  const done = weights.slice(0, index).reduce((sum, weight) => sum + weight, 0)

  return Math.min(1, (done + weights[index] * within) / total)
}

/**
 * Seconds left, from how fast the job has gone so far; null while there is
 * too little to go on (the first seconds, or the first few per cent).
 */
export function secondsLeft(progress: number, elapsed: number): number | null {
  if (progress <= 0.03 || progress >= 1 || elapsed < 5) {
    return null
  }

  return (elapsed * (1 - progress)) / progress
}

export type StepState = "done" | "active" | "pending" | "failed"

/** Each step's state, for a stepper. */
export function stepStates(job: {
  steps: string[]
  step: string | null
  status: string
}): { name: string; state: StepState }[] {
  const active =
    job.step === null ? job.steps.length : job.steps.indexOf(job.step)
  const stopped = job.status === "failed" || job.status === "cancelled"

  return job.steps.map((name, index) => ({
    name,
    state:
      index < active
        ? "done"
        : index > active
          ? "pending"
          : stopped
            ? job.status === "failed"
              ? "failed"
              : "pending"
            : "active",
  }))
}

/**
 * What happens after a step failed: the server tries it again at a slower
 * pace, after a pause, a few times before giving up.
 */
export function retryNotice(
  retry: { attempt: number; of: number },
  /** When the pause ends (ms), or null when not pausing. */
  retryAt: number | null,
  /** Current time (seconds). */
  now: number
): string {
  const next = `attempt ${retry.attempt + 1} of ${retry.of}`
  const wait = retryAt === null ? 0 : Math.ceil(retryAt / 1000 - now)

  return wait > 0
    ? `That step didn’t finish. Trying again in ${wait} s, at a slower pace (${next}).`
    : `That step didn’t finish. Trying again at a slower pace (${next})…`
}
