import { useEffect, useRef, useState, type DragEvent } from "react"
import { __, _n, _x, sprintf } from "@wordpress/i18n"
import { useQuery, useQueryClient } from "@tanstack/react-query"
import {
  AlertCircleIcon,
  AlertTriangleIcon,
  ArrowDownIcon,
  ArrowRightIcon,
  CircleCheckIcon,
  DatabaseIcon,
  FileArchiveIcon,
  FolderIcon,
  GlobeIcon,
  LogInIcon,
  Undo2Icon,
  UploadIcon,
} from "lucide-react"

import { DeleteArchive } from "@/components/delete-archive"
import { JobActivity, JobProgress } from "@/components/job-progress"
import { RollbackJob } from "@/components/rollback-job"
import { Alert, AlertDescription, AlertTitle } from "@/components/ui/alert"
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
import { Checkbox } from "@/components/ui/checkbox"
import {
  Empty,
  EmptyDescription,
  EmptyHeader,
  EmptyMedia,
  EmptyTitle,
} from "@/components/ui/empty"
import {
  Field,
  FieldContent,
  FieldDescription,
  FieldLabel,
} from "@/components/ui/field"
import { Progress } from "@/components/ui/progress"
import { Separator } from "@/components/ui/separator"
import { Skeleton } from "@/components/ui/skeleton"
import { Spinner } from "@/components/ui/spinner"
import { Switch } from "@/components/ui/switch"
import { useJobRunner } from "@/hooks/use-job-runner"
import {
  ARCHIVES_KEY,
  getArchive,
  listArchives,
  type ArchiveSummary,
  type SiteFacts,
} from "@/lib/archives"
import { ApiError } from "@/lib/api"
import { config } from "@/lib/config"
import {
  formatBytes,
  formatNumber,
  formatRelativeTime,
  formatTimeLeft,
} from "@/lib/format"
import {
  createJob,
  isFinished,
  listJobs,
  undoImport,
  type Job,
} from "@/lib/jobs"
import { cancelUpload, uploadArchive, type UploadProgress } from "@/lib/uploads"
import { cn } from "@/lib/utils"

const JOBS_KEY = ["jobs"] as const

type Stage =
  | { kind: "choose" }
  | { kind: "upload"; file: File }
  | { kind: "review"; archive: string }
  | { kind: "job"; id: string }
  | { kind: "rollback"; id: string }

/** Asks to wait for another running job, named in a whole sentence. */
function waitForJob(type: Job["type"]): string {
  switch (type) {
    case "export":
      return __(
        "Wait for the running export to finish before importing.",
        "zipline"
      )
    case "import":
      return __(
        "Wait for the running import to finish before importing.",
        "zipline"
      )
    case "check":
      return __(
        "Wait for the running check to finish before importing.",
        "zipline"
      )
    case "rollback":
      return __(
        "Wait for the running rollback to finish before importing.",
        "zipline"
      )
    case "push":
      return __(
        "Wait for the running push to finish before importing.",
        "zipline"
      )
    case "pull":
      return __(
        "Wait for the running pull to finish before importing.",
        "zipline"
      )
    case "undo_push":
      return __(
        "Wait for the running undo of a push to finish before importing.",
        "zipline"
      )
  }
}

const host = (url: string) => {
  try {
    return new URL(url).host
  } catch {
    return url
  }
}

export function Import() {
  const jobs = useQuery({ queryKey: JOBS_KEY, queryFn: () => listJobs(20) })
  // undefined: follow a running import, if any.
  const [stage, setStage] = useState<Stage | undefined>()

  if (jobs.isPending) {
    return <ImportSkeleton />
  }

  if (jobs.isError) {
    return (
      <Alert variant="destructive">
        <AlertCircleIcon />
        <AlertTitle>
          {__("Couldn’t load the import screen", "zipline")}
        </AlertTitle>
        <AlertDescription>
          <p>{jobs.error.message}</p>
          <Button variant="outline" size="sm" onClick={() => jobs.refetch()}>
            {__("Try again", "zipline")}
          </Button>
        </AlertDescription>
      </Alert>
    )
  }

  const active = jobs.data.find((job) => !isFinished(job))
  const current: Stage =
    stage ??
    (active?.type === "import"
      ? { kind: "job", id: active.id }
      : active?.type === "rollback"
        ? { kind: "rollback", id: active.id }
        : { kind: "choose" })
  const choose = () => setStage({ kind: "choose" })

  switch (current.kind) {
    case "upload":
      return (
        <UploadStage
          file={current.file}
          onUploaded={(archive) => setStage({ kind: "review", archive })}
          onBack={choose}
        />
      )
    case "review":
      return (
        <ReviewStage
          name={current.archive}
          busy={active}
          onStarted={(job) => setStage({ kind: "job", id: job.id })}
          onBack={choose}
        />
      )
    case "job":
      return (
        <ImportJob
          key={current.id}
          id={current.id}
          onBack={choose}
          onUndo={(id) => setStage({ kind: "rollback", id })}
        />
      )
    case "rollback":
      return (
        <RollbackJob
          key={current.id}
          id={current.id}
          onBack={choose}
          onRestart={(id) => setStage({ kind: "rollback", id })}
        />
      )
    default:
      return (
        <ChooseStage
          busy={active}
          onFile={(file) => setStage({ kind: "upload", file })}
          onArchive={(archive) => setStage({ kind: "review", archive })}
        />
      )
  }
}

