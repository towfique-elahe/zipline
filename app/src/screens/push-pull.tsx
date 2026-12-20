import { useState } from "react"
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query"
import {
  AlertCircleIcon,
  AlertTriangleIcon,
  ArrowDownIcon,
  ArrowDownToLineIcon,
  ArrowRightIcon,
  ArrowUpFromLineIcon,
  CircleCheckIcon,
  DatabaseIcon,
  DownloadIcon,
  ExternalLinkIcon,
  LogInIcon,
  PlugIcon,
  Undo2Icon,
} from "lucide-react"

import { ArchiveLinkButton } from "@/components/archive-link"
import { JobActivity, JobProgress } from "@/components/job-progress"
import { RollbackJob } from "@/components/rollback-job"
import { ServerChecks } from "@/components/server-checks"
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
  CardFooter,
  CardHeader,
  CardTitle,
} from "@/components/ui/card"
import { Checkbox } from "@/components/ui/checkbox"
import {
  Empty,
  EmptyContent,
  EmptyDescription,
  EmptyHeader,
  EmptyMedia,
  EmptyTitle,
} from "@/components/ui/empty"
import {
  Field,
  FieldContent,
  FieldDescription,
  FieldGroup,
  FieldLabel,
  FieldSeparator,
} from "@/components/ui/field"
import {
  Select,
  SelectContent,
  SelectGroup,
  SelectItem,
  SelectTrigger,
  SelectValue,
} from "@/components/ui/select"
import { Skeleton } from "@/components/ui/skeleton"
import { Spinner } from "@/components/ui/spinner"
import { Switch } from "@/components/ui/switch"
import { Textarea } from "@/components/ui/textarea"
import { ToggleGroup, ToggleGroupItem } from "@/components/ui/toggle-group"
import { useJobRunner } from "@/hooks/use-job-runner"
import { useSite, type SiteInfo } from "@/hooks/use-site"
import { config } from "@/lib/config"
import {
  checkConnection,
  CONNECTIONS_KEY,
  connectionName,
  host,
  listConnections,
  type CheckedConnection,
  type Connection,
} from "@/lib/connections"
import { DEFAULT_SKIPS, TOGGLES } from "@/lib/export-options"
import { formatBytes, formatNumber } from "@/lib/format"
import {
  archiveDownloadUrl,
  createJob,
  isFinished,
  listJobs,
  undoImport,
  type Job,
} from "@/lib/jobs"
import { replaceHashParam, routeHref, useHashParam } from "@/lib/router"
import { getSettings, SETTINGS_KEY } from "@/lib/settings"
import { ConnectError, FileFallback } from "@/screens/connections"

const JOBS_KEY = ["jobs"] as const

/**
 * Seconds per tick for push and pull. Each of their ticks drives a tick on
 * the other site, which has to end a few seconds before this one; longer
 * slices let it do real work each time.
 */
const REMOTE_SLICE_SECONDS = 12

type Mode = "push" | "pull"

type Stage =
  | { kind: "setup" }
  | { kind: "job"; id: string }
  | { kind: "rollback"; id: string }

