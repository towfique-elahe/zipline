import { useState } from "react"
import { __, sprintf } from "@wordpress/i18n"
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query"
import {
  AlertCircleIcon,
  ArchiveIcon,
  CircleCheckIcon,
  DatabaseIcon,
  DownloadIcon,
  FileArchiveIcon,
  ShieldCheckIcon,
} from "lucide-react"

import { ArchiveLinkButton } from "@/components/archive-link"
import { JobActivity, JobProgress } from "@/components/job-progress"
import { Alert, AlertDescription, AlertTitle } from "@/components/ui/alert"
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
import {
  Field,
  FieldContent,
  FieldDescription,
  FieldGroup,
  FieldLabel,
  FieldSeparator,
  FieldSet,
} from "@/components/ui/field"
import { Separator } from "@/components/ui/separator"
import { Skeleton } from "@/components/ui/skeleton"
import { Spinner } from "@/components/ui/spinner"
import { Switch } from "@/components/ui/switch"
import { Textarea } from "@/components/ui/textarea"
import { useJobRunner } from "@/hooks/use-job-runner"
import { useSite, type SiteInfo } from "@/hooks/use-site"
import { formatBytes, formatRelativeTime } from "@/lib/format"
import { interpolate } from "@/lib/interpolate"
import {
  archiveDownloadUrl,
  createJob,
  isFinished,
  listJobs,
  type Job,
} from "@/lib/jobs"
import { routeHref } from "@/lib/router"
import { DEFAULT_SKIPS, TOGGLES } from "@/lib/export-options"
import { getSettings, SETTINGS_KEY } from "@/lib/settings"

const JOBS_KEY = ["jobs"] as const

export function Export() {
  const site = useSite()
  const jobs = useQuery({ queryKey: JOBS_KEY, queryFn: () => listJobs(20) })
  // undefined: follow whatever export is running; null: show the options.
  const [selected, setSelected] = useState<string | null | undefined>()

  if (site.isPending || jobs.isPending) {
    return <ExportSkeleton />
  }

  if (site.isError || jobs.isError) {
    const error = site.error ?? jobs.error

    return (
      <Alert variant="destructive">
        <AlertCircleIcon />
        <AlertTitle>
          {__("Couldn’t load the export screen", "zipline")}
        </AlertTitle>
        <AlertDescription>
          <p>{error?.message}</p>
          <Button
            variant="outline"
            size="sm"
            onClick={() => {
              void site.refetch()
              void jobs.refetch()
            }}
          >
            {__("Try again", "zipline")}
          </Button>
        </AlertDescription>
      </Alert>
    )
  }

  const active = jobs.data.find((job) => !isFinished(job))
  const current =
    selected === undefined
      ? active?.type === "export"
        ? active.id
        : null
      : selected

  if (current) {
    return (
      <ExportJob
        key={current}
        id={current}
        site={site.data}
        onNew={() => setSelected(null)}
      />
    )
  }

  return (
    <ExportForm
      site={site.data}
      jobs={jobs.data}
      busy={active}
      onStarted={(job) => setSelected(job.id)}
    />
  )
}

