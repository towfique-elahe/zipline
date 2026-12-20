import { useEffect, useRef, useState, type DragEvent } from "react"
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
  Trash2Icon,
  Undo2Icon,
  UploadIcon,
} from "lucide-react"

import { JobActivity, JobProgress } from "@/components/job-progress"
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
  deleteArchive,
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
        <AlertTitle>Couldn’t load the import screen</AlertTitle>
        <AlertDescription>
          <p>{jobs.error.message}</p>
          <Button variant="outline" size="sm" onClick={() => jobs.refetch()}>
            Try again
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
        `${file.name} isn’t a .zipline archive. Export the other site with Zipline first.`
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
                ? "An export is in progress"
                : "Another job is in progress"}
            </AlertTitle>
            <AlertDescription>
              You can upload an archive now, and import it once that job
              finishes.
            </AlertDescription>
          </Alert>
        )}

        <Card>
          <CardHeader>
            <CardTitle>Upload an archive</CardTitle>
            <CardDescription>
              A .zipline file exported from another site. Large files are sent
              in small pieces, and an interrupted upload picks up where it
              stopped when you choose the same file again.
            </CardDescription>
          </CardHeader>
          <CardContent className="flex flex-col gap-3">
            <div
              role="button"
              tabIndex={0}
              aria-label="Choose a .zipline file to upload"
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
                  Drop a .zipline file here, or click to choose one
                </span>
                <span className="text-sm text-muted-foreground">
                  Any size. Nothing changes until you review and confirm.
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
          <CardTitle>Archives on this site</CardTitle>
          <CardDescription>
            Exports made here and archives uploaded before.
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
                <EmptyTitle>No archives yet</EmptyTitle>
                <EmptyDescription>
                  Upload one, or export this site first.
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
                {formatBytes(archive.size)} ·{" "}
                {archive.origin === "export" ? "exported" : "uploaded"}{" "}
                {formatRelativeTime(archive.modified)}
              </span>
            </div>
            <Button
              variant="secondary"
              size="sm"
              onClick={() => onPick(archive.name)}
            >
              Review
            </Button>
            <DeleteArchive archive={archive} />
          </div>
        </li>
      ))}
    </ul>
  )
}

