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
import { __, _n, _x, sprintf } from "@wordpress/i18n"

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

/** The imported site's host, or null when the backup does not say. */
const host = (url: string | null): string | null => {
  if (!url) {
    return null
  }

  try {
    return new URL(url).host
  } catch {
    return url
  }
}

/** A backup's title: what it was taken before. */
function backupTitle(backup: Backup): string {
  if (backup.created === null) {
    return sprintf(
      /* translators: %s: the backup's table name prefix, such as zlb_ab12cd_. */
      __("Backup tables %s", "zipline"),
      backup.backup
    )
  }

  const source = host(backup.source)

  return source === null
    ? __("Before importing an archive", "zipline")
    : sprintf(
        /* translators: %s: the host name of the imported site, such as example.com. */
        __("Before importing %s", "zipline"),
        source
      )
}

/** One line of facts about a backup: when, how many tables, which files. */
function backupDetails(backup: Backup, created: number): string {
  const files = backup.files

  return sprintf(
    /* translators: 1, 2, 3: three short facts shown side by side, such as a time, a count and a job ID. Keep the separators or use your language’s. */
    __("%1$s · %2$s · %3$s", "zipline"),
    formatRelativeTime(created),
    sprintf(
      /* translators: %s: a number of database tables. */
      _n("%s table", "%s tables", backup.tables, "zipline"),
      formatNumber(backup.tables)
    ),
    files
      ? sprintf(
          /* translators: 1: number of files the import replaced, 2: their size, such as 2 MB, 3: number of files the import added. */
          _n(
            "%1$s file replaced (%2$s), %3$s added",
            "%1$s files replaced (%2$s), %3$s added",
            files.replaced,
            "zipline"
          ),
          formatNumber(files.replaced),
          formatBytes(files.bytes),
          formatNumber(files.added)
        )
      : __("database only", "zipline")
  )
}

/** What rolling back to a backup does, as whole sentences. */
function rollbackDescription(backup: Backup): string {
  const source = host(backup.source)
  const files = backup.files

  if (source !== null && files) {
    return sprintf(
      /* translators: 1: the host name of the imported site, such as example.com, 2: number of files the import replaced, 3: number of files it added. */
      _n(
        "Zipline restores this site’s database from before importing %1$s, puts back the %2$s file the import replaced and removes the %3$s it added. Anything changed on the site since is lost, and you log in with this site’s own accounts afterwards.",
        "Zipline restores this site’s database from before importing %1$s, puts back the %2$s files the import replaced and removes the %3$s it added. Anything changed on the site since is lost, and you log in with this site’s own accounts afterwards.",
        files.replaced,
        "zipline"
      ),
      source,
      formatNumber(files.replaced),
      formatNumber(files.added)
    )
  }

  if (source !== null) {
    return sprintf(
      /* translators: %s: the host name of the imported site, such as example.com. */
      __(
        "Zipline restores this site’s database from before importing %s; files stay as they are, since this import kept no copies of them. Anything changed on the site since is lost, and you log in with this site’s own accounts afterwards.",
        "zipline"
      ),
      source
    )
  }

  if (files) {
    return sprintf(
      /* translators: 1: number of files the import replaced, 2: number of files it added. */
      _n(
        "Zipline restores this site’s database from before importing an archive, puts back the %1$s file the import replaced and removes the %2$s it added. Anything changed on the site since is lost, and you log in with this site’s own accounts afterwards.",
        "Zipline restores this site’s database from before importing an archive, puts back the %1$s files the import replaced and removes the %2$s it added. Anything changed on the site since is lost, and you log in with this site’s own accounts afterwards.",
        files.replaced,
        "zipline"
      ),
      formatNumber(files.replaced),
      formatNumber(files.added)
    )
  }

  return __(
    "Zipline restores this site’s database from before importing an archive; files stay as they are, since this import kept no copies of them. Anything changed on the site since is lost, and you log in with this site’s own accounts afterwards.",
    "zipline"
  )
}

