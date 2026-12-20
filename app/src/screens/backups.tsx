import { useState } from "react"
import {
  useQuery,
  useQueryClient,
  type UseQueryResult,
} from "@tanstack/react-query"
import {
  AlertCircleIcon,
  DatabaseBackupIcon,
  DownloadIcon,
  FileArchiveIcon,
  HistoryIcon,
  RotateCcwIcon,
  ScrollTextIcon,
  Trash2Icon,
} from "lucide-react"

import { ArchiveLinkButton } from "@/components/archive-link"
import { DeleteArchive } from "@/components/delete-archive"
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
import { Separator } from "@/components/ui/separator"
import { Skeleton } from "@/components/ui/skeleton"
import { Spinner } from "@/components/ui/spinner"
import {
  Table,
  TableBody,
  TableCell,
  TableHead,
  TableHeader,
  TableRow,
} from "@/components/ui/table"
import { ARCHIVES_KEY, listArchives, type ArchiveSummary } from "@/lib/archives"
import {
  BACKUPS_KEY,
  deleteBackup,
  listBackups,
  type Backup,
} from "@/lib/backups"
import {
  formatBytes,
  formatDuration,
  formatNumber,
  formatRelativeTime,
} from "@/lib/format"
import {
  archiveDownloadUrl,
  createJob,
  deleteJob,
  isFinished,
  listJobs,
  type Job,
  type JobStatus,
  type JobType,
} from "@/lib/jobs"
import { screenHref } from "@/lib/router"

const JOBS_KEY = ["jobs"] as const

const host = (url: string | null) => {
  if (!url) {
    return "an archive"
  }

  try {
    return new URL(url).host
  } catch {
    return url
  }
}

const message = (failure: unknown) =>
  failure instanceof Error ? failure.message : String(failure)

/**
 * Backups that imports kept (with rollback), the archives on this site, and
 * every job Zipline has run.
 */
export function Backups() {
  const queryClient = useQueryClient()
  const jobs = useQuery({ queryKey: JOBS_KEY, queryFn: () => listJobs(100) })
  // A rollback started here, or one already running.
  const [rollback, setRollback] = useState<string | null>(null)
  const running = jobs.data?.find(
    (job) => job.type === "rollback" && !isFinished(job)
  )
  const following = rollback ?? running?.id ?? null

  if (following) {
    return (
      <RollbackJob
        key={following}
        id={following}
        backLabel="Back to backups"
        onBack={() => {
          setRollback(null)
          void queryClient.invalidateQueries({ queryKey: JOBS_KEY })
          void queryClient.invalidateQueries({ queryKey: BACKUPS_KEY })
        }}
        onRestart={setRollback}
      />
    )
  }

  return (
    <div className="flex flex-col gap-6">
      <BackupList
        busy={jobs.data?.find((job) => !isFinished(job))}
        onRollback={setRollback}
      />
      <ArchiveList />
      <History jobs={jobs} />
    </div>
  )
}

function BackupList({
  busy,
  onRollback,
}: {
  busy?: Job
  onRollback: (id: string) => void
}) {
  const backups = useQuery({ queryKey: BACKUPS_KEY, queryFn: listBackups })

  return (
    <Card>
      <CardHeader>
        <CardTitle>Backups</CardTitle>
        <CardDescription>
          Each import keeps the database and the files it replaced, so you can
          undo it. Only the newest can be rolled back to.
        </CardDescription>
      </CardHeader>
      <CardContent>
        {backups.isPending ? (
          <Skeleton className="h-16 w-full" />
        ) : backups.isError ? (
          <LoadError error={backups.error} retry={() => backups.refetch()} />
        ) : backups.data.length === 0 ? (
          <Empty>
            <EmptyHeader>
              <EmptyMedia variant="icon">
                <DatabaseBackupIcon />
              </EmptyMedia>
              <EmptyTitle>No backups</EmptyTitle>
              <EmptyDescription>
                Every import keeps one here, ready to undo it.
              </EmptyDescription>
            </EmptyHeader>
          </Empty>
        ) : (
          <ul className="flex flex-col gap-4">
            {backups.data.map((backup, index) => (
              <li key={backup.backup} className="flex flex-col gap-4">
                {index > 0 && <Separator />}
                <BackupRow
                  backup={backup}
                  busy={busy}
                  onRollback={onRollback}
                />
              </li>
            ))}
          </ul>
        )}
      </CardContent>
    </Card>
  )
}