function ChooseStage({
  busy,
  onFile,
  onArchive,
}: {
  busy?: Job
  onFile: (file: File) => void
  onArchive: (name: string) => void
}) {
  const archives = useQuery({ queryKey: ARCHIVES_KEY, queryFn: listArchives })
  const input = useRef<HTMLInputElement>(null)
  const [dragging, setDragging] = useState(false)
  const [error, setError] = useState<string | null>(null)

  const pick = (file: File | undefined) => {
    if (!file) {
      return
    }
    if (!file.name.toLowerCase().endsWith(".zipline")) {
      setError(
        sprintf(
          /* translators: %s: the chosen file's name. */
          __(
            "%s isn’t a .zipline archive. Export the other site with Zipline first.",
            "zipline"
          ),
          file.name
        )
      )
      return
    }
    setError(null)
    onFile(file)
  }

  const drop = (event: DragEvent) => {
    event.preventDefault()
    setDragging(false)
    pick(event.dataTransfer.files[0])
  }

  return (
    <div className="grid grid-cols-1 items-start gap-6 lg:grid-cols-3">
      <div className="flex min-w-0 flex-col gap-6 lg:col-span-2">
        {busy && (
          <Alert>
            <AlertCircleIcon />
            <AlertTitle>
              {busy.type === "export"
                ? __("An export is in progress", "zipline")
                : __("Another job is in progress", "zipline")}
            </AlertTitle>
            <AlertDescription>
              {__(
                "You can upload an archive now, and import it once that job finishes.",
                "zipline"
              )}
            </AlertDescription>
          </Alert>
        )}

        <Card>
          <CardHeader>
            <CardTitle>{__("Upload an archive", "zipline")}</CardTitle>
            <CardDescription>
              {__(
                "A .zipline file exported from another site. Large files are sent in small pieces, and an interrupted upload picks up where it stopped when you choose the same file again.",
                "zipline"
              )}
            </CardDescription>
          </CardHeader>
          <CardContent className="flex flex-col gap-3">
            <div
              role="button"
              tabIndex={0}
              aria-label={__("Choose a .zipline file to upload", "zipline")}
              onClick={() => input.current?.click()}
              onKeyDown={(event) => {
                if (event.key === "Enter" || event.key === " ") {
                  event.preventDefault()
                  input.current?.click()
                }
              }}
              onDragOver={(event) => {
                event.preventDefault()
                setDragging(true)
              }}
              onDragLeave={() => setDragging(false)}
              onDrop={drop}
              className={cn(
                "flex cursor-pointer flex-col items-center justify-center gap-3 rounded-2xl border-2 border-dashed px-6 py-14 text-center transition-colors outline-none focus-visible:ring-[3px] focus-visible:ring-ring/50",
                dragging
                  ? "border-primary bg-primary/5"
                  : "border-border hover:bg-muted/60"
              )}
            >
              <div className="flex size-12 items-center justify-center rounded-2xl bg-muted">
                <UploadIcon className="size-5" />
              </div>
              <div className="flex flex-col gap-1">
                <span className="font-medium">
                  {__(
                    "Drop a .zipline file here, or click to choose one",
                    "zipline"
                  )}
                </span>
                <span className="text-sm text-muted-foreground">
                  {__(
                    "Any size. Nothing changes until you review and confirm.",
                    "zipline"
                  )}
                </span>
              </div>
            </div>
            <input
              ref={input}
              type="file"
              accept=".zipline"
              className="sr-only"
              tabIndex={-1}
              onChange={(event) => {
                pick(event.target.files?.[0])
                event.target.value = ""
              }}
            />
            {error && (
              <p role="alert" className="text-sm text-destructive">
                {error}
              </p>
            )}
          </CardContent>
        </Card>
      </div>

      <Card className="min-w-0">
        <CardHeader>
          <CardTitle>{__("Archives on this site", "zipline")}</CardTitle>
          <CardDescription>
            {__("Exports made here and archives uploaded before.", "zipline")}
          </CardDescription>
        </CardHeader>
        <CardContent>
          {archives.isPending ? (
            <Skeleton className="h-24 rounded-xl" />
          ) : archives.isError ? (
            <p className="text-sm text-destructive">{archives.error.message}</p>
          ) : archives.data.length === 0 ? (
            <Empty className="p-0">
              <EmptyHeader>
                <EmptyMedia variant="icon">
                  <FileArchiveIcon />
                </EmptyMedia>
                <EmptyTitle>{__("No archives yet", "zipline")}</EmptyTitle>
                <EmptyDescription>
                  {__("Upload one, or export this site first.", "zipline")}
                </EmptyDescription>
              </EmptyHeader>
            </Empty>
          ) : (
            <ArchiveList archives={archives.data} onPick={onArchive} />
          )}
        </CardContent>
      </Card>
    </div>
  )
}