/** What deleting a backup removes, as a whole sentence. */
function deleteDescription(backup: Backup): string {
  return backup.files
    ? sprintf(
        /* translators: 1: number of database tables, 2: size of the kept files, such as 2 MB. */
        _n(
          "Its %1$s database table and %2$s of kept files are removed, and the import it belongs to can no longer be undone.",
          "Its %1$s database tables and %2$s of kept files are removed, and the import it belongs to can no longer be undone.",
          backup.tables,
          "zipline"
        ),
        formatNumber(backup.tables),
        formatBytes(backup.files.bytes)
      )
    : sprintf(
        /* translators: %s: a number of database tables. */
        _n(
          "Its %s database table is removed, and the import it belongs to can no longer be undone.",
          "Its %s database tables are removed, and the import it belongs to can no longer be undone.",
          backup.tables,
          "zipline"
        ),
        formatNumber(backup.tables)
      )
}

/** Why rolling back has to wait, for each kind of job that may be running. */
function busyMessage(type: JobType): string {
  switch (type) {
    case "export":
      return __(
        "An export is in progress; roll back once it has finished.",
        "zipline"
      )
    case "import":
      return __(
        "An import is in progress; roll back once it has finished.",
        "zipline"
      )
    case "check":
      return __(
        "A check is in progress; roll back once it has finished.",
        "zipline"
      )
    case "rollback":
      return __(
        "A rollback is in progress; roll back once it has finished.",
        "zipline"
      )
    case "push":
      return __(
        "A push is in progress; roll back once it has finished.",
        "zipline"
      )
    case "pull":
      return __(
        "A pull is in progress; roll back once it has finished.",
        "zipline"
      )
    case "undo_push":
      return __(
        "An undo of a push is in progress; roll back once it has finished.",
        "zipline"
      )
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
        backLabel={__("Back to backups", "zipline")}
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
        <CardTitle>{__("Backups", "zipline")}</CardTitle>
        <CardDescription>
          {__(
            "Each import keeps the database and the files it replaced, so you can undo it. Only the newest can be rolled back to.",
            "zipline"
          )}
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
              <EmptyTitle>{__("No backups", "zipline")}</EmptyTitle>
              <EmptyDescription>
                {__(
                  "Every import keeps one here, ready to undo it.",
                  "zipline"
                )}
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
            {backupTitle(backup)}
            {backup.latest && (
              <Badge variant="secondary">{__("Newest", "zipline")}</Badge>
            )}
          </span>
          <span className="text-xs text-muted-foreground">
            {backup.created === null
              ? __(
                  "No record: these tables can be deleted, not restored.",
                  "zipline"
                )
              : backupDetails(backup, backup.created)}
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
                  {__("Roll back", "zipline")}
                </Button>
              }
            />
            <AlertDialogContent>
              <AlertDialogHeader>
                <AlertDialogTitle>
                  {__("Roll back this import?", "zipline")}
                </AlertDialogTitle>
                <AlertDialogDescription>
                  {rollbackDescription(backup)}
                </AlertDialogDescription>
              </AlertDialogHeader>
              <AlertDialogFooter>
                <AlertDialogCancel>
                  {__("Keep things as they are", "zipline")}
                </AlertDialogCancel>
                <AlertDialogAction variant="destructive" onClick={rollBack}>
                  {__("Roll back", "zipline")}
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
                aria-label={sprintf(
                  /* translators: %s: the backup's table name prefix, such as zlb_ab12cd_. */
                  __("Delete backup %s", "zipline"),
                  backup.backup
                )}
              >
                {working === "delete" ? <Spinner /> : <Trash2Icon />}
              </Button>
            }
          />
          <AlertDialogContent>
            <AlertDialogHeader>
              <AlertDialogTitle>
                {__("Delete this backup?", "zipline")}
              </AlertDialogTitle>
              <AlertDialogDescription>
                {deleteDescription(backup)}
              </AlertDialogDescription>
            </AlertDialogHeader>
            <AlertDialogFooter>
              <AlertDialogCancel>{__("Keep it", "zipline")}</AlertDialogCancel>
              <AlertDialogAction variant="destructive" onClick={remove}>
                {__("Delete backup", "zipline")}
              </AlertDialogAction>
            </AlertDialogFooter>
          </AlertDialogContent>
        </AlertDialog>
      </div>

      {busy && backup.restorable && (
        <p className="text-xs text-muted-foreground">
          {busyMessage(busy.type)}
        </p>
      )}

      {error && (
        <Alert variant="destructive">
          <AlertCircleIcon />
          <AlertTitle>{__("That didn’t work", "zipline")}</AlertTitle>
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
        <CardTitle>{__("Archives", "zipline")}</CardTitle>
        <CardDescription>
          {__(
            "Exports made here and archives uploaded for import. They stay until you delete them.",
            "zipline"
          )}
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
              <EmptyTitle>{__("No archives", "zipline")}</EmptyTitle>
              <EmptyDescription>
                {__("Exports and uploads show up here.", "zipline")}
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
      </div>
      <Button
        variant="ghost"
        size="sm"
        nativeButton={false}
        render={<a href={archiveDownloadUrl(archive.name)} download />}
      >
        <DownloadIcon data-icon="inline-start" />
        {_x("Download", "verb", "zipline")}
      </Button>
      <ArchiveLinkButton name={archive.name} compact />
      <DeleteArchive archive={archive} />
    </div>
  )
}

