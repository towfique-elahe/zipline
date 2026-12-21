import { useState } from "react"
import { __, _n, _x, sprintf } from "@wordpress/i18n"
import { useQuery } from "@tanstack/react-query"
import {
  AlertCircleIcon,
  AlertTriangleIcon,
  CheckIcon,
  DownloadIcon,
  ScrollTextIcon,
} from "lucide-react"

import { Alert, AlertDescription, AlertTitle } from "@/components/ui/alert"
import { Badge } from "@/components/ui/badge"
import { Button } from "@/components/ui/button"
import {
  Card,
  CardAction,
  CardContent,
  CardDescription,
  CardHeader,
  CardTitle,
} from "@/components/ui/card"
import {
  Empty,
  EmptyDescription,
  EmptyHeader,
  EmptyMedia,
  EmptyTitle,
} from "@/components/ui/empty"
import { Field, FieldLabel } from "@/components/ui/field"
import {
  Select,
  SelectContent,
  SelectGroup,
  SelectItem,
  SelectTrigger,
  SelectValue,
} from "@/components/ui/select"
import { Skeleton } from "@/components/ui/skeleton"
import { ToggleGroup, ToggleGroupItem } from "@/components/ui/toggle-group"
import { formatNumber, formatRelativeTime } from "@/lib/format"
import {
  isFinished,
  jobLog,
  listJobs,
  type Job,
  type JobLogEntry,
} from "@/lib/jobs"
import { locale } from "@/lib/locale"
import { replaceHashParam, useHashParam } from "@/lib/router"
import { cn } from "@/lib/utils"

const JOBS_KEY = ["jobs"] as const

/** Most log lines shown (and downloaded). */
const LINES = 2000

type Level = "all" | "warning" | "error"

function typeLabel(type: Job["type"]): string {
  switch (type) {
    case "export":
      return _x("Export", "job type", "zipline")
    case "import":
      return _x("Import", "job type", "zipline")
    case "check":
      return _x("Check", "job type", "zipline")
    case "rollback":
      return _x("Rollback", "job type", "zipline")
    case "push":
      return _x("Push", "job type", "zipline")
    case "pull":
      return _x("Pull", "job type", "zipline")
    case "undo_push":
      return _x("Undo push", "job type", "zipline")
  }
}

/** The log card's title: whole phrases, so each can be translated. */
function logTitle(type: Job["type"]): string {
  switch (type) {
    case "export":
      return __("Export log", "zipline")
    case "import":
      return __("Import log", "zipline")
    case "check":
      return __("Check log", "zipline")
    case "rollback":
      return __("Rollback log", "zipline")
    case "push":
      return __("Push log", "zipline")
    case "pull":
      return __("Pull log", "zipline")
    case "undo_push":
      return __("Undo push log", "zipline")
  }
}

const jobLabel = (job: Job) =>
  sprintf(
    /* translators: 1, 2, 3: three short facts shown side by side, such as a time, a count and a job ID. Keep the separators or use your language’s. */
    __("%1$s · %2$s · %3$s", "zipline"),
    typeLabel(job.type),
    formatRelativeTime(job.created),
    job.id
  )

/**
 * Every job's step-by-step log: pick a job, filter to warnings or errors,
 * download it as text. A running job's log updates as it goes.
 */
export function Logs() {
  const jobs = useQuery({ queryKey: JOBS_KEY, queryFn: () => listJobs(100) })
  const asked = useHashParam("job")

  if (jobs.isPending) {
    return <Skeleton className="h-96 rounded-2xl bg-card" />
  }

  if (jobs.isError) {
    return (
      <Alert variant="destructive">
        <AlertCircleIcon />
        <AlertTitle>{__("Couldn’t load the jobs", "zipline")}</AlertTitle>
        <AlertDescription>
          <p>{jobs.error.message}</p>
          <Button variant="outline" size="sm" onClick={() => jobs.refetch()}>
            {__("Try again", "zipline")}
          </Button>
        </AlertDescription>
      </Alert>
    )
  }

  if (jobs.data.length === 0) {
    return (
      <Card>
        <CardContent>
          <Empty>
            <EmptyHeader>
              <EmptyMedia variant="icon">
                <ScrollTextIcon />
              </EmptyMedia>
              <EmptyTitle>{__("No logs yet", "zipline")}</EmptyTitle>
              <EmptyDescription>
                {__(
                  "Every export, import, push, pull and rollback keeps a log here.",
                  "zipline"
                )}
              </EmptyDescription>
            </EmptyHeader>
          </Empty>
        </CardContent>
      </Card>
    )
  }

  const job = jobs.data.find((item) => item.id === asked) ?? jobs.data[0]

  return (
    <div className="flex flex-col gap-6">
      <Card>
        <CardContent>
          <Field>
            <FieldLabel htmlFor="zipline-log-job">
              {__("Job", "zipline")}
            </FieldLabel>
            <Select
              items={Object.fromEntries(
                jobs.data.map((item) => [item.id, jobLabel(item)])
              )}
              value={job.id}
              onValueChange={(value) =>
                replaceHashParam("job", value as string)
              }
            >
              <SelectTrigger id="zipline-log-job" className="w-full">
                <SelectValue />
              </SelectTrigger>
              <SelectContent>
                <SelectGroup>
                  {jobs.data.map((item) => (
                    <SelectItem key={item.id} value={item.id}>
                      {jobLabel(item)}
                    </SelectItem>
                  ))}
                </SelectGroup>
              </SelectContent>
            </Select>
          </Field>
        </CardContent>
      </Card>

      <JobLog key={job.id} job={job} />
    </div>
  )
}