function ArchiveList({
  archives,
  onPick,
}: {
  archives: ArchiveSummary[]
  onPick: (name: string) => void
}) {
  return (
    <ul className="flex flex-col gap-4">
      {archives.map((archive, index) => (
        <li key={archive.name} className="flex flex-col gap-4">
          {index > 0 && <Separator />}
          <div className="flex items-center gap-3">
            <FileArchiveIcon className="size-5 shrink-0 text-muted-foreground" />
            <div className="flex min-w-0 flex-1 flex-col">
              <span
                className="truncate text-sm font-medium"
                title={archive.name}
              >
                {archive.name}
              </span>
              <span className="text-xs text-muted-foreground">
                {archive.origin === "export"
                  ? sprintf(
                      /* translators: 1: the archive's size, such as 336 MB, 2: when it was exported, such as "3 minutes ago". */
                      __("%1$s · exported %2$s", "zipline"),
                      formatBytes(archive.size),
                      formatRelativeTime(archive.modified)
                    )
                  : sprintf(
                      /* translators: 1: the archive's size, such as 336 MB, 2: when it was uploaded, such as "3 minutes ago". */
                      __("%1$s · uploaded %2$s", "zipline"),
                      formatBytes(archive.size),
                      formatRelativeTime(archive.modified)
                    )}
              </span>
            </div>
            <Button
              variant="secondary"
              size="sm"
              onClick={() => onPick(archive.name)}
            >
              {_x("Review", "verb", "zipline")}
            </Button>
            <DeleteArchive archive={archive} />
          </div>
        </li>
      ))}
    </ul>
  )
}

function UploadStage({
  file,
  onUploaded,
  onBack,
}: {
  file: File
  onUploaded: (archive: string) => void
  onBack: () => void
}) {
  const queryClient = useQueryClient()
  const [progress, setProgress] = useState<UploadProgress>({
    sent: 0,
    total: file.size,
    bytesPerSecond: null,
  })
  const [error, setError] = useState<Error | null>(null)
  const [attempt, setAttempt] = useState(0)
  const controller = useRef<AbortController | null>(null)

  useEffect(() => {
    const abort = new AbortController()
    controller.current = abort

    uploadArchive(file, setProgress, abort.signal).then(
      (archive) => {
        void queryClient.invalidateQueries({ queryKey: ARCHIVES_KEY })
        onUploaded(archive)
      },
      (reason: unknown) => {
        if (!abort.signal.aborted) {
          setError(reason instanceof Error ? reason : new Error(String(reason)))
        }
      }
    )

    return () => abort.abort()
    // onUploaded changes on every render of the parent; the upload must not restart.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [file, attempt])

  const cancel = async () => {
    controller.current?.abort()
    await cancelUpload(file)
    onBack()
  }

  // The server turned the file away (not an archive, or cut off): retrying cannot help.
  const wrongFile =
    error instanceof ApiError &&
    (error.code === "zipline_upload_type" ||
      error.code === "zipline_upload_invalid")
  const share = progress.total > 0 ? progress.sent / progress.total : 0
  const left =
    progress.bytesPerSecond && progress.sent < progress.total
      ? (progress.total - progress.sent) / progress.bytesPerSecond
      : null

  return (
    <div className="grid grid-cols-1 gap-6 lg:grid-cols-3">
      <Card className="min-w-0 lg:col-span-2">
        <CardHeader>
          <CardTitle>{__("Uploading", "zipline")}</CardTitle>
          <CardDescription className="truncate" title={file.name}>
            {file.name}
          </CardDescription>
          <CardAction>
            <Badge variant={error ? "destructive" : "secondary"}>
              {!error && <Spinner data-icon="inline-start" />}
              {error
                ? _x("Stopped", "status", "zipline")
                : _x("Sending", "status", "zipline")}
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
                  formatNumber(Math.floor(share * 100))
                )}
              </span>
              <span className="text-sm text-muted-foreground tabular-nums">
                {progress.bytesPerSecond === null
                  ? sprintf(
                      /* translators: 1: the size sent so far, such as 12 MB, 2: the file's size. */
                      __("%1$s of %2$s", "zipline"),
                      formatBytes(progress.sent),
                      formatBytes(progress.total)
                    )
                  : left === null
                    ? sprintf(
                        /* translators: 1: the size sent so far, such as 12 MB, 2: the file's size, 3: the size sent each second, such as 4.2 MB. */
                        __("%1$s of %2$s · %3$s/s", "zipline"),
                        formatBytes(progress.sent),
                        formatBytes(progress.total),
                        formatBytes(progress.bytesPerSecond)
                      )
                    : sprintf(
                        /* translators: 1: the size sent so far, such as 12 MB, 2: the file's size, 3: the size sent each second, such as 4.2 MB, 4: rough time left, such as "about 4 min left". */
                        __("%1$s of %2$s · %3$s/s · %4$s", "zipline"),
                        formatBytes(progress.sent),
                        formatBytes(progress.total),
                        formatBytes(progress.bytesPerSecond),
                        formatTimeLeft(left)
                      )}
              </span>
            </div>
            <Progress
              value={Math.round(share * 1000) / 10}
              aria-label={__("Upload progress", "zipline")}
            />
          </div>
          {error && (
            <Alert variant="destructive">
              <AlertCircleIcon />
              <AlertTitle>
                {wrongFile
                  ? __("This file can’t be imported", "zipline")
                  : __("The upload stopped", "zipline")}
              </AlertTitle>
              <AlertDescription>
                <p>{error.message}</p>
                {!wrongFile && (
                  <p>
                    {__(
                      "What arrived so far is kept; trying again carries on.",
                      "zipline"
                    )}
                  </p>
                )}
              </AlertDescription>
            </Alert>
          )}
        </CardContent>
        <CardFooter className="justify-end gap-2">
          {wrongFile ? (
            <Button onClick={onBack}>
              {__("Choose another file", "zipline")}
            </Button>
          ) : (
            <Button variant="outline" onClick={cancel}>
              {__("Cancel upload", "zipline")}
            </Button>
          )}
          {error && !wrongFile && (
            <Button
              onClick={() => {
                setError(null)
                setAttempt((value) => value + 1)
              }}
            >
              {__("Try again", "zipline")}
            </Button>
          )}
        </CardFooter>
      </Card>
      <NextSteps step={1} />
    </div>
  )
}