/** Deletes an archive after asking; refused while a job uses it. */
function DeleteArchive({ archive }: { archive: ArchiveSummary }) {
  const queryClient = useQueryClient()
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState<string | null>(null)

  const remove = async () => {
    setBusy(true)
    setError(null)

    try {
      await deleteArchive(archive.name)
      await queryClient.invalidateQueries({ queryKey: ARCHIVES_KEY })
    } catch (failure) {
      setError(failure instanceof Error ? failure.message : String(failure))
      setBusy(false)
    }
  }

  return (
    <AlertDialog onOpenChange={(open) => !open && setError(null)}>
      <AlertDialogTrigger
        render={
          <Button
            variant="ghost"
            size="icon-sm"
            aria-label={`Delete ${archive.name}`}
          >
            <Trash2Icon />
          </Button>
        }
      />
      <AlertDialogContent>
        <AlertDialogHeader>
          <AlertDialogTitle>Delete this archive?</AlertDialogTitle>
          <AlertDialogDescription>
            {archive.name} ({formatBytes(archive.size)}) is removed from this
            server, and download links to it stop working. Copies you downloaded
            are not affected.
          </AlertDialogDescription>
        </AlertDialogHeader>
        {error && (
          <Alert variant="destructive">
            <AlertCircleIcon />
            <AlertTitle>Couldn’t delete it</AlertTitle>
            <AlertDescription>{error}</AlertDescription>
          </Alert>
        )}
        <AlertDialogFooter>
          <AlertDialogCancel>Keep it</AlertDialogCancel>
          {!error && (
            <AlertDialogAction
              variant="destructive"
              disabled={busy}
              onClick={remove}
            >
              {busy && <Spinner data-icon="inline-start" />}
              Delete archive
            </AlertDialogAction>
          )}
        </AlertDialogFooter>
      </AlertDialogContent>
    </AlertDialog>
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
          <CardTitle>Uploading</CardTitle>
          <CardDescription className="truncate" title={file.name}>
            {file.name}
          </CardDescription>
          <CardAction>
            <Badge variant={error ? "destructive" : "secondary"}>
              {!error && <Spinner data-icon="inline-start" />}
              {error ? "Stopped" : "Sending"}
            </Badge>
          </CardAction>
        </CardHeader>
        <CardContent className="flex flex-col gap-6">
          <div className="flex flex-col gap-2">
            <div className="flex items-baseline justify-between gap-4">
              <span className="font-heading text-4xl font-medium tabular-nums">
                {Math.floor(share * 100)}%
              </span>
              <span className="text-sm text-muted-foreground tabular-nums">
                {formatBytes(progress.sent)} of {formatBytes(progress.total)}
                {progress.bytesPerSecond !== null &&
                  ` · ${formatBytes(progress.bytesPerSecond)}/s`}
                {left !== null && ` · ${formatTimeLeft(left)}`}
              </span>
            </div>
            <Progress
              value={Math.round(share * 1000) / 10}
              aria-label="Upload progress"
            />
          </div>
          {error && (
            <Alert variant="destructive">
              <AlertCircleIcon />
              <AlertTitle>
                {wrongFile
                  ? "This file can’t be imported"
                  : "The upload stopped"}
              </AlertTitle>
              <AlertDescription>
                <p>{error.message}</p>
                {!wrongFile && (
                  <p>What arrived so far is kept; trying again carries on.</p>
                )}
              </AlertDescription>
            </Alert>
          )}
        </CardContent>
        <CardFooter className="justify-end gap-2">
          {wrongFile ? (
            <Button onClick={onBack}>Choose another file</Button>
          ) : (
            <Button variant="outline" onClick={cancel}>
              Cancel upload
            </Button>
          )}
          {error && !wrongFile && (
            <Button
              onClick={() => {
                setError(null)
                setAttempt((value) => value + 1)
              }}
            >
              Try again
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
    ["Upload", "Send the archive to this site."],
    ["Review", "See what it holds and what changes here."],
    ["Import", "Replace this site, then log in again."],
  ] as const

  return (
    <Card className="min-w-0">
      <CardHeader>
        <CardTitle>How importing works</CardTitle>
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
        <AlertTitle>This archive can’t be imported</AlertTitle>
        <AlertDescription>
          <p>
            {archive.isError ? archive.error.message : archive.data.problem}
          </p>
          <Button variant="outline" size="sm" onClick={onBack}>
            Choose another archive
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
            <CardTitle>From this archive to this site</CardTitle>
            <CardDescription className="truncate" title={name}>
              {name}
            </CardDescription>
          </CardHeader>
          <CardContent className="grid grid-cols-1 items-center gap-4 md:grid-cols-[1fr_auto_1fr]">
            <SitePanel label="Archive" site={details.source} />
            <div className="flex justify-center text-muted-foreground">
              <ArrowRightIcon className="size-5 max-md:hidden" />
              <ArrowDownIcon className="size-5 md:hidden" />
            </div>
            <SitePanel label="This site" site={details.destination} />
          </CardContent>
          <CardFooter>
            <p className="text-xs text-muted-foreground">
              {details.source.engine.type === details.destination.engine.type
                ? `Both sites use ${details.destination.engine.label.split(" ")[0]}.`
                : `The archive holds standard SQL, so it loads into ${details.destination.engine.label} even though it came from ${details.source.engine.label}.`}
            </p>
          </CardFooter>
        </Card>

        {details.warnings.length > 0 && (
          <Alert>
            <AlertTriangleIcon />
            <AlertTitle>Worth knowing before you import</AlertTitle>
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
            <CardTitle>Addresses and folders</CardTitle>
            <CardDescription>
              Zipline rewrites these everywhere in the data, including inside
              serialized settings and page-builder content, along with their
              http/https, www, escaped and encoded forms.
            </CardDescription>
          </CardHeader>
          <CardContent className="flex flex-col gap-6">
            {details.replacements.length === 0 ? (
              <p className="text-sm text-muted-foreground">
                The archive came from this same address and folder, so nothing
                needs rewriting.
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
                  Also rewrite post GUIDs
                </FieldLabel>
                <FieldDescription>
                  GUIDs identify posts to feed readers and should stay the same.
                  Turn this on only for a copy that will never publish a feed.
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
            <CardTitle>What’s inside</CardTitle>
            <CardDescription>
              Exported {formatRelativeTime(Date.parse(details.created) / 1000)}
            </CardDescription>
          </CardHeader>
          <CardContent className="flex flex-col gap-3">
            {(
              [
                [
                  "Database",
                  `${formatNumber(details.database.tables)} tables · ${formatNumber(details.database.rows)} rows`,
                ],
                [
                  "Files",
                  `${formatNumber(details.files.count)} · ${formatBytes(details.files.bytes)}`,
                ],
                ["Theme", details.source.theme || "—"],
                ["Active plugins", formatNumber(details.source.plugins)],
                ...(details.source.woocommerce
                  ? [["WooCommerce", details.source.woocommerce]]
                  : []),
                ["Archive", formatBytes(details.size)],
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
              Replace this site
            </CardTitle>
            <CardDescription>
              Importing turns {destination} into the site in this archive.
            </CardDescription>
          </CardHeader>
          <CardContent className="flex flex-col gap-4">
            <ul className="flex list-disc flex-col gap-2 pl-4 text-sm">
              <li>
                The database is replaced, users included. You’ll log in with an
                account from {host(details.source.home)}.
              </li>
              <li>
                Files in wp-content are overwritten with the archive’s. Files
                the archive doesn’t have stay as they are.
              </li>
              <li>
                The current database is kept as a backup you can roll back to.
                Files are not backed up yet, so copy wp-content first if you
                need it.
              </li>
            </ul>
            <Field orientation="horizontal">
              <Checkbox
                id="zipline-understood"
                checked={understood}
                onCheckedChange={(checked) => setUnderstood(checked === true)}
              />
              <FieldLabel htmlFor="zipline-understood" className="font-normal">
                I understand that this replaces {destination}.
              </FieldLabel>
            </Field>
            {busy && (
              <p className="text-sm text-muted-foreground">
                Wait for the running {busy.type} to finish before importing.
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
              {starting ? "Starting…" : "Replace this site"}
            </Button>
            <Button
              variant="ghost"
              size="lg"
              className="w-full"
              onClick={onBack}
            >
              Choose another archive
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
        <Badge variant="outline">WordPress {site.wpVersion}</Badge>
        <Badge variant="outline">PHP {site.phpVersion}</Badge>
      </div>
      <span className="text-xs text-muted-foreground">
        Table prefix {site.prefix}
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
        <AlertTitle>Zipline can’t follow this import</AlertTitle>
        <AlertDescription>
          <p>{runner.fatal.message}</p>
          <p>
            If the import already switched databases, log in with an account
            from the imported site and open Zipline again.
          </p>
          <Button
            variant="outline"
            size="sm"
            nativeButton={false}
            render={<a href={config.loginUrl} />}
          >
            Log in
          </Button>
        </AlertDescription>
      </Alert>
    )
  }

  if (!job) {
    return <ImportSkeleton />
  }

  const swapped = job.result.swapped === true
  const source = job.result.source ? host(job.result.source) : "the source site"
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
                Import complete
              </CardTitle>
              <CardDescription>
                This site now runs the site from {source}. Its users came along,
                so log in with an account from {source}.
              </CardDescription>
            </CardHeader>
            {(job.result.warnings ?? []).length > 0 && (
              <CardContent>
                <Alert>
                  <AlertTriangleIcon />
                  <AlertTitle>Worth checking</AlertTitle>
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
                Log in again
              </Button>
              {job.result.backup && <UndoImport job={job} onStarted={onUndo} />}
            </CardFooter>
          </Card>
        )}

        {swapped && !isFinished(job) && (
          <Alert>
            <LogInIcon />
            <AlertTitle>The new database is live</AlertTitle>
            <AlertDescription>
              You’re logged out of this site now, which is expected: its users
              came from {source}. Keep this tab open while Zipline finishes.
            </AlertDescription>
          </Alert>
        )}

        {job.status === "failed" && (
          <Alert variant="destructive">
            <AlertCircleIcon />
            <AlertTitle>The import stopped</AlertTitle>
            <AlertDescription>
              <p>{job.error}</p>
              <p>
                {swapped
                  ? `The new database is live, but tidying up didn’t finish. Log in with an account from ${source} and check the site.`
                  : filesStarted
                    ? "This site’s database was not changed, but some files from the archive were already written."
                    : "This site was not changed."}
              </p>
              {swapped ? (
                <Button
                  variant="outline"
                  size="sm"
                  nativeButton={false}
                  render={<a href={config.loginUrl} />}
                >
                  Log in
                </Button>
              ) : (
                <Button variant="outline" size="sm" onClick={back}>
                  Back to import
                </Button>
              )}
            </AlertDescription>
          </Alert>
        )}

        {job.status === "cancelled" && (
          <Alert>
            <AlertCircleIcon />
            <AlertTitle>Import cancelled</AlertTitle>
            <AlertDescription>
              <p>
                {filesStarted
                  ? "This site’s database was not changed, but some files from the archive were already written."
                  : "This site was not changed."}
              </p>
              <Button variant="outline" size="sm" onClick={back}>
                Back to import
              </Button>
            </AlertDescription>
          </Alert>
        )}

        <JobProgress
          job={job}
          title={`Importing ${source}`}
          connection={runner.connection}
          retryAt={runner.retryAt}
          onCancel={swapped ? undefined : runner.cancel}
          onRetry={runner.retry}
          cancelLabel="Cancel import"
          cancelDescription={
            filesStarted
              ? "This site keeps its current database. Files already written from the archive stay."
              : "This site stays exactly as it is."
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
  const replaced = formatNumber(job.result.replaced ?? 0)
  const added = formatNumber(job.result.added ?? 0)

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
        Not what you expected? This site’s previous database and the {replaced}{" "}
        files the import replaced are kept, so you can undo it.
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
              Undo this import
            </Button>
          }
        />
        <AlertDialogContent>
          <AlertDialogHeader>
            <AlertDialogTitle>Undo this import?</AlertDialogTitle>
            <AlertDialogDescription>
              Zipline restores this site’s previous database, puts back the{" "}
              {replaced} files the import replaced and removes the {added} it
              added. Anything changed on the site since the import is lost.
            </AlertDialogDescription>
          </AlertDialogHeader>
          <AlertDialogFooter>
            <AlertDialogCancel>Keep the import</AlertDialogCancel>
            <AlertDialogAction variant="destructive" onClick={undo}>
              Undo import
            </AlertDialogAction>
          </AlertDialogFooter>
        </AlertDialogContent>
      </AlertDialog>
      {error && (
        <Alert variant="destructive">
          <AlertCircleIcon />
          <AlertTitle>Couldn’t start undoing the import</AlertTitle>
          <AlertDescription>{error}</AlertDescription>
        </Alert>
      )}
    </>
  )
}

/** A rollback in progress, then how it ended. */
function RollbackJob({
  id,
  onBack,
  onRestart,
}: {
  id: string
  onBack: () => void
  onRestart: (id: string) => void
}) {
  const queryClient = useQueryClient()
  const runner = useJobRunner(id)
  const { job } = runner
  const [restarting, setRestarting] = useState(false)
  const [restartError, setRestartError] = useState<string | null>(null)

  const back = () => {
    void queryClient.invalidateQueries({ queryKey: JOBS_KEY })
    onBack()
  }

  if (runner.fatal) {
    return (
      <Alert variant="destructive">
        <AlertCircleIcon />
        <AlertTitle>Zipline can’t follow this rollback</AlertTitle>
        <AlertDescription>
          <p>{runner.fatal.message}</p>
          <Button
            variant="outline"
            size="sm"
            nativeButton={false}
            render={<a href={config.loginUrl} />}
          >
            Log in
          </Button>
        </AlertDescription>
      </Alert>
    )
  }

  if (!job) {
    return <ImportSkeleton />
  }

  const restored = formatNumber(job.result.restored ?? 0)
  const removed = formatNumber(job.result.removed ?? 0)
  const databaseBack = job.result.database === true

  const restart = async () => {
    setRestarting(true)
    setRestartError(null)

    try {
      const next = await createJob({
        type: "rollback",
        options: { backup: job.result.backup ?? "", confirm: true },
      })
      onRestart(next.id)
    } catch (failure) {
      setRestartError(
        failure instanceof Error ? failure.message : String(failure)
      )
      setRestarting(false)
    }
  }

  return (
    <div className="grid grid-cols-1 items-start gap-6 lg:grid-cols-3">
      <div className="flex min-w-0 flex-col gap-6 lg:col-span-2">
        {job.status === "done" && (
          <Card>
            <CardHeader>
              <CardTitle className="flex items-center gap-2">
                <CircleCheckIcon className="size-5" />
                Import undone
              </CardTitle>
              <CardDescription>
                This site is back to how it was before the import: {restored}{" "}
                files put back, {removed} removed, and its previous database
                restored. Log in with this site’s own accounts.
              </CardDescription>
            </CardHeader>
            <CardFooter className="gap-2">
              <Button
                size="lg"
                nativeButton={false}
                render={<a href={config.loginUrl} />}
              >
                <LogInIcon data-icon="inline-start" />
                Log in
              </Button>
              <Button variant="outline" size="lg" onClick={back}>
                Back to import
              </Button>
            </CardFooter>
          </Card>
        )}

        {databaseBack && !isFinished(job) && (
          <Alert>
            <LogInIcon />
            <AlertTitle>The previous database is live again</AlertTitle>
            <AlertDescription>
              Its own users are back, so this tab may show you as logged out.
              Keep it open while Zipline finishes.
            </AlertDescription>
          </Alert>
        )}

        {job.status === "failed" && (
          <Alert variant="destructive">
            <AlertCircleIcon />
            <AlertTitle>The rollback stopped</AlertTitle>
            <AlertDescription>
              <p>{job.error}</p>
              <p>
                The backup is still there, and running the rollback again
                carries on safely from where it stopped. You can also run{" "}
                <code>wp zipline rollback</code>.
              </p>
              <Button
                variant="outline"
                size="sm"
                disabled={restarting}
                onClick={restart}
              >
                {restarting && <Spinner data-icon="inline-start" />}
                Try again
              </Button>
              {restartError && <p>{restartError}</p>}
            </AlertDescription>
          </Alert>
        )}

        <JobProgress
          job={job}
          title="Undoing the import"
          connection={runner.connection}
          retryAt={runner.retryAt}
          onRetry={runner.retry}
        />
      </div>

      <JobActivity log={runner.log} />
    </div>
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
