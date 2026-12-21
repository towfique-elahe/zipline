import { useEffect, useRef, useState } from "react"
import { __, _n, _x, sprintf } from "@wordpress/i18n"
import {
  AlertTriangleIcon,
  CheckIcon,
  CircleIcon,
  InfoIcon,
  RotateCwIcon,
  WifiOffIcon,
  XIcon,
} from "lucide-react"

import {
  AlertDialog,
  AlertDialogAction,
  AlertDialogCancel,
  AlertDialogContent,
  AlertDialogDescription,
  AlertDialogFooter,
  AlertDialogHeader,
  AlertDialogTitle,
  AlertDialogTrigger,
} from "@/components/ui/alert-dialog"
import { Badge } from "@/components/ui/badge"
import { Button } from "@/components/ui/button"
import {
  Card,
  CardAction,
  CardContent,
  CardDescription,
  CardFooter,
  CardHeader,
  CardTitle,
} from "@/components/ui/card"
import { Progress } from "@/components/ui/progress"
import { Spinner } from "@/components/ui/spinner"
import type { Connection } from "@/hooks/use-job-runner"
import { formatDuration, formatNumber, formatTimeLeft } from "@/lib/format"
import {
  retryNotice,
  secondsLeft,
  stepLabel,
  stepStates,
  weightedProgress,
  type StepState,
} from "@/lib/job-steps"
import type { Job, JobLogEntry, JobStatus } from "@/lib/jobs"
import { locale } from "@/lib/locale"
import { cn } from "@/lib/utils"

/** Current time in seconds, updated every second while `live`. */
function useNow(live: boolean): number {
  const [now, setNow] = useState(() => Date.now() / 1000)

  useEffect(() => {
    if (!live) {
      return
    }

    const timer = window.setInterval(() => setNow(Date.now() / 1000), 1000)

    return () => window.clearInterval(timer)
  }, [live])

  return now
}

function statusBadge(status: JobStatus): {
  label: string
  variant: "default" | "secondary" | "destructive"
} {
  switch (status) {
    case "queued":
      return {
        label: _x("Starting", "status", "zipline"),
        variant: "secondary",
      }
    case "running":
      return {
        label: _x("In progress", "status", "zipline"),
        variant: "secondary",
      }
    case "done":
      return { label: _x("Done", "status", "zipline"), variant: "default" }
    case "failed":
      return {
        label: _x("Failed", "status", "zipline"),
        variant: "destructive",
      }
    case "cancelled":
      return {
        label: _x("Cancelled", "status", "zipline"),
        variant: "secondary",
      }
  }
}

function connectionNotice(connection: Exclude<Connection, "ok">): string {
  switch (connection) {
    case "waiting":
      return __(
        "Another tab or request is working on this job. Following along until it finishes.",
        "zipline"
      )
    case "stalled":
      return __(
        "The request working on this job hasn’t saved any progress for over 3 minutes and may be stuck. Zipline takes over as soon as the server ends it. If this lasts, ask your host to restart PHP.",
        "zipline"
      )
    case "retrying":
      return __(
        "The last request didn’t get through. Trying again shortly…",
        "zipline"
      )
    case "lost":
      return __(
        "Zipline lost contact with the server. Nothing is lost: the job continues from where it stopped.",
        "zipline"
      )
  }
}

/**
 * A job's live progress: overall bar with elapsed time and time left, and
 * each step with its state.
 */