function NextSteps({ step }: { step: 1 | 2 | 3 }) {
  const steps = [
    [
      _x("Upload", "import step", "zipline"),
      __("Send the archive to this site.", "zipline"),
    ],
    [
      _x("Review", "import step", "zipline"),
      __("See what it holds and what changes here.", "zipline"),
    ],
    [
      _x("Import", "import step", "zipline"),
      __("Replace this site, then log in again.", "zipline"),
    ],
  ]

  return (
    <Card className="min-w-0">
      <CardHeader>
        <CardTitle>{__("How importing works", "zipline")}</CardTitle>
      </CardHeader>
      <CardContent>
        <ol className="flex flex-col gap-4">
          {steps.map(([title, description], index) => (
            <li key={title} className="flex gap-3">
              <span
                className={cn(
                  "flex size-6 shrink-0 items-center justify-center rounded-full text-xs font-medium",
                  index + 1 <= step
                    ? "bg-primary text-primary-foreground"
                    : "bg-muted text-muted-foreground"
                )}
              >
                {index + 1}
              </span>
              <div className="flex flex-col gap-0.5">
                <span className="text-sm font-medium">{title}</span>
                <span className="text-sm text-muted-foreground">
                  {description}
                </span>
              </div>
            </li>
          ))}
        </ol>
      </CardContent>
    </Card>
  )
}

