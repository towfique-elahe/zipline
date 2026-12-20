import { useCallback, useEffect, useState } from "react"

import { ApiError } from "@/lib/api"
import {
  cancelJob,
  getJob,
  isFinished,
  jobLog,
  tickJob,
  type Job,
  type JobLogEntry,
} from "@/lib/jobs"

/** Seconds of work per tick: short enough for a lively progress bar. */
const SLICE_SECONDS = 5

/** Failed ticks in a row before the screen stops and asks. */
const MAX_FAILURES = 6

/**
 * - ok: ticking normally
 * - waiting: another tab or request is working on the job; checking back
 * - retrying: a tick failed (network, timeout, server error); retrying soon
 * - lost: too many failures in a row; the user decides when to go on
 */
export type Connection = "ok" | "waiting" | "retrying" | "lost"

const sleep = (ms: number) =>
  new Promise<void>((resolve) => window.setTimeout(resolve, ms))

/**
 * Drives a job from the browser: ticks it until it stops, and keeps its
 * state and log up to date.
 *
 * Every tick saves the job on the server, so nothing is lost when a request
 * dies: a failed tick is simply tried again, with growing pauses. Closing the
 * page pauses the job; opening the screen again resumes it.
 *
 * Give the component that uses this a `key` of the job ID, so a new job
 * starts with fresh state.
 */
export function useJobRunner(id: string) {
  const [job, setJob] = useState<Job | null>(null)
  const [log, setLog] = useState<JobLogEntry[]>([])
  const [connection, setConnection] = useState<Connection>("ok")
  const [lastError, setLastError] = useState<Error | null>(null)
  const [fatal, setFatal] = useState<Error | null>(null)
  const [run, setRun] = useState(0)

  useEffect(() => {
    let active = true

    const refreshLog = () =>
      jobLog(id, 100)
        .then((entries) => active && setLog(entries))
        .catch(() => undefined)

    const loop = async () => {
      let failures = 0
      let current: Job | null = null

      while (active) {
        try {
          // Show the saved state at once, then tick until the job stops.
          current = current
            ? await tickJob(id, SLICE_SECONDS)
            : await getJob(id)

          if (!active) {
            return
          }

          failures = 0
          setJob(current)
          setConnection("ok")
          setLastError(null)
          void refreshLog()

          if (isFinished(current)) {
            return
          }
        } catch (error) {
          if (!active) {
            return
          }

          if (error instanceof ApiError && error.code === "zipline_job_busy") {
            setConnection("waiting")
            getJob(id)
              .then((latest) => active && setJob(latest))
              .catch(() => undefined)
            await sleep(2000)
            continue
          }

          // No access (logged out without a token) or no such job: retrying
          // cannot help.
          if (
            error instanceof ApiError &&
            [401, 403, 404].includes(error.status)
          ) {
            setFatal(error)
            return
          }

          failures += 1
          setLastError(
            error instanceof Error ? error : new Error(String(error))
          )

          if (failures >= MAX_FAILURES) {
            setConnection("lost")
            return
          }

          setConnection("retrying")
          await sleep(Math.min(1000 * 2 ** failures, 20000))
        }
      }
    }

    void loop()

    return () => {
      active = false
    }
  }, [id, run])

  const running = job !== null && !isFinished(job) && connection !== "lost"

  // Leaving the page pauses the job; say so before the browser closes it.
  useEffect(() => {
    if (!running) {
      return
    }

    const warn = (event: BeforeUnloadEvent) => {
      event.preventDefault()
    }

    window.addEventListener("beforeunload", warn)

    return () => window.removeEventListener("beforeunload", warn)
  }, [running])

  const retry = useCallback(() => {
    setConnection("ok")
    setFatal(null)
    setRun((value) => value + 1)
  }, [])

  /** Asks the server to cancel; the running tick stops at its next save. */
  const cancel = useCallback(async () => {
    const latest = await cancelJob(id)
    setJob(latest)

    if (isFinished(latest)) {
      void jobLog(id, 100).then(setLog, () => undefined)
    }
  }, [id])

  return { job, log, connection, lastError, fatal, running, retry, cancel }
}
