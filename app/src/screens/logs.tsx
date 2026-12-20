import { useState } from "react"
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
import { formatRelativeTime } from "@/lib/format"
import {
  isFinished,
  jobLog,
  listJobs,
  type Job,
  type JobLogEntry,
} from "@/lib/jobs"
import { replaceHashParam, useHashParam } from "@/lib/router"
import { cn } from "@/lib/utils"

const JOBS_KEY = ["jobs"] as const

/** Most log lines shown (and downloaded). */
const LINES = 2000

type Level = "all" | "warning" | "error"

const TYPE_LABEL: Record<Job["type"], string> = {
  export: "Export",
  import: "Import",
  check: "Check",
  rollback: "Rollback",
  push: "Push",
  pull: "Pull",
  undo_push: "Undo push",
}

const jobLabel = (job: Job) =>
  `${TYPE_LABEL[job.type]} · ${formatRelativeTime(job.created)} · ${job.id}`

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
        <AlertTitle>Couldn’t load the jobs</AlertTitle>
        <AlertDescription>
          <p>{jobs.error.message}</p>
          <Button variant="outline" size="sm" onClick={() => jobs.refetch()}>
            Try again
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
              <EmptyTitle>No logs yet</EmptyTitle>
              <EmptyDescription>
                Every export, import, push, pull and rollback keeps a log here.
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
            <FieldLabel htmlFor="zipline-log-job">Job</FieldLabel>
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
          {TYPE_LABEL[job.type]} log
          {running && <Badge variant="secondary">Live</Badge>}
        </CardTitle>
        <CardDescription>
          {job.id} · started {formatRelativeTime(job.created)}
          {log.data &&
            ` · ${warnings === 1 ? "1 warning" : `${warnings} warnings`}, ${errors === 1 ? "1 error" : `${errors} errors`}`}
        </CardDescription>
        <CardAction>
          <Button
            variant="outline"
            size="sm"
            disabled={!log.data?.length}
            onClick={download}
          >
            <DownloadIcon data-icon="inline-start" />
            Download
          </Button>
        </CardAction>
      </CardHeader>
      <CardContent className="flex flex-col gap-4">
        <ToggleGroup
          value={[level]}
          onValueChange={(value) => value[0] && setLevel(value[0] as Level)}
          variant="outline"
          size="sm"
          aria-label="Show"
        >
          <ToggleGroupItem value="all">Everything</ToggleGroupItem>
          <ToggleGroupItem value="warning">Warnings and errors</ToggleGroupItem>
          <ToggleGroupItem value="error">Errors</ToggleGroupItem>
        </ToggleGroup>

        {log.isPending ? (
          <Skeleton className="h-64 w-full" />
        ) : log.isError ? (
          <Alert variant="destructive">
            <AlertCircleIcon />
            <AlertTitle>Couldn’t load the log</AlertTitle>
            <AlertDescription>{log.error.message}</AlertDescription>
          </Alert>
        ) : entries.length === 0 ? (
          <p className="text-sm text-muted-foreground">
            {level === "all" ? "This log is empty." : "Nothing to show here."}
          </p>
        ) : (
          <ol className="flex flex-col gap-1.5 font-mono text-xs">
            {entries.map((entry, index) => (
              <li key={index} className="flex items-start gap-2">
                <LevelIcon level={entry.level} />
                <span className="shrink-0 text-muted-foreground tabular-nums">
                  {entry.time === null
                    ? "        "
                    : new Date(entry.time * 1000).toLocaleTimeString()}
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