function typeLabel(type: JobType): string {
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

function statusLabel(status: JobStatus): string {
  switch (status) {
    case "queued":
      return _x("Starting", "status", "zipline")
    case "running":
      return _x("In progress", "status", "zipline")
    case "done":
      return _x("Done", "status", "zipline")
    case "failed":
      return _x("Failed", "status", "zipline")
    case "cancelled":
      return _x("Cancelled", "status", "zipline")
  }
}

const STATUS_VARIANT: Record<
  JobStatus,
  "default" | "secondary" | "destructive" | "outline"
> = {
  queued: "secondary",
  running: "secondary",
  done: "default",
  failed: "destructive",
  cancelled: "outline",
}

function History({ jobs }: { jobs: UseQueryResult<Job[]> }) {
  return (
    <Card>
      <CardHeader>
        <CardTitle>{__("History", "zipline")}</CardTitle>
        <CardDescription>
          {__(
            "Every export, import, push, pull and rollback, newest first, including those another site started here over a connection. Finished jobs are cleared after the time set in Settings.",
            "zipline"
          )}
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
              <EmptyTitle>{__("Nothing yet", "zipline")}</EmptyTitle>
              <EmptyDescription>
                {__(
                  "Exports, imports, pushes, pulls and rollbacks show up here.",
                  "zipline"
                )}
              </EmptyDescription>
            </EmptyHeader>
          </Empty>
        ) : (
          <Table>
            <TableHeader>
              <TableRow>
                <TableHead>{__("Job", "zipline")}</TableHead>
                <TableHead>{__("Status", "zipline")}</TableHead>
                <TableHead className="hidden md:table-cell">
                  {_x("Started", "table column: when a job started", "zipline")}
                </TableHead>
                <TableHead className="hidden md:table-cell">
                  {_x("Took", "table column: how long a job took", "zipline")}
                </TableHead>
                <TableHead className="hidden w-full md:table-cell">
                  {__("Last message", "zipline")}
                </TableHead>
                <TableHead>
                  <span className="sr-only">{__("Actions", "zipline")}</span>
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
            {typeLabel(job.type)}
            {job.origin === "remote" && (
              <Badge variant="outline">
                {__("From another site", "zipline")}
              </Badge>
            )}
          </span>
          <span className="text-xs text-muted-foreground">{job.id}</span>
          <span className="text-xs text-muted-foreground md:hidden">
            {formatRelativeTime(job.created)}
          </span>
        </div>
      </TableCell>
      <TableCell>
        <Badge variant={STATUS_VARIANT[job.status]}>
          {statusLabel(job.status)}
        </Badge>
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
                aria-label={sprintf(
                  /* translators: %s: a job's ID, such as export-20261220-1a2b3c. */
                  __("Log of %s", "zipline"),
                  job.id
                )}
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
            aria-label={sprintf(
              /* translators: %s: a job's ID, such as export-20261220-1a2b3c. */
              __("Delete %s from the history", "zipline"),
              job.id
            )}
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
      <AlertTitle>{__("Couldn’t load this", "zipline")}</AlertTitle>
      <AlertDescription>
        <p>{error.message}</p>
        <Button variant="outline" size="sm" onClick={retry}>
          {__("Try again", "zipline")}
        </Button>
      </AlertDescription>
    </Alert>
  )
}