function ExportForm({
  site,
  jobs,
  busy,
  onStarted,
}: {
  site: SiteInfo
  jobs: Job[]
  busy?: Job
  onStarted: (job: Job) => void
}) {
  const queryClient = useQueryClient()
  const [skips, setSkips] = useState(DEFAULT_SKIPS)
  // null until edited: the field starts with the defaults from Settings.
  const [edited, setEdited] = useState<string | null>(null)
  const settings = useQuery({ queryKey: SETTINGS_KEY, queryFn: getSettings })
  const exclude = edited ?? (settings.data?.settings.exclude ?? []).join("\n")

  const start = useMutation({
    mutationFn: () =>
      createJob({
        type: "export",
        options: {
          ...skips,
          exclude: exclude
            .split("\n")
            .map((line) => line.trim())
            .filter(Boolean),
        },
      }),
    onSuccess: (job) => {
      void queryClient.invalidateQueries({ queryKey: JOBS_KEY })
      onStarted(job)
    },
  })

  const media = site.size.parts.find((part) => part.key === "media")
  const estimate =
    site.size.total - (skips.skip_media ? (media?.bytes ?? 0) : 0)
  const recent = jobs
    .filter((job) => job.type === "export" && job.result.archive)
    .slice(0, 3)

  return (
    <div className="grid grid-cols-1 items-start gap-6 lg:grid-cols-3">
      <div className="flex min-w-0 flex-col gap-6 lg:col-span-2">
        <Card>
          <CardHeader>
            <CardTitle>{__("What to include", "zipline")}</CardTitle>
            <CardDescription>
              {__(
                "The database always travels whole, as standard SQL. Leave out what the new site doesn’t need to make the archive smaller.",
                "zipline"
              )}
            </CardDescription>
          </CardHeader>
          <CardContent>
            <FieldGroup>
              <FieldSet>
                <FieldGroup className="gap-5">
                  {TOGGLES.map((toggle) => (
                    <Field key={toggle.key} orientation="horizontal">
                      <FieldContent>
                        <FieldLabel htmlFor={`zipline-${toggle.key}`}>
                          {toggle.title}
                        </FieldLabel>
                        <FieldDescription>
                          {toggle.description(site)}
                        </FieldDescription>
                      </FieldContent>
                      <Switch
                        id={`zipline-${toggle.key}`}
                        checked={!skips[toggle.key]}
                        onCheckedChange={(checked) =>
                          setSkips((value) => ({
                            ...value,
                            [toggle.key]: !checked,
                          }))
                        }
                      />
                    </Field>
                  ))}
                </FieldGroup>
              </FieldSet>
              <FieldSeparator />
              <Field>
                <FieldLabel htmlFor="zipline-exclude">
                  {__("Also leave out", "zipline")}
                </FieldLabel>
                <Textarea
                  id="zipline-exclude"
                  value={exclude}
                  onChange={(event) => setEdited(event.target.value)}
                  placeholder={"wp-content/uploads/2019/\n*.mp4"}
                  rows={3}
                  spellCheck={false}
                  className="font-mono"
                />
                <FieldDescription>
                  {interpolate(
                    __(
                      "One per line. A folder ends with a slash and starts at the site root; a file name such as *.mp4 matches anywhere. It starts with the defaults from <a>Settings</a>.",
                      "zipline"
                    ),
                    { a: <a href={routeHref("settings")} /> }
                  )}
                </FieldDescription>
              </Field>
            </FieldGroup>
          </CardContent>
        </Card>

        <NeverIncluded site={site} />
      </div>

      <div className="flex min-w-0 flex-col gap-6">
        <Card>
          <CardHeader>
            <CardTitle>{__("Export this site", "zipline")}</CardTitle>
            <CardDescription className="truncate">
              {new URL(site.url).host}
            </CardDescription>
            <CardAction>
              <Badge variant="secondary">
                <DatabaseIcon data-icon="inline-start" />
                {site.engine.label}
              </Badge>
            </CardAction>
          </CardHeader>
          <CardContent className="flex flex-col gap-4">
            <div className="flex flex-col gap-1">
              <span className="text-xs tracking-wide text-muted-foreground uppercase">
                {__("To pack", "zipline")}
              </span>
              <span className="font-heading text-3xl font-medium tabular-nums">
                {site.size.complete
                  ? formatBytes(estimate)
                  : sprintf(
                      /* translators: %s: a size, such as 336 MB. */
                      __("at least %s", "zipline"),
                      formatBytes(estimate)
                    )}
              </span>
              <span className="text-xs text-muted-foreground">
                {__(
                  "Before compression. Images and video barely shrink; code and the database shrink a lot.",
                  "zipline"
                )}
              </span>
            </div>
            <p className="text-sm text-muted-foreground">
              {__(
                "The archive imports into any Zipline site, whether it runs MySQL, MariaDB or SQLite.",
                "zipline"
              )}
            </p>
            {busy && (
              <Alert>
                <AlertCircleIcon />
                <AlertTitle>
                  {busy.type === "import"
                    ? __("An import is in progress", "zipline")
                    : __("Another job is in progress", "zipline")}
                </AlertTitle>
                <AlertDescription>
                  {__(
                    "Wait for it to finish, or cancel it, before exporting.",
                    "zipline"
                  )}
                </AlertDescription>
              </Alert>
            )}
            {start.isError && (
              <Alert variant="destructive">
                <AlertCircleIcon />
                <AlertTitle>
                  {__("The export didn’t start", "zipline")}
                </AlertTitle>
                <AlertDescription>{start.error.message}</AlertDescription>
              </Alert>
            )}
          </CardContent>
          <CardFooter>
            <Button
              size="lg"
              className="w-full"
              disabled={start.isPending || busy !== undefined}
              onClick={() => start.mutate()}
            >
              {start.isPending ? (
                <Spinner data-icon="inline-start" />
              ) : (
                <ArchiveIcon data-icon="inline-start" />
              )}
              {start.isPending
                ? __("Starting…", "zipline")
                : __("Start export", "zipline")}
            </Button>
          </CardFooter>
        </Card>

        {recent.length > 0 && <RecentExports jobs={recent} />}
      </div>
    </div>
  )
}