function BackupRow({
  backup,
  busy,
  onRollback,
}: {
  backup: Backup
  busy?: Job
  onRollback: (id: string) => void
}) {
  const queryClient = useQueryClient()
  const [working, setWorking] = useState<"rollback" | "delete" | null>(null)
  const [dialog, setDialog] = useState<"rollback" | "delete" | null>(null)
  const [error, setError] = useState<string | null>(null)
  const files = backup.files

  const rollBack = async () => {
    setDialog(null)
    setWorking("rollback")
    setError(null)

    try {
      const job = await createJob({
        type: "rollback",
        options: { backup: backup.backup, confirm: true },
      })
      onRollback(job.id)
    } catch (failure) {
      setError(message(failure))
      setWorking(null)
    }
  }

  const remove = async () => {
    setDialog(null)
    setWorking("delete")
    setError(null)

    try {
      await deleteBackup(backup.backup)
      await queryClient.invalidateQueries({ queryKey: BACKUPS_KEY })
    } catch (failure) {
      setError(message(failure))
      setWorking(null)
    }
  }

  return (
    <div className="flex flex-col gap-3">
      <div className="flex flex-wrap items-center gap-x-2 gap-y-2">
        <DatabaseBackupIcon className="size-5 shrink-0 text-muted-foreground" />
        <div className="flex min-w-0 basis-[calc(100%-2rem)] flex-col gap-0.5 sm:flex-1 sm:basis-0">
          <span className="flex flex-wrap items-center gap-2 text-sm font-medium">
            {backup.created === null
              ? `Backup tables ${backup.backup}`
              : `Before importing ${host(backup.source)}`}
            {backup.latest && <Badge variant="secondary">Newest</Badge>}
          </span>
          <span className="text-xs text-muted-foreground">
            {backup.created === null
              ? "No record: these tables can be deleted, not restored."
              : [
                  formatRelativeTime(backup.created),
                  `${formatNumber(backup.tables)} tables`,
                  files
                    ? `${formatNumber(files.replaced)} files replaced (${formatBytes(files.bytes)}), ${formatNumber(files.added)} added`
                    : "database only",
                ].join(" · ")}
          </span>
        </div>

        {backup.restorable && (
          <AlertDialog
            open={dialog === "rollback"}
            onOpenChange={(open) => setDialog(open ? "rollback" : null)}
          >
            <AlertDialogTrigger
              render={
                <Button
                  variant="secondary"
                  size="sm"
                  disabled={busy !== undefined || working !== null}
                >
                  {working === "rollback" ? (
                    <Spinner data-icon="inline-start" />
                  ) : (
                    <RotateCcwIcon data-icon="inline-start" />
                  )}
                  Roll back
                </Button>
              }
            />
            <AlertDialogContent>
              <AlertDialogHeader>
                <AlertDialogTitle>Roll back this import?</AlertDialogTitle>
                <AlertDialogDescription>
                  Zipline restores this site’s database from before importing{" "}
                  {host(backup.source)}
                  {files
                    ? `, puts back the ${formatNumber(files.replaced)} files the import replaced and removes the ${formatNumber(files.added)} it added`
                    : "; files stay as they are, since this import kept no copies of them"}
                  . Anything changed on the site since is lost, and you log in
                  with this site’s own accounts afterwards.
                </AlertDialogDescription>
              </AlertDialogHeader>
              <AlertDialogFooter>
                <AlertDialogCancel>Keep things as they are</AlertDialogCancel>
                <AlertDialogAction variant="destructive" onClick={rollBack}>
                  Roll back
                </AlertDialogAction>
              </AlertDialogFooter>
            </AlertDialogContent>
          </AlertDialog>
        )}

        <AlertDialog
          open={dialog === "delete"}
          onOpenChange={(open) => setDialog(open ? "delete" : null)}
        >
          <AlertDialogTrigger
            render={
              <Button
                variant="ghost"
                size="icon-sm"
                disabled={busy !== undefined || working !== null}
                aria-label={`Delete backup ${backup.backup}`}
              >
                {working === "delete" ? <Spinner /> : <Trash2Icon />}
              </Button>
            }
          />
          <AlertDialogContent>
            <AlertDialogHeader>
              <AlertDialogTitle>Delete this backup?</AlertDialogTitle>
              <AlertDialogDescription>
                Its {formatNumber(backup.tables)} database tables
                {files
                  ? ` and ${formatBytes(files.bytes)} of kept files`
                  : ""}{" "}
                are removed, and the import it belongs to can no longer be
                undone.
              </AlertDialogDescription>
            </AlertDialogHeader>
            <AlertDialogFooter>
              <AlertDialogCancel>Keep it</AlertDialogCancel>
              <AlertDialogAction variant="destructive" onClick={remove}>
                Delete backup
              </AlertDialogAction>
            </AlertDialogFooter>
          </AlertDialogContent>
        </AlertDialog>
      </div>

      {busy && backup.restorable && (
        <p className="text-xs text-muted-foreground">
          A {busy.type} is in progress; roll back once it has finished.
        </p>
      )}

      {error && (
        <Alert variant="destructive">
          <AlertCircleIcon />
          <AlertTitle>That didn’t work</AlertTitle>
          <AlertDescription>{error}</AlertDescription>
        </Alert>
      )}
    </div>
  )
}