function ReviewStage({
  name,
  busy,
  onStarted,
  onBack,
}: {
  name: string
  busy?: Job
  onStarted: (job: Job) => void
  onBack: () => void
}) {
  const queryClient = useQueryClient()
  const archive = useQuery({
    queryKey: [...ARCHIVES_KEY, name],
    queryFn: () => getArchive(name),
  })
  const [replaceGuids, setReplaceGuids] = useState(false)
  const [understood, setUnderstood] = useState(false)
  const [starting, setStarting] = useState(false)
  const [error, setError] = useState<string | null>(null)

  if (archive.isPending) {
    return <ImportSkeleton />
  }

  if (archive.isError || !("source" in archive.data)) {
    return (
      <Alert variant="destructive">
        <AlertCircleIcon />
        <AlertTitle>
          {__("This archive can’t be imported", "zipline")}
        </AlertTitle>
        <AlertDescription>
          <p>
            {archive.isError ? archive.error.message : archive.data.problem}
          </p>
          <Button variant="outline" size="sm" onClick={onBack}>
            {__("Choose another archive", "zipline")}
          </Button>
        </AlertDescription>
      </Alert>
    )
  }

  const details = archive.data
  const destination = host(details.destination.home)

  const start = async () => {
    setStarting(true)
    setError(null)
    try {
      const job = await createJob({
        type: "import",
        options: {
          archive: name,
          confirm: true,
          replace_guids: replaceGuids,
        },
      })
      void queryClient.invalidateQueries({ queryKey: JOBS_KEY })
      onStarted(job)
    } catch (reason) {
      setError(reason instanceof Error ? reason.message : String(reason))
      setStarting(false)
    }
  }

  return (
    <div className="grid grid-cols-1 items-start gap-6 lg:grid-cols-3">
      <div className="flex min-w-0 flex-col gap-6 lg:col-span-2">
        <Card>
          <CardHeader>
            <CardTitle>
              {__("From this archive to this site", "zipline")}
            </CardTitle>
            <CardDescription className="truncate" title={name}>
              {name}
            </CardDescription>
          </CardHeader>
          <CardContent className="grid grid-cols-1 items-center gap-4 md:grid-cols-[1fr_auto_1fr]">
            <SitePanel
              label={_x("Archive", "noun", "zipline")}
              site={details.source}
            />
            <div className="flex justify-center text-muted-foreground">
              <ArrowRightIcon className="size-5 max-md:hidden" />
              <ArrowDownIcon className="size-5 md:hidden" />
            </div>
            <SitePanel
              label={__("This site", "zipline")}
              site={details.destination}
            />
          </CardContent>
          <CardFooter>
            <p className="text-xs text-muted-foreground">
              {details.source.engine.type === details.destination.engine.type
                ? sprintf(
                    /* translators: %s: a database engine, such as MySQL or SQLite. */
                    __("Both sites use %s.", "zipline"),
                    details.destination.engine.label.split(" ")[0]
                  )
                : sprintf(
                    /* translators: 1: this site's database engine, such as MySQL 8.0, 2: the archive's database engine, such as SQLite 3.45. */
                    __(
                      "The archive holds standard SQL, so it loads into %1$s even though it came from %2$s.",
                      "zipline"
                    ),
                    details.destination.engine.label,
                    details.source.engine.label
                  )}
            </p>
          </CardFooter>
        </Card>

        {details.warnings.length > 0 && (
          <Alert>
            <AlertTriangleIcon />
            <AlertTitle>
              {__("Worth knowing before you import", "zipline")}
            </AlertTitle>
            <AlertDescription>
              <ul className="flex list-disc flex-col gap-1 pl-4">
                {details.warnings.map((warning) => (
                  <li key={warning}>{warning}</li>
                ))}
              </ul>
            </AlertDescription>
          </Alert>
        )}

        <Card>
          <CardHeader>
            <CardTitle>{__("Addresses and folders", "zipline")}</CardTitle>
            <CardDescription>
              {__(
                "Zipline rewrites these everywhere in the data, including inside serialized settings and page-builder content, along with their http/https, www, escaped and encoded forms.",
                "zipline"
              )}
            </CardDescription>
          </CardHeader>
          <CardContent className="flex flex-col gap-6">
            {details.replacements.length === 0 ? (
              <p className="text-sm text-muted-foreground">
                {__(
                  "The archive came from this same address and folder, so nothing needs rewriting.",
                  "zipline"
                )}
              </p>
            ) : (
              <ul className="flex flex-col gap-3">
                {details.replacements.map((pair) => (
                  <li
                    key={pair.from}
                    className="grid grid-cols-1 gap-1 rounded-xl bg-muted p-3 text-sm md:grid-cols-[auto_1fr_auto_1fr] md:items-center md:gap-3"
                  >
                    {pair.kind === "url" ? (
                      <GlobeIcon className="size-4 text-muted-foreground max-md:hidden" />
                    ) : (
                      <FolderIcon className="size-4 text-muted-foreground max-md:hidden" />
                    )}
                    <code className="min-w-0 truncate" title={pair.from}>
                      {pair.from}
                    </code>
                    <ArrowRightIcon className="size-4 text-muted-foreground max-md:rotate-90" />
                    <code
                      className="min-w-0 truncate font-medium"
                      title={pair.to}
                    >
                      {pair.to}
                    </code>
                  </li>
                ))}
              </ul>
            )}
            <Field orientation="horizontal">
              <FieldContent>
                <FieldLabel htmlFor="zipline-replace-guids">
                  {__("Also rewrite post GUIDs", "zipline")}
                </FieldLabel>
                <FieldDescription>
                  {__(
                    "GUIDs identify posts to feed readers and should stay the same. Turn this on only for a copy that will never publish a feed.",
                    "zipline"
                  )}
                </FieldDescription>
              </FieldContent>
              <Switch
                id="zipline-replace-guids"
                checked={replaceGuids}
                onCheckedChange={setReplaceGuids}
              />
            </Field>
          </CardContent>
        </Card>
      </div>

      <div className="flex min-w-0 flex-col gap-6">
        <Card>
          <CardHeader>
            <CardTitle>{__("What’s inside", "zipline")}</CardTitle>
            <CardDescription>
              {sprintf(
                /* translators: %s: when the archive was made, such as "3 days ago". */
                __("Exported %s", "zipline"),
                formatRelativeTime(Date.parse(details.created) / 1000)
              )}
            </CardDescription>
          </CardHeader>
          <CardContent className="flex flex-col gap-3">
            {(
              [
                [
                  __("Database", "zipline"),
                  sprintf(
                    /* translators: 1, 2: two short facts shown side by side, such as a size and a time. Keep the separator or use your language’s. */
                    __("%1$s · %2$s", "zipline"),
                    sprintf(
                      /* translators: %s: a number of database tables. */
                      _n(
                        "%s table",
                        "%s tables",
                        details.database.tables,
                        "zipline"
                      ),
                      formatNumber(details.database.tables)
                    ),
                    sprintf(
                      /* translators: %s: a number of database rows. */
                      _n("%s row", "%s rows", details.database.rows, "zipline"),
                      formatNumber(details.database.rows)
                    )
                  ),
                ],
                [
                  __("Files", "zipline"),
                  sprintf(
                    /* translators: 1, 2: two short facts shown side by side, such as a size and a time. Keep the separator or use your language’s. */
                    __("%1$s · %2$s", "zipline"),
                    formatNumber(details.files.count),
                    formatBytes(details.files.bytes)
                  ),
                ],
                [__("Theme", "zipline"), details.source.theme || "—"],
                [
                  __("Active plugins", "zipline"),
                  formatNumber(details.source.plugins),
                ],
                ...(details.source.woocommerce
                  ? [["WooCommerce", details.source.woocommerce]]
                  : []),
                [_x("Archive", "noun", "zipline"), formatBytes(details.size)],
              ] as [string, string][]
            ).map(([label, value]) => (
              <div
                key={label}
                className="flex items-center justify-between gap-4 text-sm"
              >
                <span className="text-muted-foreground">{label}</span>
                <span className="truncate font-medium">{value}</span>
              </div>
            ))}
          </CardContent>
        </Card>

        <Card className="ring-destructive/30">
          <CardHeader>
            <CardTitle className="text-destructive">
              {__("Replace this site", "zipline")}
            </CardTitle>
            <CardDescription>
              {sprintf(
                /* translators: %s: host name of the site that is replaced, such as example.com. */
                __(
                  "Importing turns %s into the site in this archive.",
                  "zipline"
                ),
                destination
              )}
            </CardDescription>
          </CardHeader>
          <CardContent className="flex flex-col gap-4">
            <ul className="flex list-disc flex-col gap-2 pl-4 text-sm">
              <li>
                {sprintf(
                  /* translators: %s: the archive's site host name, such as example.com. */
                  __(
                    "The database is replaced, users included. You’ll log in with an account from %s.",
                    "zipline"
                  ),
                  host(details.source.home)
                )}
              </li>
              <li>
                {__(
                  "Files in wp-content are overwritten with the archive’s. Files the archive doesn’t have stay as they are.",
                  "zipline"
                )}
              </li>
              <li>
                {__(
                  "The current database is kept as a backup you can roll back to. Files are not backed up yet, so copy wp-content first if you need it.",
                  "zipline"
                )}
              </li>
            </ul>
            <Field orientation="horizontal">
              <Checkbox
                id="zipline-understood"
                checked={understood}
                onCheckedChange={(checked) => setUnderstood(checked === true)}
              />
              <FieldLabel htmlFor="zipline-understood" className="font-normal">
                {sprintf(
                  /* translators: %s: host name of the site that is replaced, such as example.com. */
                  __("I understand that this replaces %s.", "zipline"),
                  destination
                )}
              </FieldLabel>
            </Field>
            {busy && (
              <p className="text-sm text-muted-foreground">
                {waitForJob(busy.type)}
              </p>
            )}
            {error && (
              <p role="alert" className="text-sm text-destructive">
                {error}
              </p>
            )}
          </CardContent>
          <CardFooter className="flex-col gap-2">
            <Button
              variant="destructive"
              size="lg"
              className="w-full"
              disabled={
                !understood ||
                starting ||
                busy !== undefined ||
                !details.importable
              }
              onClick={start}
            >
              {starting ? (
                <Spinner data-icon="inline-start" />
              ) : (
                <DatabaseIcon data-icon="inline-start" />
              )}
              {starting
                ? __("Starting…", "zipline")
                : __("Replace this site", "zipline")}
            </Button>
            <Button
              variant="ghost"
              size="lg"
              className="w-full"
              onClick={onBack}
            >
              {__("Choose another archive", "zipline")}
            </Button>
          </CardFooter>
        </Card>
      </div>
    </div>
  )
}

