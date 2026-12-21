import { useState } from "react"
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query"
import { __, _n, _x, sprintf } from "@wordpress/i18n"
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
        <AlertTitle>{__("Couldn’t load push and pull", "zipline")}</AlertTitle>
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
          backLabel={__("Back to push & pull", "zipline")}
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
        <AlertTitle>{__("Couldn’t load push and pull", "zipline")}</AlertTitle>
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
              <EmptyTitle>{__("Connect a site first", "zipline")}</EmptyTitle>
              <EmptyDescription>
                {__(
                  "Create a connection key on the other site, usually your live one, and add it on the Connections screen. Then you can push this site there, or pull it here.",
                  "zipline"
                )}
              </EmptyDescription>
            </EmptyHeader>
            <EmptyContent>
              <Button
                nativeButton={false}
                render={<a href={routeHref("connections")} />}
              >
                <PlugIcon data-icon="inline-start" />
                {__("Go to Connections", "zipline")}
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
            <CardTitle>{__("Where to", "zipline")}</CardTitle>
            <CardDescription>
              {mode === "push"
                ? __(
                    "Send this site to another one, replacing it there.",
                    "zipline"
                  )
                : __("Bring another site here, replacing this one.", "zipline")}
            </CardDescription>
          </CardHeader>
          <CardContent className="flex flex-col gap-6">
            <div className="flex flex-wrap items-end gap-4">
              <Field className="w-auto">
                <FieldLabel>{__("Direction", "zipline")}</FieldLabel>
                <ToggleGroup
                  value={[mode]}
                  onValueChange={(value) =>
                    value[0] && replaceHashParam("mode", value[0] as string)
                  }
                  variant="outline"
                  aria-label={__("Direction", "zipline")}
                >
                  <ToggleGroupItem value="push">
                    <ArrowUpFromLineIcon data-icon="inline-start" />
                    {_x("Push", "verb", "zipline")}
                  </ToggleGroupItem>
                  <ToggleGroupItem value="pull">
                    <ArrowDownToLineIcon data-icon="inline-start" />
                    {_x("Pull", "verb", "zipline")}
                  </ToggleGroupItem>
                </ToggleGroup>
              </Field>
              <Field className="min-w-56 flex-1">
                <FieldLabel htmlFor="zipline-remote-site">
                  {__("Other site", "zipline")}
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
                <AlertTitle>
                  {sprintf(
                    /* translators: %s: the other site's name. */
                    __("%s is busy", "zipline"),
                    remoteName
                  )}
                </AlertTitle>
                <AlertDescription>
                  {runningThere(remoteBusy.type, remoteBusy.id)}
                </AlertDescription>
              </Alert>
            )}
          </CardContent>
          <CardFooter>
            <p className="text-xs text-muted-foreground">
              {handshake?.engine && handshake.engine.type !== site.engine.type
                ? sprintf(
                    /* translators: 1: the receiving site's database, such as MySQL 8.0, 2: the sending site's database, such as SQLite 3.45. */
                    __(
                      "The site travels as standard SQL, so it loads into %1$s even though it runs on %2$s.",
                      "zipline"
                    ),
                    mode === "push"
                      ? handshake.engine.label
                      : site.engine.label,
                    mode === "push" ? site.engine.label : handshake.engine.label
                  )
                : __(
                    "Requests between the sites are signed with the connection key, and every answer is checked.",
                    "zipline"
                  )}
            </p>
          </CardFooter>
        </Card>

        <Card>
          <CardHeader>
            <CardTitle>{__("What to include", "zipline")}</CardTitle>
            <CardDescription>
              {mode === "push"
                ? __(
                    "From this site. The database always travels whole.",
                    "zipline"
                  )
                : sprintf(
                    /* translators: %s: the other site's host name, such as example.com. */
                    __(
                      "From %s. The database always travels whole.",
                      "zipline"
                    ),
                    remoteHost
                  )}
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
                  {__("Also leave out", "zipline")}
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
                  {__(
                    "One per line: a folder ends with a slash, a file name such as *.mp4 matches anywhere.",
                    "zipline"
                  )}
                  {mode === "pull" &&
                    " " +
                      sprintf(
                        /* translators: %s: the other site's host name, such as example.com. */
                        __(
                          "%s also leaves out its own default exclusions.",
                          "zipline"
                        ),
                        remoteHost
                      )}
                </FieldDescription>
              </Field>
              <FieldSeparator />
              <Field orientation="horizontal">
                <FieldContent>
                  <FieldLabel htmlFor="zipline-remote-guids">
                    {__("Also rewrite post GUIDs", "zipline")}
                  </FieldLabel>
                  <FieldDescription>
                    {__(
                      "GUIDs identify posts to feed readers and should stay the same. Turn this on only for a copy that never publishes a feed.",
                      "zipline"
                    )}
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
                    {__("Keep the archive here", "zipline")}
                  </FieldLabel>
                  <FieldDescription>
                    {mode === "push"
                      ? __(
                          "Keep a copy of what was sent in this site’s archives.",
                          "zipline"
                        )
                      : __(
                          "Keep the downloaded archive in this site’s archives.",
                          "zipline"
                        )}{" "}
                    {__(
                      "The copy on the other site is always deleted.",
                      "zipline"
                    )}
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
            <CardTitle className="text-destructive">
              {sprintf(
                /* translators: %s: host name of the site that is replaced, such as example.com. */
                __("Replace %s", "zipline"),
                target
              )}
            </CardTitle>
            <CardDescription>
              {mode === "push"
                ? sprintf(
                    /* translators: %s: the other site's host name, such as example.com. */
                    __("Pushing turns %s into a copy of this site.", "zipline"),
                    remoteHost
                  )
                : sprintf(
                    /* translators: %s: the other site's host name, such as example.com. */
                    __("Pulling turns this site into a copy of %s.", "zipline"),
                    remoteHost
                  )}
            </CardDescription>
          </CardHeader>
          <CardContent className="flex flex-col gap-4">
            <ul className="flex list-disc flex-col gap-2 pl-4 text-sm">
              <li>
                {sprintf(
                  /* translators: 1: host name of the site that is replaced, 2: host name of the site it becomes a copy of. */
                  __(
                    "%1$s’s database is replaced, users included. Log in there afterwards with an account from %2$s.",
                    "zipline"
                  ),
                  target,
                  mode === "push" ? thisHost : remoteHost
                )}
              </li>
              <li>
                {__(
                  "Its files in wp-content are overwritten. Files the other site doesn’t have stay as they are.",
                  "zipline"
                )}
              </li>
              <li>
                {__(
                  "Its previous database and the files replaced are kept, so you can undo it from this screen when it’s done.",
                  "zipline"
                )}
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
                {sprintf(
                  /* translators: %s: host name of the site that is replaced, such as example.com. */
                  __("I understand that this replaces %s.", "zipline"),
                  target
                )}
              </FieldLabel>
            </Field>
            {busy && (
              <p className="text-sm text-muted-foreground">
                {runningHere(busy.type)}
              </p>
            )}
            {start.isError && (
              <Alert variant="destructive">
                <AlertCircleIcon />
                <AlertTitle>
                  {mode === "push"
                    ? __("The push didn’t start", "zipline")
                    : __("The pull didn’t start", "zipline")}
                </AlertTitle>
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
                ? __("Starting…", "zipline")
                : mode === "push"
                  ? sprintf(
                      /* translators: %s: the other site's host name, such as example.com. */
                      __("Push to %s", "zipline"),
                      remoteHost
                    )
                  : sprintf(
                      /* translators: %s: the other site's host name, such as example.com. */
                      __("Pull from %s", "zipline"),
                      remoteHost
                    )}
            </Button>
            {check.isError && (
              <Button
                variant="ghost"
                size="lg"
                className="w-full"
                onClick={() => check.refetch()}
              >
                {__("Check the connection again", "zipline")}
              </Button>
            )}
          </CardFooter>
        </Card>

        {!connection.secure && (
          <Alert>
            <AlertTriangleIcon />
            <AlertTitle>{__("Not encrypted", "zipline")}</AlertTitle>
            <AlertDescription>
              {sprintf(
                /* translators: %s: the other site's host name, such as example.com. */
                __(
                  "%s is connected over http. Requests are signed, so they can’t be changed or replayed, but the site’s contents could be read on the way. Use https for live sites.",
                  "zipline"
                ),
                remoteHost
              )}
            </AlertDescription>
          </Alert>
        )}
      </div>
    </div>
  )
}