export function JobProgress({
  job,
  title,
  connection,
  retryAt = null,
  onCancel,
  onRetry,
  cancelLabel,
  cancelTitle,
  cancelDescription,
}: {
  job: Job
  title: string
  connection: Connection
  /** When the pause before retrying a failed step ends (ms), if pausing. */
  retryAt?: number | null
  onCancel?: () => Promise<void>
  onRetry?: () => void
  cancelLabel?: string
  /** The cancel dialog's question, such as "Cancel the export?". */
  cancelTitle?: string
  cancelDescription?: string
}) {
  const finished =
    job.status === "done" ||
    job.status === "failed" ||
    job.status === "cancelled"
  const now = useNow(!finished)
  const [cancelling, setCancelling] = useState(false)

  const progress = job.status === "done" ? 1 : weightedProgress(job)
  const elapsed = (job.finished ?? now) - job.created
  const left = finished ? null : secondsLeft(progress, elapsed)
  const status = statusBadge(job.status)
  const cancelText = cancelLabel ?? _x("Cancel", "verb", "zipline")

  const cancel = async () => {
    if (!onCancel) {
      return
    }
    setCancelling(true)
    try {
      await onCancel()
    } finally {
      setCancelling(false)
    }
  }

  return (
    <Card>
      <CardHeader>
        <CardTitle>{title}</CardTitle>
        <CardDescription className="truncate" aria-live="polite">
          {job.message || __("Getting ready…", "zipline")}
        </CardDescription>
        <CardAction>
          <Badge variant={status.variant}>
            {!finished && <Spinner data-icon="inline-start" />}
            {status.label}
          </Badge>
        </CardAction>
      </CardHeader>

      <CardContent className="flex flex-col gap-6">
        <div className="flex flex-col gap-2">
          <div className="flex items-baseline justify-between gap-4">
            <span className="font-heading text-4xl font-medium tabular-nums">
              {sprintf(
                /* translators: %s: a percentage number, such as 42. */
                __("%s%%", "zipline"),
                formatNumber(Math.floor(progress * 100))
              )}
            </span>
            <span className="text-sm text-muted-foreground tabular-nums">
              {left === null
                ? formatDuration(elapsed)
                : sprintf(
                    /* translators: 1, 2: two short facts shown side by side, such as a size and a time. Keep the separator or use your language’s. */
                    __("%1$s · %2$s", "zipline"),
                    formatDuration(elapsed),
                    formatTimeLeft(left)
                  )}
            </span>
          </div>
          <Progress
            value={Math.round(progress * 1000) / 10}
            aria-label={__("Overall progress", "zipline")}
          />
        </div>

        <ol className="flex flex-col gap-3">
          {stepStates(job).map(({ name, state }) => (
            <li key={name} className="flex items-center gap-3">
              <StepIcon state={state} />
              <span
                className={cn(
                  "text-sm",
                  state === "pending" && "text-muted-foreground",
                  state === "active" && "font-medium"
                )}
              >
                {stepLabel(name)}
              </span>
            </li>
          ))}
        </ol>

        {job.retry && !finished && (
          <p
            className="flex items-start gap-2 text-sm text-muted-foreground"
            aria-live="polite"
          >
            <RotateCwIcon className="mt-0.5 size-4 shrink-0" />
            {retryNotice(job.retry, retryAt, now)}
          </p>
        )}

        {connection !== "ok" && !finished && (
          <p className="flex items-start gap-2 text-sm text-muted-foreground">
            {connection === "waiting" ? (
              <InfoIcon className="mt-0.5 size-4 shrink-0" />
            ) : connection === "stalled" ? (
              <AlertTriangleIcon className="mt-0.5 size-4 shrink-0" />
            ) : (
              <WifiOffIcon className="mt-0.5 size-4 shrink-0" />
            )}
            {connectionNotice(connection)}
          </p>
        )}
      </CardContent>

      {!finished && (onCancel || connection === "lost") && (
        <CardFooter className="justify-end gap-2">
          {connection === "lost" && onRetry && (
            <Button onClick={onRetry}>
              {_x("Continue", "verb", "zipline")}
            </Button>
          )}
          {onCancel && (
            <AlertDialog>
              <AlertDialogTrigger
                render={
                  <Button variant="outline" disabled={cancelling}>
                    {cancelling && <Spinner data-icon="inline-start" />}
                    {cancelling ? __("Cancelling…", "zipline") : cancelText}
                  </Button>
                }
              />
              <AlertDialogContent>
                <AlertDialogHeader>
                  <AlertDialogTitle>
                    {cancelTitle ?? __("Cancel this job?", "zipline")}
                  </AlertDialogTitle>
                  {cancelDescription && (
                    <AlertDialogDescription>
                      {cancelDescription}
                    </AlertDialogDescription>
                  )}
                </AlertDialogHeader>
                <AlertDialogFooter>
                  <AlertDialogCancel>
                    {__("Keep going", "zipline")}
                  </AlertDialogCancel>
                  <AlertDialogAction variant="destructive" onClick={cancel}>
                    {cancelText}
                  </AlertDialogAction>
                </AlertDialogFooter>
              </AlertDialogContent>
            </AlertDialog>
          )}
        </CardFooter>
      )}
    </Card>
  )
}