function ArchiveList() {
  const archives = useQuery({ queryKey: ARCHIVES_KEY, queryFn: listArchives })

  return (
    <Card>
      <CardHeader>
        <CardTitle>Archives</CardTitle>
        <CardDescription>
          Exports made here and archives uploaded for import. They stay until
          you delete them.
        </CardDescription>
      </CardHeader>
      <CardContent>
        {archives.isPending ? (
          <Skeleton className="h-16 w-full" />
        ) : archives.isError ? (
          <LoadError error={archives.error} retry={() => archives.refetch()} />
        ) : archives.data.length === 0 ? (
          <Empty>
            <EmptyHeader>
              <EmptyMedia variant="icon">
                <FileArchiveIcon />
              </EmptyMedia>
              <EmptyTitle>No archives</EmptyTitle>
              <EmptyDescription>
                Exports and uploads show up here.
              </EmptyDescription>
            </EmptyHeader>
          </Empty>
        ) : (
          <ul className="flex flex-col gap-4">
            {archives.data.map((archive, index) => (
              <li key={archive.name} className="flex flex-col gap-4">
                {index > 0 && <Separator />}
                <ArchiveRow archive={archive} />
              </li>
            ))}
          </ul>
        )}
      </CardContent>
    </Card>
  )
}

function ArchiveRow({ archive }: { archive: ArchiveSummary }) {
  return (
    <div className="flex flex-wrap items-center gap-x-1 gap-y-2">
      <div className="flex min-w-0 basis-full items-center gap-3 sm:flex-1 sm:basis-0">
        <FileArchiveIcon className="size-5 shrink-0 text-muted-foreground" />
        <div className="flex min-w-0 flex-col gap-0.5">
          <span className="truncate text-sm font-medium" title={archive.name}>
            {archive.name}
          </span>
          <span className="text-xs text-muted-foreground">
            {formatBytes(archive.size)} ·{" "}
            {archive.origin === "export" ? "exported" : "uploaded"}{" "}
            {formatRelativeTime(archive.modified)}
          </span>
        </div>
      </div>
      <Button
        variant="ghost"
        size="sm"
        nativeButton={false}
        render={<a href={archiveDownloadUrl(archive.name)} download />}
      >
        <DownloadIcon data-icon="inline-start" />
        Download
      </Button>
      <ArchiveLinkButton name={archive.name} compact />
      <DeleteArchive archive={archive} />
    </div>
  )
}

const TYPE_LABEL: Record<JobType, string> = {
  export: "Export",
  import: "Import",
  check: "Check",
  rollback: "Rollback",
  push: "Push",
  pull: "Pull",
  undo_push: "Undo push",
}

const STATUS: Record<
  JobStatus,
  {
    label: string
    variant: "default" | "secondary" | "destructive" | "outline"
  }
> = {
  queued: { label: "Starting", variant: "secondary" },
  running: { label: "In progress", variant: "secondary" },
  done: { label: "Done", variant: "default" },
  failed: { label: "Failed", variant: "destructive" },
  cancelled: { label: "Cancelled", variant: "outline" },
}