export function PushPull() {
  const jobs = useQuery({ queryKey: JOBS_KEY, queryFn: () => listJobs(20) })
  // undefined: follow a running push, pull or undo, if any.
  const [stage, setStage] = useState<Stage | undefined>()

  if (jobs.isPending) {
    return <PushPullSkeleton />
  }

  if (jobs.isError) {
    return (
      <Alert variant="destructive">
        <AlertCircleIcon />
        <AlertTitle>Couldn’t load push and pull</AlertTitle>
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
  const followed =
    active && ["push", "pull", "undo_push"].includes(active.type)
      ? active
      : undefined
  const current: Stage =
    stage ?? (followed ? { kind: "job", id: followed.id } : { kind: "setup" })
  const setup = () => setStage({ kind: "setup" })

  switch (current.kind) {
    case "job":
      return (
        <RemoteJob
          key={current.id}
          id={current.id}
          onBack={setup}
          onFollow={(id) => setStage({ kind: "job", id })}
          onRollback={(id) => setStage({ kind: "rollback", id })}
        />
      )
    case "rollback":
      return (
        <RollbackJob
          key={current.id}
          id={current.id}
          onBack={setup}
          onRestart={(id) => setStage({ kind: "rollback", id })}
          backLabel="Back to push & pull"
        />
      )
    default:
      return (
        <Setup
          busy={active}
          onStarted={(job) => setStage({ kind: "job", id: job.id })}
        />
      )
  }
}

function Setup({
  busy,
  onStarted,
}: {
  busy?: Job
  onStarted: (job: Job) => void
}) {
  const site = useSite()
  const connections = useQuery({
    queryKey: CONNECTIONS_KEY,
    queryFn: listConnections,
  })
  const mode: Mode = useHashParam("mode") === "pull" ? "pull" : "push"
  const asked = useHashParam("connection")

  if (site.isPending || connections.isPending) {
    return <PushPullSkeleton />
  }

  if (site.isError || connections.isError) {
    return (
      <Alert variant="destructive">
        <AlertCircleIcon />
        <AlertTitle>Couldn’t load push and pull</AlertTitle>
        <AlertDescription>
          {(site.error ?? connections.error)?.message}
        </AlertDescription>
      </Alert>
    )
  }

  if (connections.data.length === 0) {
    return (
      <Card>
        <CardContent>
          <Empty>
            <EmptyHeader>
              <EmptyMedia variant="icon">
                <PlugIcon />
              </EmptyMedia>
              <EmptyTitle>Connect a site first</EmptyTitle>
              <EmptyDescription>
                Create a connection key on the other site, usually your live
                one, and add it on the Connections screen. Then you can push
                this site there, or pull it here.
              </EmptyDescription>
            </EmptyHeader>
            <EmptyContent>
              <Button
                nativeButton={false}
                render={<a href={routeHref("connections")} />}
              >
                <PlugIcon data-icon="inline-start" />
                Go to Connections
              </Button>
            </EmptyContent>
          </Empty>
        </CardContent>
      </Card>
    )
  }

  const connection =
    connections.data.find((item) => item.id === asked) ?? connections.data[0]

  return (
    <SetupForm
      key={`${mode}-${connection.id}`}
      mode={mode}
      site={site.data}
      connection={connection}
      connections={connections.data}
      busy={busy}
      onStarted={onStarted}
    />
  )
}

function SetupForm({
  mode,
  site,
  connection,
  connections,
  busy,
  onStarted,
}: {
  mode: Mode
  site: SiteInfo
  connection: Connection
  connections: Connection[]
  busy?: Job
  onStarted: (job: Job) => void
}) {
  const queryClient = useQueryClient()
  const check = useQuery({
    queryKey: [...CONNECTIONS_KEY, connection.id, "check"],
    queryFn: () => checkConnection(connection.id),
    retry: false,
    staleTime: 30_000,
  })
  const settings = useQuery({ queryKey: SETTINGS_KEY, queryFn: getSettings })
  const [skips, setSkips] = useState(DEFAULT_SKIPS)
  // A push starts with this site's default exclusions; a pull with none
  // (the other site's own defaults apply there).
  const [edited, setEdited] = useState<string | null>(null)
  const exclude =
    edited ??
    (mode === "push" ? (settings.data?.settings.exclude ?? []).join("\n") : "")
  const [replaceGuids, setReplaceGuids] = useState(false)
  const [keepArchive, setKeepArchive] = useState(false)
  const [understood, setUnderstood] = useState(false)

  const start = useMutation({
    mutationFn: () =>
      createJob({
        type: mode,
        options: {
          connection: connection.id,
          confirm: true,
          ...skips,
          exclude: exclude
            .split("\n")
            .map((line) => line.trim())
            .filter(Boolean),
          replace_guids: replaceGuids,
          keep_archive: keepArchive,
        },
      }),
    onSuccess: (job) => {
      void queryClient.invalidateQueries({ queryKey: JOBS_KEY })
      onStarted(job)
    },
  })

  const remoteName = connectionName(connection)
  const remoteHost = host(connection.site.home || connection.api)
  const thisHost = host(site.url)
  const target = mode === "push" ? remoteHost : thisHost
  const handshake = check.data?.handshake
  const remoteBusy = handshake?.job ?? null
  const remoteBlocked = (handshake?.checks ?? []).some(
    (item) => item.level === "error"
  )
  const ready = check.isSuccess && !remoteBusy && !remoteBlocked && !busy

  return (
    <div className="grid grid-cols-1 items-start gap-6 lg:grid-cols-3">
      <div className="flex min-w-0 flex-col gap-6 lg:col-span-2">
        <Card>
          <CardHeader>
            <CardTitle>Where to</CardTitle>
            <CardDescription>
              {mode === "push"
                ? "Send this site to another one, replacing it there."
                : "Bring another site here, replacing this one."}
            </CardDescription>
          </CardHeader>
          <CardContent className="flex flex-col gap-6">
            <div className="flex flex-wrap items-end gap-4">
              <Field className="w-auto">
                <FieldLabel>Direction</FieldLabel>
                <ToggleGroup
                  value={[mode]}
                  onValueChange={(value) =>
                    value[0] && replaceHashParam("mode", value[0] as string)
                  }
                  variant="outline"
                  aria-label="Direction"
                >
                  <ToggleGroupItem value="push">
                    <ArrowUpFromLineIcon data-icon="inline-start" />
                    Push
                  </ToggleGroupItem>
                  <ToggleGroupItem value="pull">
                    <ArrowDownToLineIcon data-icon="inline-start" />
                    Pull
                  </ToggleGroupItem>
                </ToggleGroup>
              </Field>
              <Field className="min-w-56 flex-1">
                <FieldLabel htmlFor="zipline-remote-site">
                  Other site
                </FieldLabel>
                <Select
                  items={Object.fromEntries(
                    connections.map((item) => [item.id, connectionName(item)])
                  )}
                  value={connection.id}
                  onValueChange={(value) =>
                    replaceHashParam("connection", value as string)
                  }
                >
                  <SelectTrigger id="zipline-remote-site" className="w-full">
                    <SelectValue />
                  </SelectTrigger>
                  <SelectContent>
                    <SelectGroup>
                      {connections.map((item) => (
                        <SelectItem key={item.id} value={item.id}>
                          {connectionName(item)}
                        </SelectItem>
                      ))}
                    </SelectGroup>
                  </SelectContent>
                </Select>
              </Field>
            </div>

            <div className="grid grid-cols-1 items-center gap-4 md:grid-cols-[1fr_auto_1fr]">
              {mode === "push" ? (
                <>
                  <LocalPanel site={site} />
                  <Arrow />
                  <RemotePanel check={check} connection={connection} />
                </>
              ) : (
                <>
                  <RemotePanel check={check} connection={connection} />
                  <Arrow />
                  <LocalPanel site={site} />
                </>
              )}
            </div>

            {check.isError && <ConnectError error={check.error} />}
            {handshake && (
              <ServerChecks
                checks={handshake.checks ?? []}
                where={remoteHost}
              />
            )}
            {remoteBusy && (
              <Alert>
                <AlertCircleIcon />
                <AlertTitle>{remoteName} is busy</AlertTitle>
                <AlertDescription>
                  It is running a {remoteBusy.type} ({remoteBusy.id}). Wait for
                  it to finish, or cancel it there, then check again.
                </AlertDescription>
              </Alert>
            )}
          </CardContent>
          <CardFooter>
            <p className="text-xs text-muted-foreground">
              {handshake?.engine && handshake.engine.type !== site.engine.type
                ? `The site travels as standard SQL, so it loads into ${mode === "push" ? handshake.engine.label : site.engine.label} even though it runs on ${mode === "push" ? site.engine.label : handshake.engine.label}.`
                : "Requests between the sites are signed with the connection key, and every answer is checked."}
            </p>
          </CardFooter>
        </Card>

        <Card>
          <CardHeader>
            <CardTitle>What to include</CardTitle>
            <CardDescription>
              {mode === "push"
                ? "From this site. The database always travels whole."
                : `From ${remoteHost}. The database always travels whole.`}
            </CardDescription>
          </CardHeader>
          <CardContent>
            <FieldGroup className="gap-5">
              {TOGGLES.map((toggle) => (
                <Field key={toggle.key} orientation="horizontal">
                  <FieldContent>
                    <FieldLabel htmlFor={`zipline-remote-${toggle.key}`}>
                      {toggle.title}
                    </FieldLabel>
                    <FieldDescription>
                      {toggle.description(mode === "push" ? site : undefined)}
                    </FieldDescription>
                  </FieldContent>
                  <Switch
                    id={`zipline-remote-${toggle.key}`}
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
              <FieldSeparator />
              <Field>
                <FieldLabel htmlFor="zipline-remote-exclude">
                  Also leave out
                </FieldLabel>
                <Textarea
                  id="zipline-remote-exclude"
                  value={exclude}
                  onChange={(event) => setEdited(event.target.value)}
                  placeholder={"wp-content/uploads/2019/\n*.mp4"}
                  rows={3}
                  spellCheck={false}
                  className="font-mono"
                />
                <FieldDescription>
                  One per line: a folder ends with a slash, a file name such as
                  *.mp4 matches anywhere.
                  {mode === "pull" &&
                    ` ${remoteHost} also leaves out its own default exclusions.`}
                </FieldDescription>
              </Field>
              <FieldSeparator />
              <Field orientation="horizontal">
                <FieldContent>
                  <FieldLabel htmlFor="zipline-remote-guids">
                    Also rewrite post GUIDs
                  </FieldLabel>
                  <FieldDescription>
                    GUIDs identify posts to feed readers and should stay the
                    same. Turn this on only for a copy that never publishes a
                    feed.
                  </FieldDescription>
                </FieldContent>
                <Switch
                  id="zipline-remote-guids"
                  checked={replaceGuids}
                  onCheckedChange={setReplaceGuids}
                />
              </Field>
              <Field orientation="horizontal">
                <FieldContent>
                  <FieldLabel htmlFor="zipline-remote-keep">
                    Keep the archive here
                  </FieldLabel>
                  <FieldDescription>
                    {mode === "push"
                      ? "Keep a copy of what was sent in this site’s archives."
                      : "Keep the downloaded archive in this site’s archives."}{" "}
                    The copy on the other site is always deleted.
                  </FieldDescription>
                </FieldContent>
                <Switch
                  id="zipline-remote-keep"
                  checked={keepArchive}
                  onCheckedChange={setKeepArchive}
                />
              </Field>
            </FieldGroup>
          </CardContent>
        </Card>
      </div>

      <div className="flex min-w-0 flex-col gap-6">
        <Card className="ring-destructive/30">
          <CardHeader>
            <CardTitle className="text-destructive">Replace {target}</CardTitle>
            <CardDescription>
              {mode === "push"
                ? `Pushing turns ${remoteHost} into a copy of this site.`
                : `Pulling turns this site into a copy of ${remoteHost}.`}
            </CardDescription>
          </CardHeader>
          <CardContent className="flex flex-col gap-4">
            <ul className="flex list-disc flex-col gap-2 pl-4 text-sm">
              <li>
                {target}’s database is replaced, users included. Log in there
                afterwards with an account from{" "}
                {mode === "push" ? thisHost : remoteHost}.
              </li>
              <li>
                Its files in wp-content are overwritten. Files the other site
                doesn’t have stay as they are.
              </li>
              <li>
                Its previous database and the files replaced are kept, so you
                can undo it from this screen when it’s done.
              </li>
            </ul>
            <Field orientation="horizontal">
              <Checkbox
                id="zipline-remote-understood"
                checked={understood}
                onCheckedChange={(checked) => setUnderstood(checked === true)}
              />
              <FieldLabel
                htmlFor="zipline-remote-understood"
                className="font-normal"
              >
                I understand that this replaces {target}.
              </FieldLabel>
            </Field>
            {busy && (
              <p className="text-sm text-muted-foreground">
                Wait for the {busy.type} running on this site to finish first.
              </p>
            )}
            {start.isError && (
              <Alert variant="destructive">
                <AlertCircleIcon />
                <AlertTitle>The {mode} didn’t start</AlertTitle>
                <AlertDescription>{start.error.message}</AlertDescription>
              </Alert>
            )}
          </CardContent>
          <CardFooter className="flex-col gap-2">
            <Button
              variant="destructive"
              size="lg"
              className="w-full"
              disabled={!understood || !ready || start.isPending}
              onClick={() => start.mutate()}
            >
              {start.isPending ? (
                <Spinner data-icon="inline-start" />
              ) : mode === "push" ? (
                <ArrowUpFromLineIcon data-icon="inline-start" />
              ) : (
                <ArrowDownToLineIcon data-icon="inline-start" />
              )}
              {start.isPending
                ? "Starting…"
                : mode === "push"
                  ? `Push to ${remoteHost}`
                  : `Pull from ${remoteHost}`}
            </Button>
            {check.isError && (
              <Button
                variant="ghost"
                size="lg"
                className="w-full"
                onClick={() => check.refetch()}
              >
                Check the connection again
              </Button>
            )}
          </CardFooter>
        </Card>

        {!connection.secure && (
          <Alert>
            <AlertTriangleIcon />
            <AlertTitle>Not encrypted</AlertTitle>
            <AlertDescription>
              {remoteHost} is connected over http. Requests are signed, so they
              can’t be changed or replayed, but the site’s contents could be
              read on the way. Use https for live sites.
            </AlertDescription>
          </Alert>
        )}
      </div>
    </div>
  )
}

function Arrow() {
  return (
    <div className="flex justify-center text-muted-foreground">
      <ArrowRightIcon className="size-5 max-md:hidden" />
      <ArrowDownIcon className="size-5 md:hidden" />
    </div>
  )
}

function LocalPanel({ site }: { site: SiteInfo }) {
  return (
    <SitePanel label="This site" home={site.url}>
      <Badge variant="outline">
        <DatabaseIcon data-icon="inline-start" />
        {site.engine.label}
      </Badge>
      <Badge variant="outline">WordPress {site.wpVersion}</Badge>
      <Badge variant="outline">{formatBytes(site.size.total)}</Badge>
    </SitePanel>
  )
}

function RemotePanel({
  check,
  connection,
}: {
  check: { data?: CheckedConnection; isPending: boolean; isError: boolean }
  connection: Connection
}) {
  const handshake = check.data?.handshake

  return (
    <SitePanel
      label="Other site"
      home={handshake?.site?.home || connection.site.home || connection.api}
    >
      {check.isPending ? (
        <Badge variant="outline">
          <Spinner data-icon="inline-start" />
          Checking…
        </Badge>
      ) : check.isError ? (
        <Badge variant="destructive">Can’t connect</Badge>
      ) : (
        handshake && (
          <>
            {handshake.engine && (
              <Badge variant="outline">
                <DatabaseIcon data-icon="inline-start" />
                {handshake.engine.label}
              </Badge>
            )}
            {handshake.wordpress && (
              <Badge variant="outline">WordPress {handshake.wordpress}</Badge>
            )}
            {handshake.storage?.free !== null &&
              handshake.storage?.free !== undefined && (
                <Badge variant="outline">
                  {formatBytes(handshake.storage.free)} free
                </Badge>
              )}
          </>
        )
      )}
    </SitePanel>
  )
}

function SitePanel({
  label,
  home,
  children,
}: {
  label: string
  home: string
  children: React.ReactNode
}) {
  return (
    <div className="flex min-w-0 flex-col gap-3 rounded-xl bg-muted p-4">
      <span className="text-xs tracking-wide text-muted-foreground uppercase">
        {label}
      </span>
      <span className="truncate font-heading text-lg font-medium" title={home}>
        {host(home)}
      </span>
      <div className="flex flex-wrap gap-2">{children}</div>
    </div>
  )
}

/** A push, pull or undone push in progress, then how it ended. */
function RemoteJob({
  id,
  onBack,
  onFollow,
  onRollback,
}: {
  id: string
  onBack: () => void
  /** Follow another job here (the undo of a push). */
  onFollow: (id: string) => void
  /** Follow a local rollback (the undo of a pull). */
  onRollback: (id: string) => void
}) {
  const queryClient = useQueryClient()
  const runner = useJobRunner(id, REMOTE_SLICE_SECONDS)
  const { job } = runner

  const back = () => {
    void queryClient.invalidateQueries({ queryKey: JOBS_KEY })
    onBack()
  }

  if (runner.fatal) {
    return (
      <Alert variant="destructive">
        <AlertCircleIcon />
        <AlertTitle>Zipline can’t follow this job</AlertTitle>
        <AlertDescription>
          <p>{runner.fatal.message}</p>
          <p>
            If a pull already switched this site’s database, log in with an
            account from the other site and open Zipline again.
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
    return <PushPullSkeleton />
  }

  const remote = job.result.remote
  const remoteHost = remote ? host(remote.home) : "the other site"
  const title =
    job.type === "push"
      ? `Pushing to ${remoteHost}`
      : job.type === "pull"
        ? `Pulling from ${remoteHost}`
        : `Undoing the push on ${remoteHost}`

  return (
    <div className="grid grid-cols-1 items-start gap-6 lg:grid-cols-3">
      <div className="flex min-w-0 flex-col gap-6 lg:col-span-2">
        {job.type === "push" ? (
          <PushOutcome job={job} onBack={back} onUndo={onFollow} />
        ) : job.type === "pull" ? (
          <PullOutcome job={job} onBack={back} onUndo={onRollback} />
        ) : (
          <UndoPushOutcome job={job} onBack={back} />
        )}

        <JobProgress
          job={job}
          title={title}
          connection={runner.connection}
          retryAt={runner.retryAt}
          onCancel={
            job.type === "pull" && job.result.swapped
              ? undefined
              : runner.cancel
          }
          onRetry={runner.retry}
          cancelLabel={`Cancel ${job.type === "undo_push" ? "undo" : job.type}`}
          cancelDescription={
            job.type === "push"
              ? `If ${remoteHost} is still importing, it stops there too and stays as it was. A half-sent archive is removed there.`
              : job.type === "pull"
                ? `This site stays as it is, and ${remoteHost} is not changed.`
                : `${remoteHost} stops rolling back; running the undo again carries on.`
          }
        />
      </div>

      <JobActivity log={runner.log} />
    </div>
  )
}

function PushOutcome({
  job,
  onBack,
  onUndo,
}: {
  job: Job
  onBack: () => void
  onUndo: (id: string) => void
}) {
  const remote = job.result.remote
  const remoteHost = remote ? host(remote.home) : "the other site"
  const archive =
    job.result.archive && typeof job.result.archive === "object"
      ? job.result.archive
      : null

  if (job.status === "done") {
    return (
      <Card>
        <CardHeader>
          <CardTitle className="flex items-center gap-2">
            <CircleCheckIcon className="size-5" />
            Pushed to {remoteHost}
          </CardTitle>
          <CardDescription>
            {remoteHost} now runs a copy of this site. This site’s users came
            along, so log in there with your account from here.
          </CardDescription>
        </CardHeader>
        {(job.result.warnings ?? []).length > 0 && (
          <CardContent>
            <Warnings warnings={job.result.warnings ?? []} />
          </CardContent>
        )}
        <CardFooter className="flex-col items-start gap-3">
          {remote && (
            <div className="flex flex-wrap gap-2">
              <Button
                size="lg"
                nativeButton={false}
                render={
                  <a
                    href={`${remote.home.replace(/\/$/, "")}/wp-login.php`}
                    target="_blank"
                    rel="noreferrer"
                  />
                }
              >
                <LogInIcon data-icon="inline-start" />
                Log in on {remoteHost}
              </Button>
              <Button
                size="lg"
                variant="outline"
                nativeButton={false}
                render={
                  <a href={remote.home} target="_blank" rel="noreferrer" />
                }
              >
                <ExternalLinkIcon data-icon="inline-start" />
                Visit the site
              </Button>
            </div>
          )}
          {job.result.swapped && job.result.remoteJob && (
            <UndoButton
              job={job}
              what="push"
              description={`${remoteHost}’s previous database and the files the push replaced there are kept, so you can undo it from here.`}
              confirm={`Zipline asks ${remoteHost} to restore its previous database and files. Anything changed there since the push is lost.`}
              onStarted={onUndo}
            />
          )}
        </CardFooter>
      </Card>
    )
  }

  if (job.status !== "failed" && job.status !== "cancelled") {
    return null
  }

  return (
    <Alert variant={job.status === "failed" ? "destructive" : "default"}>
      <AlertCircleIcon />
      <AlertTitle>
        {job.status === "failed" ? "The push stopped" : "Push cancelled"}
      </AlertTitle>
      <AlertDescription>
        {job.error && <p>{job.error}</p>}
        <p>
          {job.result.swapped
            ? `${remoteHost} already runs this site’s database; only tidying up didn’t finish.`
            : `${remoteHost} was not changed.`}
        </p>
        {archive ? (
          <>
            <p>
              You can still move the site with the archive Zipline made:
              download it, then import it on {remoteHost}.
            </p>
            <div className="flex flex-wrap gap-2">
              <Button
                variant="outline"
                size="sm"
                nativeButton={false}
                render={<a href={archiveDownloadUrl(archive.name)} download />}
              >
                <DownloadIcon data-icon="inline-start" />
                Download archive instead ({formatBytes(archive.size)})
              </Button>
              <ArchiveLinkButton name={archive.name} compact />
            </div>
          </>
        ) : (
          <FileFallback />
        )}
        <Button variant="outline" size="sm" onClick={onBack}>
          Back to push & pull
        </Button>
      </AlertDescription>
    </Alert>
  )
}

function PullOutcome({
  job,
  onBack,
  onUndo,
}: {
  job: Job
  onBack: () => void
  onUndo: (id: string) => void
}) {
  const remote = job.result.remote
  const remoteHost = remote ? host(remote.home) : "the other site"
  const swapped = job.result.swapped === true
  const filesStarted =
    job.step !== null &&
    job.steps.indexOf(job.step) >= job.steps.indexOf("files")

  if (job.status === "done") {
    return (
      <Card>
        <CardHeader>
          <CardTitle className="flex items-center gap-2">
            <CircleCheckIcon className="size-5" />
            Pulled {remoteHost}
          </CardTitle>
          <CardDescription>
            This site now runs a copy of {remoteHost}. Its users came along, so
            log in again with your account from {remoteHost}.
          </CardDescription>
        </CardHeader>
        {(job.result.warnings ?? []).length > 0 && (
          <CardContent>
            <Warnings warnings={job.result.warnings ?? []} />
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
          {job.result.backup && (
            <UndoButton
              job={job}
              what="pull"
              description={`This site’s previous database and the ${formatNumber(job.result.replaced ?? 0)} files the pull replaced are kept, so you can undo it.`}
              confirm={`Zipline restores this site’s previous database, puts back the ${formatNumber(job.result.replaced ?? 0)} files the pull replaced and removes the ${formatNumber(job.result.added ?? 0)} it added. Anything changed here since is lost.`}
              onStarted={onUndo}
            />
          )}
        </CardFooter>
      </Card>
    )
  }

  if (swapped && !isFinished(job)) {
    return (
      <Alert>
        <LogInIcon />
        <AlertTitle>The new database is live</AlertTitle>
        <AlertDescription>
          You’re logged out of this site now, which is expected: its users came
          from {remoteHost}. Keep this tab open while Zipline finishes.
        </AlertDescription>
      </Alert>
    )
  }

  if (job.status !== "failed" && job.status !== "cancelled") {
    return null
  }

  return (
    <Alert variant={job.status === "failed" ? "destructive" : "default"}>
      <AlertCircleIcon />
      <AlertTitle>
        {job.status === "failed" ? "The pull stopped" : "Pull cancelled"}
      </AlertTitle>
      <AlertDescription>
        {job.error && <p>{job.error}</p>}
        <p>
          {swapped
            ? `The new database is live, but tidying up didn’t finish. Log in with an account from ${remoteHost} and check the site.`
            : filesStarted
              ? "This site’s database was not changed, but some files from the other site were already written."
              : "This site was not changed."}
        </p>
        {!swapped && <FileFallback />}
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
          <Button variant="outline" size="sm" onClick={onBack}>
            Back to push & pull
          </Button>
        )}
      </AlertDescription>
    </Alert>
  )
}

function UndoPushOutcome({ job, onBack }: { job: Job; onBack: () => void }) {
  const remote = job.result.remote
  const remoteHost = remote ? host(remote.home) : "the other site"

  if (job.status === "done") {
    return (
      <Card>
        <CardHeader>
          <CardTitle className="flex items-center gap-2">
            <CircleCheckIcon className="size-5" />
            Push undone
          </CardTitle>
          <CardDescription>
            {remoteHost} is back to how it was before the push:{" "}
            {formatNumber(job.result.restored ?? 0)} files put back,{" "}
            {formatNumber(job.result.removed ?? 0)} removed, and its previous
            database restored. Log in there with its own accounts.
          </CardDescription>
        </CardHeader>
        <CardFooter>
          <Button variant="outline" size="lg" onClick={onBack}>
            Back to push & pull
          </Button>
        </CardFooter>
      </Card>
    )
  }

  if (job.status !== "failed" && job.status !== "cancelled") {
    return null
  }

  return (
    <Alert variant={job.status === "failed" ? "destructive" : "default"}>
      <AlertCircleIcon />
      <AlertTitle>
        {job.status === "failed" ? "The undo stopped" : "Undo cancelled"}
      </AlertTitle>
      <AlertDescription>
        {job.error && <p>{job.error}</p>}
        <p>
          You can also undo the import on {remoteHost} itself, from its Backups
          screen.
        </p>
        <Button variant="outline" size="sm" onClick={onBack}>
          Back to push & pull
        </Button>
      </AlertDescription>
    </Alert>
  )
}

function Warnings({ warnings }: { warnings: string[] }) {
  return (
    <Alert>
      <AlertTriangleIcon />
      <AlertTitle>Worth checking</AlertTitle>
      <AlertDescription>
        <ul className="flex list-disc flex-col gap-1 pl-4">
          {warnings.map((warning) => (
            <li key={warning}>{warning}</li>
          ))}
        </ul>
      </AlertDescription>
    </Alert>
  )
}

/**
 * Undoes a finished push (on the other site) or pull (here). Uses the job's
 * token, so it works after a pull logged the administrator out.
 */
function UndoButton({
  job,
  what,
  description,
  confirm,
  onStarted,
}: {
  job: Job
  what: "push" | "pull"
  description: string
  confirm: string
  onStarted: (id: string) => void
}) {
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState<string | null>(null)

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
      <p className="text-sm text-muted-foreground">{description}</p>
      <AlertDialog>
        <AlertDialogTrigger
          render={
            <Button variant="outline" disabled={busy}>
              {busy ? (
                <Spinner data-icon="inline-start" />
              ) : (
                <Undo2Icon data-icon="inline-start" />
              )}
              Undo this {what}
            </Button>
          }
        />
        <AlertDialogContent>
          <AlertDialogHeader>
            <AlertDialogTitle>Undo this {what}?</AlertDialogTitle>
            <AlertDialogDescription>{confirm}</AlertDialogDescription>
          </AlertDialogHeader>
          <AlertDialogFooter>
            <AlertDialogCancel>Keep it</AlertDialogCancel>
            <AlertDialogAction variant="destructive" onClick={undo}>
              Undo {what}
            </AlertDialogAction>
          </AlertDialogFooter>
        </AlertDialogContent>
      </AlertDialog>
      {error && (
        <Alert variant="destructive">
          <AlertCircleIcon />
          <AlertTitle>Couldn’t start the undo</AlertTitle>
          <AlertDescription>{error}</AlertDescription>
        </Alert>
      )}
    </>
  )
}

function PushPullSkeleton() {
  return (
    <div className="grid grid-cols-1 gap-6 lg:grid-cols-3">
      <Skeleton className="h-[26rem] rounded-2xl bg-card lg:col-span-2" />
      <Skeleton className="h-80 rounded-2xl bg-card" />
    </div>
  )
}