/** The other site is running a job (by its type, see JobType). */
function runningThere(type: string, id: string): string {
  switch (type) {
    case "export":
      return sprintf(
        /* translators: %s: the job's ID. */
        __(
          "It is running an export (%s). Wait for it to finish, or cancel it there, then check again.",
          "zipline"
        ),
        id
      )
    case "import":
      return sprintf(
        /* translators: %s: the job's ID. */
        __(
          "It is running an import (%s). Wait for it to finish, or cancel it there, then check again.",
          "zipline"
        ),
        id
      )
    case "check":
      return sprintf(
        /* translators: %s: the job's ID. */
        __(
          "It is running a check (%s). Wait for it to finish, or cancel it there, then check again.",
          "zipline"
        ),
        id
      )
    case "rollback":
      return sprintf(
        /* translators: %s: the job's ID. */
        __(
          "It is running a rollback (%s). Wait for it to finish, or cancel it there, then check again.",
          "zipline"
        ),
        id
      )
    case "push":
      return sprintf(
        /* translators: %s: the job's ID. */
        __(
          "It is running a push (%s). Wait for it to finish, or cancel it there, then check again.",
          "zipline"
        ),
        id
      )
    case "pull":
      return sprintf(
        /* translators: %s: the job's ID. */
        __(
          "It is running a pull (%s). Wait for it to finish, or cancel it there, then check again.",
          "zipline"
        ),
        id
      )
    case "undo_push":
      return sprintf(
        /* translators: %s: the job's ID. */
        __(
          "It is undoing a push (%s). Wait for it to finish, or cancel it there, then check again.",
          "zipline"
        ),
        id
      )
    default:
      return sprintf(
        /* translators: %s: the job's ID. */
        __(
          "It is running another job (%s). Wait for it to finish, or cancel it there, then check again.",
          "zipline"
        ),
        id
      )
  }
}