function History({ jobs }: { jobs: UseQueryResult<Job[]> }) {
  return (
    <Card>
      <CardHeader>
        <CardTitle>History</CardTitle>
        <CardDescription>
          Every export, import, push, pull and rollback, newest first, including
          those another site started here over a connection. Finished jobs are
          cleared after the time set in Settings.
        </CardDescription>
      </CardHeader>
      <CardContent>
        {jobs.isPending ? (
          <Skeleton className="h-32 w-full" />
        ) : jobs.isError ? (
          <LoadError error={jobs.error} retry={() => jobs.refetch()} />
        ) : jobs.data.length === 0 ? (
          <Empty>
            <EmptyHeader>
              <EmptyMedia variant="icon">
                <HistoryIcon />
              </EmptyMedia>
              <EmptyTitle>Nothing yet</EmptyTitle>
              <EmptyDescription>
                Exports, imports, pushes, pulls and rollbacks show up here.
              </EmptyDescription>
            </EmptyHeader>
          </Empty>
        ) : (
          <Table>
            <TableHeader>
              <TableRow>
                <TableHead>Job</TableHead>
                <TableHead>Status</TableHead>
                <TableHead className="hidden md:table-cell">Started</TableHead>
                <TableHead className="hidden md:table-cell">Took</TableHead>
                <TableHead className="hidden w-full md:table-cell">
                  Last message
                </TableHead>
                <TableHead>
                  <span className="sr-only">Actions</span>
                </TableHead>
              </TableRow>
            </TableHeader>
            <TableBody>
              {jobs.data.map((job) => (
                <HistoryRow key={job.id} job={job} />
              ))}
            </TableBody>
          </Table>
        )}
      </CardContent>
    </Card>
  )
}

function HistoryRow({ job }: { job: Job }) {
  const queryClient = useQueryClient()
  const [deleting, setDeleting] = useState(false)
  const status = STATUS[job.status]
  const finished = isFinished(job)

  const remove = async () => {
    setDeleting(true)

    try {
      await deleteJob(job.id)
      await queryClient.invalidateQueries({ queryKey: JOBS_KEY })
    } catch {
      setDeleting(false)
    }
  }

  return (
    <TableRow>
      <TableCell>
        <div className="flex flex-col">
          <span className="flex items-center gap-2 font-medium">
            {TYPE_LABEL[job.type]}
            {job.origin === "remote" && (
              <Badge variant="outline">From another site</Badge>
            )}
          </span>
          <span className="text-xs text-muted-foreground">{job.id}</span>
          <span className="text-xs text-muted-foreground md:hidden">
            {formatRelativeTime(job.created)}
          </span>
        </div>
      </TableCell>
      <TableCell>
        <Badge variant={status.variant}>{status.label}</Badge>
      </TableCell>
      <TableCell className="hidden text-muted-foreground md:table-cell">
        {formatRelativeTime(job.created)}
      </TableCell>
      <TableCell className="hidden text-muted-foreground tabular-nums md:table-cell">
        {finished && job.finished !== null
          ? formatDuration(job.finished - job.created)
          : "–"}
      </TableCell>
      <TableCell className="hidden max-w-0 md:table-cell">
        <span
          className="block truncate text-muted-foreground"
          title={job.error ?? job.message}
        >
          {job.error ?? job.message}
        </span>
      </TableCell>
      <TableCell>
        <div className="flex justify-end gap-1">
          <Button
            variant="ghost"
            size="icon-sm"
            nativeButton={false}
            render={
              <a
                href={screenHref("logs", { job: job.id })}
                aria-label={`Log of ${job.id}`}
              />
            }
          >
            <ScrollTextIcon />
          </Button>
          <Button
            variant="ghost"
            size="icon-sm"
            disabled={!finished || deleting}
            onClick={remove}
            aria-label={`Delete ${job.id} from the history`}
          >
            {deleting ? <Spinner /> : <Trash2Icon />}
          </Button>
        </div>
      </TableCell>
    </TableRow>
  )
}

function LoadError({ error, retry }: { error: Error; retry: () => void }) {
  return (
    <Alert variant="destructive">
      <AlertCircleIcon />
      <AlertTitle>Couldn’t load this</AlertTitle>
      <AlertDescription>
        <p>{error.message}</p>
        <Button variant="outline" size="sm" onClick={retry}>
          Try again
        </Button>
      </AlertDescription>
    </Alert>
  )
}