function JobLog({ job }: { job: Job }) {
  const [level, setLevel] = useState<Level>("all")
  const running = !isFinished(job)
  const log = useQuery({
    queryKey: ["job-log", job.id],
    queryFn: () => jobLog(job.id, LINES),
    refetchInterval: running ? 2000 : false,
  })

  const entries = (log.data ?? []).filter(
    (entry) =>
      level === "all" ||
      entry.level === "error" ||
      (level === "warning" && entry.level === "warning")
  )
  const warnings = (log.data ?? []).filter(
    (entry) => entry.level === "warning"
  ).length
  const errors = (log.data ?? []).filter(
    (entry) => entry.level === "error"
  ).length

  const download = () => {
    const text = (log.data ?? []).map(asText).join("\n") + "\n"
    const link = document.createElement("a")

    link.href = URL.createObjectURL(new Blob([text], { type: "text/plain" }))
    link.download = `zipline-${job.id}.log`
    link.click()
    URL.revokeObjectURL(link.href)
  }

  return (
    <Card>
      <CardHeader>
        <CardTitle className="flex flex-wrap items-center gap-2">
          {logTitle(job.type)}
          {running && (
            <Badge variant="secondary">{_x("Live", "status", "zipline")}</Badge>
          )}
        </CardTitle>
        <CardDescription>
          {log.data
            ? sprintf(
                /* translators: 1: the job's ID, 2: when the job started, such as "3 minutes ago", 3: a count of warnings, such as "2 warnings", 4: a count of errors, such as "1 error". */
                __("%1$s · started %2$s · %3$s, %4$s", "zipline"),
                job.id,
                formatRelativeTime(job.created),
                sprintf(
                  /* translators: %s: a number of warnings. */
                  _n("%s warning", "%s warnings", warnings, "zipline"),
                  formatNumber(warnings)
                ),
                sprintf(
                  /* translators: %s: a number of errors. */
                  _n("%s error", "%s errors", errors, "zipline"),
                  formatNumber(errors)
                )
              )
            : sprintf(
                /* translators: 1: the job's ID, 2: when the job started, such as "3 minutes ago". */
                __("%1$s · started %2$s", "zipline"),
                job.id,
                formatRelativeTime(job.created)
              )}
        </CardDescription>
        <CardAction>
          <Button
            variant="outline"
            size="sm"
            disabled={!log.data?.length}
            onClick={download}
          >
            <DownloadIcon data-icon="inline-start" />
            {_x("Download", "verb", "zipline")}
          </Button>
        </CardAction>
      </CardHeader>
      <CardContent className="flex flex-col gap-4">
        <ToggleGroup
          value={[level]}
          onValueChange={(value) => value[0] && setLevel(value[0] as Level)}
          variant="outline"
          size="sm"
          aria-label={_x("Show", "filter log lines", "zipline")}
        >
          <ToggleGroupItem value="all">
            {__("Everything", "zipline")}
          </ToggleGroupItem>
          <ToggleGroupItem value="warning">
            {__("Warnings and errors", "zipline")}
          </ToggleGroupItem>
          <ToggleGroupItem value="error">
            {__("Errors", "zipline")}
          </ToggleGroupItem>
        </ToggleGroup>

        {log.isPending ? (
          <Skeleton className="h-64 w-full" />
        ) : log.isError ? (
          <Alert variant="destructive">
            <AlertCircleIcon />
            <AlertTitle>{__("Couldn’t load the log", "zipline")}</AlertTitle>
            <AlertDescription>{log.error.message}</AlertDescription>
          </Alert>
        ) : entries.length === 0 ? (
          <p className="text-sm text-muted-foreground">
            {level === "all"
              ? __("This log is empty.", "zipline")
              : __("Nothing to show here.", "zipline")}
          </p>
        ) : (
          <ol className="flex flex-col gap-1.5 font-mono text-xs">
            {entries.map((entry, index) => (
              <li key={index} className="flex items-start gap-2">
                <LevelIcon level={entry.level} />
                <span className="shrink-0 text-muted-foreground tabular-nums">
                  {entry.time === null
                    ? "        "
                    : new Date(entry.time * 1000).toLocaleTimeString(locale())}
                </span>
                <span
                  className={cn(
                    "min-w-0 break-words",
                    entry.level === "error" && "text-destructive"
                  )}
                >
                  {entry.message}
                </span>
              </li>
            ))}
          </ol>
        )}
      </CardContent>
    </Card>
  )
}

function LevelIcon({ level }: { level: JobLogEntry["level"] }) {
  if (level === "info") {
    return (
      <CheckIcon className="mt-px size-3.5 shrink-0 text-muted-foreground" />
    )
  }

  return (
    <AlertTriangleIcon
      className={cn(
        "mt-px size-3.5 shrink-0",
        level === "error" && "text-destructive"
      )}
    />
  )
}

function asText(entry: JobLogEntry): string {
  const time =
    entry.time === null ? "" : new Date(entry.time * 1000).toISOString()

  return `${time} ${entry.level.toUpperCase().padEnd(7)} ${entry.message}`.trim()
}