function SitePanel({ label, site }: { label: string; site: SiteFacts }) {
  return (
    <div className="flex min-w-0 flex-col gap-3 rounded-xl bg-muted p-4">
      <span className="text-xs tracking-wide text-muted-foreground uppercase">
        {label}
      </span>
      <span
        className="truncate font-heading text-lg font-medium"
        title={site.home}
      >
        {host(site.home)}
      </span>
      <div className="flex flex-wrap gap-2">
        <Badge variant="outline">
          <DatabaseIcon data-icon="inline-start" />
          {site.engine.label}
        </Badge>
        <Badge variant="outline">
          {sprintf(
            /* translators: %s: a WordPress version number. */
            __("WordPress %s", "zipline"),
            site.wpVersion
          )}
        </Badge>
        <Badge variant="outline">
          {sprintf(
            /* translators: %s: a PHP version number. */
            __("PHP %s", "zipline"),
            site.phpVersion
          )}
        </Badge>
      </div>
      <span className="text-xs text-muted-foreground">
        {sprintf(
          /* translators: %s: a database table prefix, such as wp_. */
          __("Table prefix %s", "zipline"),
          site.prefix
        )}
      </span>
    </div>
  )
}

function ImportJob({
  id,
  onBack,
  onUndo,
}: {
  id: string
  onBack: () => void
  /** Called with the rollback job once the user chose to undo the import. */
  onUndo: (id: string) => void
}) {
  const queryClient = useQueryClient()
  const runner = useJobRunner(id)
  const { job } = runner

  const back = () => {
    void queryClient.invalidateQueries({ queryKey: JOBS_KEY })
    onBack()
  }

  if (runner.fatal) {
    return (
      <Alert variant="destructive">
        <AlertCircleIcon />
        <AlertTitle>
          {__("Zipline can’t follow this import", "zipline")}
        </AlertTitle>
        <AlertDescription>
          <p>{runner.fatal.message}</p>
          <p>
            {__(
              "If the import already switched databases, log in with an account from the imported site and open Zipline again.",
              "zipline"
            )}
          </p>
          <Button
            variant="outline"
            size="sm"
            nativeButton={false}
            render={<a href={config.loginUrl} />}
          >
            {__("Log in", "zipline")}
          </Button>
        </AlertDescription>
      </Alert>
    )
  }

  if (!job) {
    return <ImportSkeleton />
  }

  const swapped = job.result.swapped === true
  // The source site's host name, when the archive named it.
  const source = job.result.source ? host(job.result.source) : null
  const filesStarted =
    job.step !== null &&
    job.steps.indexOf(job.step) >= job.steps.indexOf("files")

  return (
    <div className="grid grid-cols-1 items-start gap-6 lg:grid-cols-3">
      <div className="flex min-w-0 flex-col gap-6 lg:col-span-2">
        {job.status === "done" && (
          <Card>
            <CardHeader>
              <CardTitle className="flex items-center gap-2">
                <CircleCheckIcon className="size-5" />
                {__("Import complete", "zipline")}
              </CardTitle>
              <CardDescription>
                {source
                  ? sprintf(
                      /* translators: %1$s: the source site's host name, such as example.com. */
                      __(
                        "This site now runs the site from %1$s. Its users came along, so log in with an account from %1$s.",
                        "zipline"
                      ),
                      source
                    )
                  : __(
                      "This site now runs the site from the source site. Its users came along, so log in with an account from the source site.",
                      "zipline"
                    )}
              </CardDescription>
            </CardHeader>
            {(job.result.warnings ?? []).length > 0 && (
              <CardContent>
                <Alert>
                  <AlertTriangleIcon />
                  <AlertTitle>{__("Worth checking", "zipline")}</AlertTitle>
                  <AlertDescription>
                    <ul className="flex list-disc flex-col gap-1 pl-4">
                      {job.result.warnings?.map((warning) => (
                        <li key={warning}>{warning}</li>
                      ))}
                    </ul>
                  </AlertDescription>
                </Alert>
              </CardContent>
            )}
            <CardFooter className="flex-col items-start gap-3">
              <Button
                size="lg"
                nativeButton={false}
                render={<a href={config.loginUrl} />}
              >
                <LogInIcon data-icon="inline-start" />
                {__("Log in again", "zipline")}
              </Button>
              {job.result.backup && <UndoImport job={job} onStarted={onUndo} />}
            </CardFooter>
          </Card>
        )}

        {swapped && !isFinished(job) && (
          <Alert>
            <LogInIcon />
            <AlertTitle>{__("The new database is live", "zipline")}</AlertTitle>
            <AlertDescription>
              {source
                ? sprintf(
                    /* translators: %s: the other site's host name, such as example.com. */
                    __(
                      "You’re logged out of this site now, which is expected: its users came from %s. Keep this tab open while Zipline finishes.",
                      "zipline"
                    ),
                    source
                  )
                : __(
                    "You’re logged out of this site now, which is expected: its users came from the source site. Keep this tab open while Zipline finishes.",
                    "zipline"
                  )}
            </AlertDescription>
          </Alert>
        )}

        {job.status === "failed" && (
          <Alert variant="destructive">
            <AlertCircleIcon />
            <AlertTitle>{__("The import stopped", "zipline")}</AlertTitle>
            <AlertDescription>
              <p>{job.error}</p>
              <p>
                {swapped
                  ? source
                    ? sprintf(
                        /* translators: %s: the other site's host name, such as example.com. */
                        __(
                          "The new database is live, but tidying up didn’t finish. Log in with an account from %s and check the site.",
                          "zipline"
                        ),
                        source
                      )
                    : __(
                        "The new database is live, but tidying up didn’t finish. Log in with an account from the source site and check the site.",
                        "zipline"
                      )
                  : filesStarted
                    ? __(
                        "This site’s database was not changed, but some files from the archive were already written.",
                        "zipline"
                      )
                    : __("This site was not changed.", "zipline")}
              </p>
              {swapped ? (
                <Button
                  variant="outline"
                  size="sm"
                  nativeButton={false}
                  render={<a href={config.loginUrl} />}
                >
                  {__("Log in", "zipline")}
                </Button>
              ) : (
                <Button variant="outline" size="sm" onClick={back}>
                  {__("Back to import", "zipline")}
                </Button>
              )}
            </AlertDescription>
          </Alert>
        )}

        {job.status === "cancelled" && (
          <Alert>
            <AlertCircleIcon />
            <AlertTitle>{__("Import cancelled", "zipline")}</AlertTitle>
            <AlertDescription>
              <p>
                {filesStarted
                  ? __(
                      "This site’s database was not changed, but some files from the archive were already written.",
                      "zipline"
                    )
                  : __("This site was not changed.", "zipline")}
              </p>
              <Button variant="outline" size="sm" onClick={back}>
                {__("Back to import", "zipline")}
              </Button>
            </AlertDescription>
          </Alert>
        )}

        <JobProgress
          job={job}
          title={
            source
              ? sprintf(
                  /* translators: %s: the source site's host name, such as example.com. */
                  __("Importing %s", "zipline"),
                  source
                )
              : __("Importing the source site", "zipline")
          }
          connection={runner.connection}
          retryAt={runner.retryAt}
          onCancel={swapped ? undefined : runner.cancel}
          onRetry={runner.retry}
          cancelLabel={__("Cancel import", "zipline")}
          cancelTitle={__("Cancel the import?", "zipline")}
          cancelDescription={
            filesStarted
              ? __(
                  "This site keeps its current database. Files already written from the archive stay.",
                  "zipline"
                )
              : __("This site stays exactly as it is.", "zipline")
          }
        />
      </div>

      <JobActivity log={runner.log} />
    </div>
  )
}