function NeverIncluded({ site }: { site: SiteInfo }) {
  const items = [
    {
      title: "wp-config.php",
      description: __(
        "Each host has its own database details and keys. Zipline notes the extra settings it finds, so you can copy any you need.",
        "zipline"
      ),
    },
    site.engine.type === "sqlite"
      ? {
          title: __("Studio’s SQLite database and loader", "zipline"),
          description: __(
            "The data travels as standard SQL instead, so the site can land on MySQL or MariaDB.",
            "zipline"
          ),
        }
      : {
          title: __("Database drop-ins", "zipline"),
          description: __(
            "Host-specific files such as object-cache.php stay with this host.",
            "zipline"
          ),
        },
    {
      title: __("Caches, logs and other backups", "zipline"),
      description: __(
        "Page caches, debug logs, version control and other backup plugins’ archives.",
        "zipline"
      ),
    },
    {
      title: __("Zipline itself", "zipline"),
      description: __(
        "The site you import into keeps its own copy of Zipline and its storage.",
        "zipline"
      ),
    },
  ]

  return (
    <Card>
      <CardHeader>
        <CardTitle>{__("Never included", "zipline")}</CardTitle>
        <CardDescription>
          {__(
            "These belong to this server, not to the site, so they always stay behind.",
            "zipline"
          )}
        </CardDescription>
      </CardHeader>
      <CardContent>
        <ul className="grid grid-cols-1 gap-4 sm:grid-cols-2">
          {items.map((item) => (
            <li key={item.title} className="flex gap-3">
              <ShieldCheckIcon className="mt-0.5 size-4 shrink-0 text-muted-foreground" />
              <div className="flex flex-col gap-1">
                <span className="text-sm font-medium">{item.title}</span>
                <span className="text-sm text-muted-foreground">
                  {item.description}
                </span>
              </div>
            </li>
          ))}
        </ul>
      </CardContent>
    </Card>
  )
}

function RecentExports({ jobs }: { jobs: Job[] }) {
  return (
    <Card>
      <CardHeader>
        <CardTitle>{__("Recent exports", "zipline")}</CardTitle>
        <CardDescription>
          {__("Archives made on this site.", "zipline")}
        </CardDescription>
      </CardHeader>
      <CardContent className="flex flex-col gap-4">
        {jobs.map((job, index) => {
          const archive = job.result.archive!

          return (
            <div key={job.id} className="flex flex-col gap-4">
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
                    {sprintf(
                      /* translators: 1, 2: two short facts shown side by side, such as a size and a time. Keep the separator or use your language’s. */
                      __("%1$s · %2$s", "zipline"),
                      formatBytes(archive.size),
                      formatRelativeTime(job.finished ?? job.updated)
                    )}
                  </span>
                </div>
                <Button
                  variant="ghost"
                  size="icon-sm"
                  nativeButton={false}
                  render={
                    <a
                      href={archiveDownloadUrl(archive.name)}
                      download
                      aria-label={sprintf(
                        /* translators: %s: an archive's file name. */
                        __("Download %s", "zipline"),
                        archive.name
                      )}
                    />
                  }
                >
                  <DownloadIcon />
                </Button>
              </div>
            </div>
          )
        })}
      </CardContent>
    </Card>
  )
}

