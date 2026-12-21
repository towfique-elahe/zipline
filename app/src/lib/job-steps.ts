import { __, sprintf } from "@wordpress/i18n"

/**
 * Roughly how much of the job's time each step takes. The server counts
 * every step as an equal share of progress; packing files takes far longer
 * than writing the manifest, so the screen re-weights progress to make the
 * bar and the time estimate honest. Each weight is a share of a typical
 * job's time, relative to the other steps.
 */
const STEP_WEIGHTS: Record<string, number> = {
  // Export (src/Jobs/Pipelines.php).
  preflight: 1,
  scan: 4,
  database: 15,
  archive: 75,
  manifest: 5,
  // Import.
  validate: 3,
  unpack: 4,
  import: 25,
  rewrite: 10,
  verify: 3,
  files: 45,
  swap: 5,
  finish: 5,
  // Check (a dry-run import, from the command line).
  discard: 2,
  // Rollback.
  restore_files: 60,
  restore_database: 30,
  finish_rollback: 10,
  // Push, pull and undoing a push: the other site's work is followed from here.
  connect: 1,
  upload: 40,
  remote_import: 60,
  finish_push: 1,
  remote_export: 60,
  download: 40,
  finish_pull: 1,
  remote_rollback: 50,
}

/** What a job step is called on screen; an unknown step keeps its name. */
export function stepLabel(name: string): string {
  switch (name) {
    // Export.
    case "preflight":
      return __("Check the site", "zipline")
    case "scan":
      return __("Find files", "zipline")
    case "database":
      return __("Export the database", "zipline")
    case "archive":
      return __("Pack files", "zipline")
    case "manifest":
      return __("Finish the archive", "zipline")
    // Import.
    case "validate":
      return __("Check the archive", "zipline")
    case "unpack":
      return __("Unpack the database", "zipline")
    case "import":
      return __("Import the database", "zipline")
    case "rewrite":
      return __("Update addresses", "zipline")
    case "verify":
      return __("Check the data", "zipline")
    case "files":
      return __("Write files", "zipline")
    case "swap":
      return __("Switch to the new database", "zipline")
    // Check.
    case "discard":
      return __("Discard the trial import", "zipline")
    // Rollback.
    case "restore_files":
      return __("Put files back", "zipline")
    case "restore_database":
      return __("Restore the database", "zipline")
    // Push, pull and undoing a push.
    case "connect":
      return __("Connect to the other site", "zipline")
    case "upload":
      return __("Send the archive", "zipline")
    case "remote_import":
      return __("Import on the other site", "zipline")
    case "remote_export":
      return __("Export the other site", "zipline")
    case "download":
      return __("Download the archive", "zipline")
    case "remote_rollback":
      return __("Roll back the other site", "zipline")
    case "finish":
    case "finish_rollback":
    case "finish_push":
    case "finish_pull":
      return __("Clean up", "zipline")
    default:
      return name
  }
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
  const weights = job.steps.map((name) => STEP_WEIGHTS[name] ?? 1)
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
  const wait = retryAt === null ? 0 : Math.ceil(retryAt / 1000 - now)

  return wait > 0
    ? sprintf(
        /* translators: 1: seconds until the next attempt, 2: the next attempt's number, 3: the most attempts allowed. */
        __(
          "That step didn’t finish. Trying again in %1$d s, at a slower pace (attempt %2$d of %3$d).",
          "zipline"
        ),
        wait,
        retry.attempt + 1,
        retry.of
      )
    : sprintf(
        /* translators: 1: the next attempt's number, 2: the most attempts allowed. */
        __(
          "That step didn’t finish. Trying again at a slower pace (attempt %1$d of %2$d)…",
          "zipline"
        ),
        retry.attempt + 1,
        retry.of
      )
}
