import { useState } from "react"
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
import {
  archiveDownloadUrl,
  createJob,
  isFinished,
  listJobs,
  type ExportOptions,
  type Job,
} from "@/lib/jobs"
import { routeHref } from "@/lib/router"
import { getSettings, SETTINGS_KEY } from "@/lib/settings"

const JOBS_KEY = ["jobs"] as const

type Toggle = {
  key: keyof Omit<ExportOptions, "exclude">
  title: string
  description: (site: SiteInfo) => string
}

// Switches read "include", which is how people think about an export; the
// API's options read "skip".
const TOGGLES: Toggle[] = [
  {
    key: "skip_media",
    title: "Media library",
    description: (site) => {
      const media = site.size.parts.find((part) => part.key === "media")
      return `Images and files in wp-content/uploads${media ? ` (${formatBytes(media.bytes)})` : ""}.`
    },
  },
  {
    key: "skip_inactive_plugins",
    title: "Inactive plugins",
    description: () => "Plugins that are installed but switched off.",
  },
  {
    key: "skip_inactive_themes",
    title: "Inactive themes",
    description: () => "Every theme except the active one and its parent.",
  },
  {
    key: "skip_spam",
    title: "Spam and trashed comments",
    description: () => "Comments marked as spam or moved to the bin.",
  },
  {
    key: "skip_revisions",
    title: "Post revisions",
    description: () => "Earlier saved versions of posts and pages.",
  },
  {
    key: "skip_transients",
    title: "Cached data",
    description: () =>
      "Transients that plugins rebuild on their own. The import clears them anyway.",
  },
]

const DEFAULT_SKIPS: Record<Toggle["key"], boolean> = {
  skip_media: false,
  skip_inactive_plugins: false,
  skip_inactive_themes: false,
  skip_spam: false,
  skip_revisions: false,
  skip_transients: true,
}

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
        <AlertTitle>Couldn’t load the export screen</AlertTitle>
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
            Try again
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
            <CardTitle>What to include</CardTitle>
            <CardDescription>
              The database always travels whole, as standard SQL. Leave out what
              the new site doesn’t need to make the archive smaller.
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
                  Also leave out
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
                  One per line. A folder ends with a slash and starts at the
                  site root; a file name such as *.mp4 matches anywhere. It
                  starts with the defaults from{" "}
                  <a href={routeHref("settings")}>Settings</a>.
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
            <CardTitle>Export this site</CardTitle>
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
                To pack
              </span>
              <span className="font-heading text-3xl font-medium tabular-nums">
                {site.size.complete ? "" : "at least "}
                {formatBytes(estimate)}
              </span>
              <span className="text-xs text-muted-foreground">
                Before compression. Images and video barely shrink; code and the
                database shrink a lot.
              </span>
            </div>
            <p className="text-sm text-muted-foreground">
              The archive imports into any Zipline site, whether it runs MySQL,
              MariaDB or SQLite.
            </p>
            {busy && (
              <Alert>
                <AlertCircleIcon />
                <AlertTitle>
                  {busy.type === "import"
                    ? "An import is in progress"
                    : "Another job is in progress"}
                </AlertTitle>
                <AlertDescription>
                  Wait for it to finish, or cancel it, before exporting.
                </AlertDescription>
              </Alert>
            )}
            {start.isError && (
              <Alert variant="destructive">
                <AlertCircleIcon />
                <AlertTitle>The export didn’t start</AlertTitle>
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
              {start.isPending ? "Starting…" : "Start export"}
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
      description:
        "Each host has its own database details and keys. Zipline notes the extra settings it finds, so you can copy any you need.",
    },
    site.engine.type === "sqlite"
      ? {
          title: "Studio’s SQLite database and loader",
          description:
            "The data travels as standard SQL instead, so the site can land on MySQL or MariaDB.",
        }
      : {
          title: "Database drop-ins",
          description:
            "Host-specific files such as object-cache.php stay with this host.",
        },
    {
      title: "Caches, logs and other backups",
      description:
        "Page caches, debug logs, version control and other backup plugins’ archives.",
    },
    {
      title: "Zipline itself",
      description:
        "The site you import into keeps its own copy of Zipline and its storage.",
    },
  ]

  return (
    <Card>
      <CardHeader>
        <CardTitle>Never included</CardTitle>
        <CardDescription>
          These belong to this server, not to the site, so they always stay
          behind.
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
        <CardTitle>Recent exports</CardTitle>
        <CardDescription>Archives made on this site.</CardDescription>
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
                    {formatBytes(archive.size)} ·{" "}
                    {formatRelativeTime(job.finished ?? job.updated)}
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
                      aria-label={`Download ${archive.name}`}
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
        <AlertTitle>Zipline can’t follow this export</AlertTitle>
        <AlertDescription>
          <p>{runner.fatal.message}</p>
          <Button variant="outline" size="sm" onClick={startOver}>
            Back to export options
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
                Your archive is ready
              </CardTitle>
              <CardDescription>
                Install Zipline on the new site, open Import and upload this
                file. It replaces that site with this one.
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
                Download archive
              </Button>
              <Button size="lg" variant="secondary" onClick={startOver}>
                New export
              </Button>
              <ArchiveLinkButton name={archive.name} />
            </CardFooter>
          </Card>
        )}

        {job.status === "failed" && (
          <Alert variant="destructive">
            <AlertCircleIcon />
            <AlertTitle>The export stopped</AlertTitle>
            <AlertDescription>
              <p>{job.error}</p>
              <p>
                Zipline removed the unfinished archive. The activity list has
                the details.
              </p>
              <Button variant="outline" size="sm" onClick={startOver}>
                Back to export options
              </Button>
            </AlertDescription>
          </Alert>
        )}

        {job.status === "cancelled" && (
          <Alert>
            <AlertCircleIcon />
            <AlertTitle>Export cancelled</AlertTitle>
            <AlertDescription>
              <p>The unfinished archive was removed.</p>
              <Button variant="outline" size="sm" onClick={startOver}>
                New export
              </Button>
            </AlertDescription>
          </Alert>
        )}

        <JobProgress
          job={job}
          title={`Exporting ${site.name || new URL(site.url).host}`}
          connection={runner.connection}
          retryAt={runner.retryAt}
          onCancel={runner.cancel}
          onRetry={runner.retry}
          cancelLabel="Cancel export"
          cancelDescription="The unfinished archive is deleted. This site is not affected."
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