function ExportJob({
  id,
  site,
  onNew,
}: {
  id: string
  site: SiteInfo
  onNew: () => void
}) {
  const queryClient = useQueryClient()
  const runner = useJobRunner(id)
  const { job } = runner

  const startOver = () => {
    void queryClient.invalidateQueries({ queryKey: JOBS_KEY })
    onNew()
  }

  if (runner.fatal) {
    return (
      <Alert variant="destructive">
        <AlertCircleIcon />
        <AlertTitle>
          {__("Zipline can’t follow this export", "zipline")}
        </AlertTitle>
        <AlertDescription>
          <p>{runner.fatal.message}</p>
          <Button variant="outline" size="sm" onClick={startOver}>
            {__("Back to export options", "zipline")}
          </Button>
        </AlertDescription>
      </Alert>
    )
  }

  if (!job) {
    return <ExportSkeleton />
  }

  const archive = job.result.archive

  return (
    <div className="grid grid-cols-1 items-start gap-6 lg:grid-cols-3">
      <div className="flex min-w-0 flex-col gap-6 lg:col-span-2">
        {job.status === "done" && archive && (
          <Card>
            <CardHeader>
              <CardTitle className="flex items-center gap-2">
                <CircleCheckIcon className="size-5" />
                {__("Your archive is ready", "zipline")}
              </CardTitle>
              <CardDescription>
                {__(
                  "Install Zipline on the new site, open Import and upload this file. It replaces that site with this one.",
                  "zipline"
                )}
              </CardDescription>
            </CardHeader>
            <CardContent>
              <div className="flex items-center gap-3 rounded-xl bg-muted p-4">
                <FileArchiveIcon className="size-6 shrink-0 text-muted-foreground" />
                <div className="flex min-w-0 flex-1 flex-col">
                  <span className="truncate font-medium">{archive.name}</span>
                  <span className="text-sm text-muted-foreground">
                    {formatBytes(archive.size)}
                  </span>
                </div>
              </div>
            </CardContent>
            <CardFooter className="flex-wrap gap-2">
              <Button
                size="lg"
                nativeButton={false}
                render={<a href={archiveDownloadUrl(archive.name)} download />}
              >
                <DownloadIcon data-icon="inline-start" />
                {__("Download archive", "zipline")}
              </Button>
              <Button size="lg" variant="secondary" onClick={startOver}>
                {__("New export", "zipline")}
              </Button>
              <ArchiveLinkButton name={archive.name} />
            </CardFooter>
          </Card>
        )}

        {job.status === "failed" && (
          <Alert variant="destructive">
            <AlertCircleIcon />
            <AlertTitle>{__("The export stopped", "zipline")}</AlertTitle>
            <AlertDescription>
              <p>{job.error}</p>
              <p>
                {__(
                  "Zipline removed the unfinished archive. The activity list has the details.",
                  "zipline"
                )}
              </p>
              <Button variant="outline" size="sm" onClick={startOver}>
                {__("Back to export options", "zipline")}
              </Button>
            </AlertDescription>
          </Alert>
        )}

        {job.status === "cancelled" && (
          <Alert>
            <AlertCircleIcon />
            <AlertTitle>{__("Export cancelled", "zipline")}</AlertTitle>
            <AlertDescription>
              <p>{__("The unfinished archive was removed.", "zipline")}</p>
              <Button variant="outline" size="sm" onClick={startOver}>
                {__("New export", "zipline")}
              </Button>
            </AlertDescription>
          </Alert>
        )}

        <JobProgress
          job={job}
          title={sprintf(
            /* translators: %s: the site's name, or its host name such as example.com. */
            __("Exporting %s", "zipline"),
            site.name || new URL(site.url).host
          )}
          connection={runner.connection}
          retryAt={runner.retryAt}
          onCancel={runner.cancel}
          onRetry={runner.retry}
          cancelLabel={__("Cancel export", "zipline")}
          cancelTitle={__("Cancel the export?", "zipline")}
          cancelDescription={__(
            "The unfinished archive is deleted. This site is not affected.",
            "zipline"
          )}
        />
      </div>

      <JobActivity log={runner.log} />
    </div>
  )
}

function ExportSkeleton() {
  return (
    <div className="grid grid-cols-1 gap-6 lg:grid-cols-3">
      <Skeleton className="h-[28rem] rounded-2xl bg-card lg:col-span-2" />
      <Skeleton className="h-80 rounded-2xl bg-card" />
    </div>
  )
}