/**
 * Undoes the import that just finished. Works with the import's token, so
 * it works although the import logged the administrator out.
 */
function UndoImport({
  job,
  onStarted,
}: {
  job: Job
  onStarted: (id: string) => void
}) {
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState<string | null>(null)
  const replaced = job.result.replaced ?? 0
  const added = job.result.added ?? 0

  const undo = async () => {
    setBusy(true)
    setError(null)

    try {
      onStarted((await undoImport(job.id)).id)
    } catch (failure) {
      setError(failure instanceof Error ? failure.message : String(failure))
      setBusy(false)
    }
  }

  return (
    <>
      <p className="text-sm text-muted-foreground">
        {sprintf(
          /* translators: %s: a number of files. */
          _n(
            "Not what you expected? This site’s previous database and the %s file the import replaced are kept, so you can undo it.",
            "Not what you expected? This site’s previous database and the %s files the import replaced are kept, so you can undo it.",
            replaced,
            "zipline"
          ),
          formatNumber(replaced)
        )}
      </p>
      <AlertDialog>
        <AlertDialogTrigger
          render={
            <Button variant="outline" disabled={busy}>
              {busy ? (
                <Spinner data-icon="inline-start" />
              ) : (
                <Undo2Icon data-icon="inline-start" />
              )}
              {__("Undo this import", "zipline")}
            </Button>
          }
        />
        <AlertDialogContent>
          <AlertDialogHeader>
            <AlertDialogTitle>
              {__("Undo this import?", "zipline")}
            </AlertDialogTitle>
            <AlertDialogDescription>
              {sprintf(
                /* translators: 1: a number of files the import replaced, 2: a number of files the import added. */
                _n(
                  "Zipline restores this site’s previous database, puts back the %1$s file the import replaced and removes the %2$s it added. Anything changed on the site since the import is lost.",
                  "Zipline restores this site’s previous database, puts back the %1$s files the import replaced and removes the %2$s it added. Anything changed on the site since the import is lost.",
                  replaced,
                  "zipline"
                ),
                formatNumber(replaced),
                formatNumber(added)
              )}
            </AlertDialogDescription>
          </AlertDialogHeader>
          <AlertDialogFooter>
            <AlertDialogCancel>
              {__("Keep the import", "zipline")}
            </AlertDialogCancel>
            <AlertDialogAction variant="destructive" onClick={undo}>
              {__("Undo import", "zipline")}
            </AlertDialogAction>
          </AlertDialogFooter>
        </AlertDialogContent>
      </AlertDialog>
      {error && (
        <Alert variant="destructive">
          <AlertCircleIcon />
          <AlertTitle>
            {__("Couldn’t start undoing the import", "zipline")}
          </AlertTitle>
          <AlertDescription>{error}</AlertDescription>
        </Alert>
      )}
    </>
  )
}

function ImportSkeleton() {
  return (
    <div className="grid grid-cols-1 gap-6 lg:grid-cols-3">
      <Skeleton className="h-[26rem] rounded-2xl bg-card lg:col-span-2" />
      <Skeleton className="h-80 rounded-2xl bg-card" />
    </div>
  )
}