/** This site is running a job of this type. */
function runningHere(type: Job["type"]): string {
  switch (type) {
    case "export":
      return __(
        "Wait for the export running on this site to finish first.",
        "zipline"
      )
    case "import":
      return __(
        "Wait for the import running on this site to finish first.",
        "zipline"
      )
    case "check":
      return __(
        "Wait for the check running on this site to finish first.",
        "zipline"
      )
    case "rollback":
      return __(
        "Wait for the rollback running on this site to finish first.",
        "zipline"
      )
    case "push":
      return __(
        "Wait for the push running on this site to finish first.",
        "zipline"
      )
    case "pull":
      return __(
        "Wait for the pull running on this site to finish first.",
        "zipline"
      )
    case "undo_push":
      return __(
        "Wait for the undo running on this site to finish first.",
        "zipline"
      )
    default:
      return __(
        "Wait for the job running on this site to finish first.",
        "zipline"
      )
  }
}

/** The other site's host, once the job reached it; null before that. */
function remoteHostOf(job: Job): string | null {
  return job.result.remote ? host(job.result.remote.home) : null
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
    <SitePanel label={__("This site", "zipline")} home={site.url}>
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
      label={__("Other site", "zipline")}
      home={handshake?.site?.home || connection.site.home || connection.api}
    >
      {check.isPending ? (
        <Badge variant="outline">
          <Spinner data-icon="inline-start" />
          {__("Checking…", "zipline")}
        </Badge>
      ) : check.isError ? (
        <Badge variant="destructive">{__("Can’t connect", "zipline")}</Badge>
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
              <Badge variant="outline">
                {sprintf(
                  /* translators: %s: a WordPress version number. */
                  __("WordPress %s", "zipline"),
                  handshake.wordpress
                )}
              </Badge>
            )}
            {handshake.storage?.free !== null &&
              handshake.storage?.free !== undefined && (
                <Badge variant="outline">
                  {sprintf(
                    /* translators: %s: an amount of free disk space, such as 12 GB. */
                    __("%s free", "zipline"),
                    formatBytes(handshake.storage.free)
                  )}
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
        <AlertTitle>
          {__("Zipline can’t follow this job", "zipline")}
        </AlertTitle>
        <AlertDescription>
          <p>{runner.fatal.message}</p>
          <p>
            {__(
              "If a pull already switched this site’s database, log in with an account from the other site and open Zipline again.",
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
    return <PushPullSkeleton />
  }

  const remoteHost = remoteHostOf(job)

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
          title={progressTitle(job.type, remoteHost)}
          connection={runner.connection}
          retryAt={runner.retryAt}
          onCancel={
            job.type === "pull" && job.result.swapped
              ? undefined
              : runner.cancel
          }
          onRetry={runner.retry}
          cancelLabel={
            job.type === "push"
              ? __("Cancel push", "zipline")
              : job.type === "pull"
                ? __("Cancel pull", "zipline")
                : __("Cancel undo", "zipline")
          }
          cancelTitle={
            job.type === "push"
              ? __("Cancel the push?", "zipline")
              : job.type === "pull"
                ? __("Cancel the pull?", "zipline")
                : __("Cancel the undo?", "zipline")
          }
          cancelDescription={cancelDescription(job.type, remoteHost)}
        />
      </div>

      <JobActivity log={runner.log} />
    </div>
  )
}

/** The progress card's title for a push, pull or undone push. */
function progressTitle(type: Job["type"], remoteHost: string | null): string {
  if (type === "push") {
    return remoteHost
      ? sprintf(
          /* translators: %s: the other site's host name, such as example.com. */
          __("Pushing to %s", "zipline"),
          remoteHost
        )
      : __("Pushing to the other site", "zipline")
  }

  if (type === "pull") {
    return remoteHost
      ? sprintf(
          /* translators: %s: the other site's host name, such as example.com. */
          __("Pulling from %s", "zipline"),
          remoteHost
        )
      : __("Pulling from the other site", "zipline")
  }

  return remoteHost
    ? sprintf(
        /* translators: %s: the other site's host name, such as example.com. */
        __("Undoing the push on %s", "zipline"),
        remoteHost
      )
    : __("Undoing the push on the other site", "zipline")
}

/** What cancelling a push, pull or undone push does. */
function cancelDescription(
  type: Job["type"],
  remoteHost: string | null
): string {
  if (type === "push") {
    return remoteHost
      ? sprintf(
          /* translators: %s: the other site's host name, such as example.com. */
          __(
            "If %s is still importing, it stops there too and stays as it was. A half-sent archive is removed there.",
            "zipline"
          ),
          remoteHost
        )
      : __(
          "If the other site is still importing, it stops there too and stays as it was. A half-sent archive is removed there.",
          "zipline"
        )
  }

  if (type === "pull") {
    return remoteHost
      ? sprintf(
          /* translators: %s: the other site's host name, such as example.com. */
          __("This site stays as it is, and %s is not changed.", "zipline"),
          remoteHost
        )
      : __(
          "This site stays as it is, and the other site is not changed.",
          "zipline"
        )
  }

  return remoteHost
    ? sprintf(
        /* translators: %s: the other site's host name, such as example.com. */
        __(
          "%s stops rolling back; running the undo again carries on.",
          "zipline"
        ),
        remoteHost
      )
    : __(
        "The other site stops rolling back; running the undo again carries on.",
        "zipline"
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
  const remoteHost = remoteHostOf(job)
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
            {remoteHost
              ? sprintf(
                  /* translators: %s: the other site's host name, such as example.com. */
                  __("Pushed to %s", "zipline"),
                  remoteHost
                )
              : __("Pushed to the other site", "zipline")}
          </CardTitle>
          <CardDescription>
            {remoteHost
              ? sprintf(
                  /* translators: %s: the other site's host name, such as example.com. */
                  __(
                    "%s now runs a copy of this site. This site’s users came along, so log in there with your account from here.",
                    "zipline"
                  ),
                  remoteHost
                )
              : __(
                  "The other site now runs a copy of this site. This site’s users came along, so log in there with your account from here.",
                  "zipline"
                )}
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
                {sprintf(
                  /* translators: %s: the other site's host name, such as example.com. */
                  __("Log in on %s", "zipline"),
                  host(remote.home)
                )}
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
                {__("Visit the site", "zipline")}
              </Button>
            </div>
          )}
          {job.result.swapped && job.result.remoteJob && (
            <UndoButton
              job={job}
              what="push"
              description={
                remoteHost
                  ? sprintf(
                      /* translators: %s: the other site's host name, such as example.com. */
                      __(
                        "%s’s previous database and the files the push replaced there are kept, so you can undo it from here.",
                        "zipline"
                      ),
                      remoteHost
                    )
                  : __(
                      "The other site’s previous database and the files the push replaced there are kept, so you can undo it from here.",
                      "zipline"
                    )
              }
              confirm={
                remoteHost
                  ? sprintf(
                      /* translators: %s: the other site's host name, such as example.com. */
                      __(
                        "Zipline asks %s to restore its previous database and files. Anything changed there since the push is lost.",
                        "zipline"
                      ),
                      remoteHost
                    )
                  : __(
                      "Zipline asks the other site to restore its previous database and files. Anything changed there since the push is lost.",
                      "zipline"
                    )
              }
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
        {job.status === "failed"
          ? __("The push stopped", "zipline")
          : __("Push cancelled", "zipline")}
      </AlertTitle>
      <AlertDescription>
        {job.error && <p>{job.error}</p>}
        <p>
          {job.result.swapped
            ? remoteHost
              ? sprintf(
                  /* translators: %s: the other site's host name, such as example.com. */
                  __(
                    "%s already runs this site’s database; only tidying up didn’t finish.",
                    "zipline"
                  ),
                  remoteHost
                )
              : __(
                  "The other site already runs this site’s database; only tidying up didn’t finish.",
                  "zipline"
                )
            : remoteHost
              ? sprintf(
                  /* translators: %s: the other site's host name, such as example.com. */
                  __("%s was not changed.", "zipline"),
                  remoteHost
                )
              : __("The other site was not changed.", "zipline")}
        </p>
        {archive ? (
          <>
            <p>
              {remoteHost
                ? sprintf(
                    /* translators: %s: the other site's host name, such as example.com. */
                    __(
                      "You can still move the site with the archive Zipline made: download it, then import it on %s.",
                      "zipline"
                    ),
                    remoteHost
                  )
                : __(
                    "You can still move the site with the archive Zipline made: download it, then import it on the other site.",
                    "zipline"
                  )}
            </p>
            <div className="flex flex-wrap gap-2">
              <Button
                variant="outline"
                size="sm"
                nativeButton={false}
                render={<a href={archiveDownloadUrl(archive.name)} download />}
              >
                <DownloadIcon data-icon="inline-start" />
                {sprintf(
                  /* translators: %s: the archive's size, such as 336 MB. */
                  __("Download archive instead (%s)", "zipline"),
                  formatBytes(archive.size)
                )}
              </Button>
              <ArchiveLinkButton name={archive.name} compact />
            </div>
          </>
        ) : (
          <FileFallback />
        )}
        <Button variant="outline" size="sm" onClick={onBack}>
          {__("Back to push & pull", "zipline")}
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
  const remoteHost = remoteHostOf(job)
  const swapped = job.result.swapped === true
  const filesStarted =
    job.step !== null &&
    job.steps.indexOf(job.step) >= job.steps.indexOf("files")
  const replaced = job.result.replaced ?? 0
  const added = job.result.added ?? 0

  if (job.status === "done") {
    return (
      <Card>
        <CardHeader>
          <CardTitle className="flex items-center gap-2">
            <CircleCheckIcon className="size-5" />
            {remoteHost
              ? sprintf(
                  /* translators: %s: the other site's host name, such as example.com. */
                  __("Pulled %s", "zipline"),
                  remoteHost
                )
              : __("Pulled the other site", "zipline")}
          </CardTitle>
          <CardDescription>
            {remoteHost
              ? sprintf(
                  /* translators: 1: the other site's host name, such as example.com. */
                  __(
                    "This site now runs a copy of %1$s. Its users came along, so log in again with your account from %1$s.",
                    "zipline"
                  ),
                  remoteHost
                )
              : __(
                  "This site now runs a copy of the other site. Its users came along, so log in again with your account from there.",
                  "zipline"
                )}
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
            {__("Log in again", "zipline")}
          </Button>
          {job.result.backup && (
            <UndoButton
              job={job}
              what="pull"
              description={sprintf(
                /* translators: %s: a number of files. */
                _n(
                  "This site’s previous database and the %s file the pull replaced are kept, so you can undo it.",
                  "This site’s previous database and the %s files the pull replaced are kept, so you can undo it.",
                  replaced,
                  "zipline"
                ),
                formatNumber(replaced)
              )}
              confirm={sprintf(
                /* translators: 1: number of files the pull replaced, 2: number of files it added. */
                _n(
                  "Zipline restores this site’s previous database, puts back the %1$s file the pull replaced and removes the %2$s it added. Anything changed here since is lost.",
                  "Zipline restores this site’s previous database, puts back the %1$s files the pull replaced and removes the %2$s it added. Anything changed here since is lost.",
                  replaced,
                  "zipline"
                ),
                formatNumber(replaced),
                formatNumber(added)
              )}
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
        <AlertTitle>{__("The new database is live", "zipline")}</AlertTitle>
        <AlertDescription>
          {remoteHost
            ? sprintf(
                /* translators: %s: the other site's host name, such as example.com. */
                __(
                  "You’re logged out of this site now, which is expected: its users came from %s. Keep this tab open while Zipline finishes.",
                  "zipline"
                ),
                remoteHost
              )
            : __(
                "You’re logged out of this site now, which is expected: its users came from the other site. Keep this tab open while Zipline finishes.",
                "zipline"
              )}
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
        {job.status === "failed"
          ? __("The pull stopped", "zipline")
          : __("Pull cancelled", "zipline")}
      </AlertTitle>
      <AlertDescription>
        {job.error && <p>{job.error}</p>}
        <p>
          {swapped
            ? remoteHost
              ? sprintf(
                  /* translators: %s: the other site's host name, such as example.com. */
                  __(
                    "The new database is live, but tidying up didn’t finish. Log in with an account from %s and check the site.",
                    "zipline"
                  ),
                  remoteHost
                )
              : __(
                  "The new database is live, but tidying up didn’t finish. Log in with an account from the other site and check the site.",
                  "zipline"
                )
            : filesStarted
              ? __(
                  "This site’s database was not changed, but some files from the other site were already written.",
                  "zipline"
                )
              : __("This site was not changed.", "zipline")}
        </p>
        {!swapped && <FileFallback />}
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
          <Button variant="outline" size="sm" onClick={onBack}>
            {__("Back to push & pull", "zipline")}
          </Button>
        )}
      </AlertDescription>
    </Alert>
  )
}

function UndoPushOutcome({ job, onBack }: { job: Job; onBack: () => void }) {
  const remoteHost = remoteHostOf(job)
  const restored = job.result.restored ?? 0
  const removed = job.result.removed ?? 0

  if (job.status === "done") {
    return (
      <Card>
        <CardHeader>
          <CardTitle className="flex items-center gap-2">
            <CircleCheckIcon className="size-5" />
            {__("Push undone", "zipline")}
          </CardTitle>
          <CardDescription>
            {remoteHost
              ? sprintf(
                  /* translators: 1: the other site's host name, such as example.com, 2: number of files put back, 3: number of files removed. */
                  _n(
                    "%1$s is back to how it was before the push: %2$s file put back, %3$s removed, and its previous database restored. Log in there with its own accounts.",
                    "%1$s is back to how it was before the push: %2$s files put back, %3$s removed, and its previous database restored. Log in there with its own accounts.",
                    restored,
                    "zipline"
                  ),
                  remoteHost,
                  formatNumber(restored),
                  formatNumber(removed)
                )
              : sprintf(
                  /* translators: 1: number of files put back, 2: number of files removed. */
                  _n(
                    "The other site is back to how it was before the push: %1$s file put back, %2$s removed, and its previous database restored. Log in there with its own accounts.",
                    "The other site is back to how it was before the push: %1$s files put back, %2$s removed, and its previous database restored. Log in there with its own accounts.",
                    restored,
                    "zipline"
                  ),
                  formatNumber(restored),
                  formatNumber(removed)
                )}
          </CardDescription>
        </CardHeader>
        <CardFooter>
          <Button variant="outline" size="lg" onClick={onBack}>
            {__("Back to push & pull", "zipline")}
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
        {job.status === "failed"
          ? __("The undo stopped", "zipline")
          : __("Undo cancelled", "zipline")}
      </AlertTitle>
      <AlertDescription>
        {job.error && <p>{job.error}</p>}
        <p>
          {remoteHost
            ? sprintf(
                /* translators: %s: the other site's host name, such as example.com. */
                __(
                  "You can also undo the import on %s itself, from its Backups screen.",
                  "zipline"
                ),
                remoteHost
              )
            : __(
                "You can also undo the import on the other site itself, from its Backups screen.",
                "zipline"
              )}
        </p>
        <Button variant="outline" size="sm" onClick={onBack}>
          {__("Back to push & pull", "zipline")}
        </Button>
      </AlertDescription>
    </Alert>
  )
}

function Warnings({ warnings }: { warnings: string[] }) {
  return (
    <Alert>
      <AlertTriangleIcon />
      <AlertTitle>{__("Worth checking", "zipline")}</AlertTitle>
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
              {what === "push"
                ? __("Undo this push", "zipline")
                : __("Undo this pull", "zipline")}
            </Button>
          }
        />
        <AlertDialogContent>
          <AlertDialogHeader>
            <AlertDialogTitle>
              {what === "push"
                ? __("Undo this push?", "zipline")
                : __("Undo this pull?", "zipline")}
            </AlertDialogTitle>
            <AlertDialogDescription>{confirm}</AlertDialogDescription>
          </AlertDialogHeader>
          <AlertDialogFooter>
            <AlertDialogCancel>{__("Keep it", "zipline")}</AlertDialogCancel>
            <AlertDialogAction variant="destructive" onClick={undo}>
              {what === "push"
                ? __("Undo push", "zipline")
                : __("Undo pull", "zipline")}
            </AlertDialogAction>
          </AlertDialogFooter>
        </AlertDialogContent>
      </AlertDialog>
      {error && (
        <Alert variant="destructive">
          <AlertCircleIcon />
          <AlertTitle>{__("Couldn’t start the undo", "zipline")}</AlertTitle>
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