function StepIcon({ state }: { state: StepState }) {
  const base = "flex size-6 shrink-0 items-center justify-center rounded-full"

  switch (state) {
    case "done":
      return (
        <span className={cn(base, "bg-primary text-primary-foreground")}>
          <CheckIcon className="size-3.5" />
          <span className="sr-only">{__("Done:", "zipline")}</span>
        </span>
      )
    case "active":
      return (
        <span className={cn(base, "bg-muted")}>
          <Spinner className="size-3.5" />
        </span>
      )
    case "failed":
      return (
        <span className={cn(base, "bg-destructive/10 text-destructive")}>
          <XIcon className="size-3.5" />
          <span className="sr-only">{__("Failed:", "zipline")}</span>
        </span>
      )
    default:
      return (
        <span className={cn(base, "text-muted-foreground")}>
          <CircleIcon className="size-3.5" />
          <span className="sr-only">{__("Not started:", "zipline")}</span>
        </span>
      )
  }
}

/** The job's recent log lines, newest last; warnings and errors stand out. */
export function JobActivity({ log }: { log: JobLogEntry[] }) {
  const warnings = log.filter((entry) => entry.level !== "info").length
  const list = useRef<HTMLOListElement>(null)

  // Keep the newest line in view as the job goes on.
  useEffect(() => {
    list.current?.scrollTo({ top: list.current.scrollHeight })
  }, [log.length])

  return (
    <Card>
      <CardHeader>
        <CardTitle>{__("Activity", "zipline")}</CardTitle>
        <CardDescription>
          {warnings > 0
            ? sprintf(
                /* translators: %s: a number of warnings. */
                _n(
                  "%s warning so far",
                  "%s warnings so far",
                  warnings,
                  "zipline"
                ),
                formatNumber(warnings)
              )
            : __("What Zipline has done so far", "zipline")}
        </CardDescription>
      </CardHeader>
      <CardContent>
        {log.length === 0 ? (
          <p className="text-sm text-muted-foreground">
            {__("Nothing yet.", "zipline")}
          </p>
        ) : (
          <ol
            ref={list}
            className="flex max-h-96 flex-col gap-2 overflow-y-auto text-sm"
          >
            {log.map((entry, index) => (
              <li key={index} className="flex items-start gap-2">
                {entry.level === "info" ? (
                  <CheckIcon className="mt-0.5 size-4 shrink-0 text-muted-foreground" />
                ) : (
                  <AlertTriangleIcon
                    className={cn(
                      "mt-0.5 size-4 shrink-0",
                      entry.level === "error" && "text-destructive"
                    )}
                  />
                )}
                <span
                  className={cn(
                    "min-w-0 break-words",
                    entry.level === "error" && "text-destructive"
                  )}
                >
                  {entry.message}
                </span>
                {entry.time !== null && (
                  <time
                    className="ml-auto shrink-0 text-xs text-muted-foreground tabular-nums"
                    dateTime={new Date(entry.time * 1000).toISOString()}
                  >
                    {new Date(entry.time * 1000).toLocaleTimeString(locale())}
                  </time>
                )}
              </li>
            ))}
          </ol>
        )}
      </CardContent>
    </Card>
  )
}
