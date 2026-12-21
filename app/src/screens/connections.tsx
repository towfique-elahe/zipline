import { useState } from "react"
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query"
import { __, _n, _x, sprintf } from "@wordpress/i18n"
import {
  AlertCircleIcon,
  ArrowDownToLineIcon,
  ArrowUpFromLineIcon,
  CheckIcon,
  CircleCheckIcon,
  CopyIcon,
  DatabaseIcon,
  KeyRoundIcon,
  LockOpenIcon,
  PlugIcon,
  RefreshCwIcon,
  Trash2Icon,
} from "lucide-react"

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
  CardAction,
  CardContent,
  CardDescription,
  CardFooter,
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
import {
  Field,
  FieldDescription,
  FieldGroup,
  FieldLabel,
} from "@/components/ui/field"
import { Input } from "@/components/ui/input"
import {
  InputGroup,
  InputGroupAddon,
  InputGroupButton,
  InputGroupTextarea,
} from "@/components/ui/input-group"
import {
  Select,
  SelectContent,
  SelectGroup,
  SelectItem,
  SelectTrigger,
  SelectValue,
} from "@/components/ui/select"
import { Separator } from "@/components/ui/separator"
import { Skeleton } from "@/components/ui/skeleton"
import { Spinner } from "@/components/ui/spinner"
import { Textarea } from "@/components/ui/textarea"
import { ApiError } from "@/lib/api"
import {
  addConnection,
  checkConnection,
  CONNECTIONS_KEY,
  connectionName,
  createSiteKey,
  getSiteKey,
  host,
  keyLifetimes,
  listConnections,
  needsFileFallback,
  removeConnection,
  revokeSiteKey,
  SITE_KEY_KEY,
  type CheckedConnection,
  type Connection,
  type CreatedSiteKey,
  type SiteKeyStatus,
} from "@/lib/connections"
import { formatBytes, formatNumber, formatRelativeTime } from "@/lib/format"
import { interpolate } from "@/lib/interpolate"
import { routeHref, screenHref } from "@/lib/router"

/**
 * Two sides of a connection. The site that receives pushes and serves pulls
 * (usually the live host) creates a key; the site that starts them (usually
 * Studio on a laptop, which nothing can reach) adds that key.
 */
export function Connections() {
  return (
    <div className="grid grid-cols-1 items-start gap-6 lg:grid-cols-3">
      <div className="flex min-w-0 flex-col gap-6 lg:col-span-2">
        <ConnectedSites />
        <AddSite />
      </div>
      <div className="flex min-w-0 flex-col gap-6">
        <SiteKeyCard />
        <HowItWorks />
      </div>
    </div>
  )
}

function ConnectedSites() {
  const connections = useQuery({
    queryKey: CONNECTIONS_KEY,
    queryFn: listConnections,
  })

  return (
    <Card>
      <CardHeader>
        <CardTitle>
          {__("Sites you can push to and pull from", "zipline")}
        </CardTitle>
        <CardDescription>
          {__("Each one was added with that site’s connection key.", "zipline")}
        </CardDescription>
      </CardHeader>
      <CardContent>
        {connections.isPending ? (
          <Skeleton className="h-24 w-full" />
        ) : connections.isError ? (
          <Alert variant="destructive">
            <AlertCircleIcon />
            <AlertTitle>
              {__("Couldn’t load the connections", "zipline")}
            </AlertTitle>
            <AlertDescription>{connections.error.message}</AlertDescription>
          </Alert>
        ) : connections.data.length === 0 ? (
          <Empty>
            <EmptyHeader>
              <EmptyMedia variant="icon">
                <PlugIcon />
              </EmptyMedia>
              <EmptyTitle>{__("No sites yet", "zipline")}</EmptyTitle>
              <EmptyDescription>
                {__(
                  "Create a key on the other site’s Connections screen, then add it below.",
                  "zipline"
                )}
              </EmptyDescription>
            </EmptyHeader>
          </Empty>
        ) : (
          <ul className="flex flex-col gap-3">
            {connections.data.map((connection) => (
              <ConnectedSite key={connection.id} connection={connection} />
            ))}
          </ul>
        )}
      </CardContent>
    </Card>
  )
}

function ConnectedSite({ connection }: { connection: Connection }) {
  const queryClient = useQueryClient()
  const check = useMutation({
    mutationFn: () => checkConnection(connection.id),
    onSuccess: () =>
      void queryClient.invalidateQueries({ queryKey: CONNECTIONS_KEY }),
  })
  const remove = useMutation({
    mutationFn: () => removeConnection(connection.id),
    onSuccess: () =>
      void queryClient.invalidateQueries({ queryKey: CONNECTIONS_KEY }),
  })
  const name = connectionName(connection)
  const home = connection.site.home || connection.api
  // Separate facts, each complete on its own, shown in one line.
  const facts = [
    connection.checked
      ? sprintf(
          /* translators: %s: a relative time, such as "3 minutes ago". */
          __("Last checked %s", "zipline"),
          formatRelativeTime(connection.checked)
        )
      : __("Not checked yet", "zipline"),
    connection.site.wordpress &&
      sprintf(
        /* translators: %s: a WordPress version number. */
        __("WordPress %s", "zipline"),
        connection.site.wordpress
      ),
    connection.site.php &&
      sprintf(
        /* translators: %s: a PHP version number. */
        __("PHP %s", "zipline"),
        connection.site.php
      ),
    connection.expires &&
      sprintf(
        /* translators: %s: a relative time, such as "in 3 days". */
        __("key expires %s", "zipline"),
        formatRelativeTime(connection.expires)
      ),
  ].filter(Boolean)

  return (
    <li className="flex flex-col gap-3 rounded-xl bg-muted p-4">
      <div className="flex flex-wrap items-start justify-between gap-3">
        <div className="flex min-w-0 flex-col gap-1">
          <span className="truncate font-medium">{name}</span>
          <a
            href={home}
            target="_blank"
            rel="noreferrer"
            className="truncate text-sm text-muted-foreground hover:underline"
          >
            {host(home)}
          </a>
        </div>
        <div className="flex flex-wrap gap-2">
          {connection.site.engine && (
            <Badge variant="outline">
              <DatabaseIcon data-icon="inline-start" />
              {connection.site.engine}
            </Badge>
          )}
          {connection.site.zipline && (
            <Badge variant="outline">
              {sprintf(
                /* translators: %s: a Zipline version number. */
                __("Zipline %s", "zipline"),
                connection.site.zipline
              )}
            </Badge>
          )}
          {!connection.secure && (
            <Badge variant="outline">
              <LockOpenIcon data-icon="inline-start" />
              {__("Not encrypted", "zipline")}
            </Badge>
          )}
        </div>
      </div>

      <div className="flex flex-wrap items-center gap-2">
        <Button
          size="sm"
          nativeButton={false}
          render={
            <a
              href={screenHref("push-pull", {
                mode: "push",
                connection: connection.id,
              })}
            />
          }
        >
          <ArrowUpFromLineIcon data-icon="inline-start" />
          {__("Push here", "zipline")}
        </Button>
        <Button
          size="sm"
          variant="secondary"
          nativeButton={false}
          render={
            <a
              href={screenHref("push-pull", {
                mode: "pull",
                connection: connection.id,
              })}
            />
          }
        >
          <ArrowDownToLineIcon data-icon="inline-start" />
          {__("Pull from here", "zipline")}
        </Button>
        <Button
          size="sm"
          variant="ghost"
          disabled={check.isPending}
          onClick={() => check.mutate()}
        >
          {check.isPending ? (
            <Spinner data-icon="inline-start" />
          ) : (
            <RefreshCwIcon data-icon="inline-start" />
          )}
          {_x("Check", "verb", "zipline")}
        </Button>
        <AlertDialog>
          <AlertDialogTrigger
            render={
              <Button
                size="sm"
                variant="ghost"
                className="ml-auto"
                disabled={remove.isPending}
              >
                <Trash2Icon data-icon="inline-start" />
                {__("Remove", "zipline")}
              </Button>
            }
          />
          <AlertDialogContent>
            <AlertDialogHeader>
              <AlertDialogTitle>
                {sprintf(
                  /* translators: %s: the connected site's name. */
                  __("Remove %s?", "zipline"),
                  name
                )}
              </AlertDialogTitle>
              <AlertDialogDescription>
                {sprintf(
                  /* translators: %s: the connected site's host name, such as example.com. */
                  __(
                    "This site forgets the key, so it can no longer push to or pull from %s. The other site isn’t changed: to stop every site from connecting, revoke the key there.",
                    "zipline"
                  ),
                  host(home)
                )}
              </AlertDialogDescription>
            </AlertDialogHeader>
            <AlertDialogFooter>
              <AlertDialogCancel>{__("Keep it", "zipline")}</AlertDialogCancel>
              <AlertDialogAction
                variant="destructive"
                onClick={() => remove.mutate()}
              >
                {__("Remove", "zipline")}
              </AlertDialogAction>
            </AlertDialogFooter>
          </AlertDialogContent>
        </AlertDialog>
      </div>

      <p className="text-xs text-muted-foreground">{facts.join(" · ")}</p>

      {check.isSuccess && <CheckResult checked={check.data} />}
      {check.isSuccess && (
        <ServerChecks
          checks={check.data.handshake.checks ?? []}
          where={host(home)}
        />
      )}
      {check.isError && <ConnectError error={check.error} />}
      {remove.isError && (
        <p role="alert" className="text-sm text-destructive">
          {remove.error.message}
        </p>
      )}
    </li>
  )
}

/** A successful handshake, in a line or two. */
function CheckResult({ checked }: { checked: CheckedConnection }) {
  const { handshake } = checked
  const skew = Math.abs(handshake.clockOffset)
  const minutes = Math.round(skew / 60)
  const name = handshake.site?.name || host(checked.api)

  return (
    <Alert>
      <CircleCheckIcon />
      <AlertTitle>{__("Connected", "zipline")}</AlertTitle>
      <AlertDescription>
        <p>
          {handshake.engine
            ? sprintf(
                /* translators: 1: the other site's name, 2: its database, such as MySQL 8.0. */
                __(
                  "%1$s answered with a valid signature and runs %2$s.",
                  "zipline"
                ),
                name,
                handshake.engine.label
              )
            : sprintf(
                /* translators: %s: the other site's name. */
                __("%s answered with a valid signature.", "zipline"),
                name
              )}
          {handshake.storage?.free !== null &&
            handshake.storage?.free !== undefined &&
            " " +
              sprintf(
                /* translators: %s: an amount of disk space, such as 12 GB. */
                __("%s of disk space is free there.", "zipline"),
                formatBytes(handshake.storage.free)
              )}
        </p>
        {handshake.job && <p>{busyThere(handshake.job.type)}</p>}
        {skew > 60 && (
          <p>
            {handshake.clockOffset > 0
              ? sprintf(
                  /* translators: %s: a number of minutes. */
                  _n(
                    "Its clock is %s minute ahead of this one. Zipline allows for it, but check the time settings on both.",
                    "Its clock is %s minutes ahead of this one. Zipline allows for it, but check the time settings on both.",
                    minutes,
                    "zipline"
                  ),
                  formatNumber(minutes)
                )
              : sprintf(
                  /* translators: %s: a number of minutes. */
                  _n(
                    "Its clock is %s minute behind this one. Zipline allows for it, but check the time settings on both.",
                    "Its clock is %s minutes behind this one. Zipline allows for it, but check the time settings on both.",
                    minutes,
                    "zipline"
                  ),
                  formatNumber(minutes)
                )}
          </p>
        )}
      </AlertDescription>
    </Alert>
  )
}

/** The other site is running a job, by its type (see JobType). */
function busyThere(type: string): string {
  switch (type) {
    case "export":
      return __(
        "It is busy with an export right now; wait for it to finish before pushing or pulling.",
        "zipline"
      )
    case "import":
      return __(
        "It is busy with an import right now; wait for it to finish before pushing or pulling.",
        "zipline"
      )
    case "check":
      return __(
        "It is busy with a check right now; wait for it to finish before pushing or pulling.",
        "zipline"
      )
    case "rollback":
      return __(
        "It is busy with a rollback right now; wait for it to finish before pushing or pulling.",
        "zipline"
      )
    case "push":
      return __(
        "It is busy with a push right now; wait for it to finish before pushing or pulling.",
        "zipline"
      )
    case "pull":
      return __(
        "It is busy with a pull right now; wait for it to finish before pushing or pulling.",
        "zipline"
      )
    case "undo_push":
      return __(
        "It is busy undoing a push right now; wait for it to finish before pushing or pulling.",
        "zipline"
      )
    default:
      return __(
        "It is busy with another job right now; wait for it to finish before pushing or pulling.",
        "zipline"
      )
  }
}

/**
 * Why a key didn't work, and what to do. When the other site can't be
 * reached as a Zipline site at all, moving the site by file always works.
 */
export function ConnectError({ error }: { error: Error }) {
  const code = error instanceof ApiError ? error.code : ""

  return (
    <Alert variant="destructive">
      <AlertCircleIcon />
      <AlertTitle>{__("Couldn’t connect", "zipline")}</AlertTitle>
      <AlertDescription>
        <p>{error.message}</p>
        {needsFileFallback(code) && <FileFallback />}
      </AlertDescription>
    </Alert>
  )
}

/** The way around a site that can't be reached: an archive file. */
export function FileFallback() {
  return (
    <p>
      {interpolate(
        __(
          "You can still move the site with a file: on the site you’re moving, <export>export it</export> and download the archive; then on the other site, <import>import</import> that file.",
          "zipline"
        ),
        {
          export: <a href={routeHref("export")} />,
          import: <a href={routeHref("import")} />,
        }
      )}
    </p>
  )
}

function AddSite() {
  const queryClient = useQueryClient()
  const [key, setKey] = useState("")
  const [label, setLabel] = useState("")
  const add = useMutation({
    mutationFn: () => addConnection(key.trim(), label.trim()),
    onSuccess: () => {
      setKey("")
      setLabel("")
      void queryClient.invalidateQueries({ queryKey: CONNECTIONS_KEY })
    },
  })
  const looksLikeKey = key.trim().startsWith("zipline1_")

  return (
    <Card>
      <CardHeader>
        <CardTitle>{__("Add a site", "zipline")}</CardTitle>
        <CardDescription>
          {__(
            "Paste the key from the other site’s Connections screen. Zipline checks it with that site before saving it.",
            "zipline"
          )}
        </CardDescription>
      </CardHeader>
      <CardContent>
        <FieldGroup>
          <Field data-invalid={key.trim() !== "" && !looksLikeKey}>
            <FieldLabel htmlFor="zipline-connection-key">
              {__("Connection key", "zipline")}
            </FieldLabel>
            <Textarea
              id="zipline-connection-key"
              value={key}
              onChange={(event) => setKey(event.target.value)}
              placeholder="zipline1_…"
              rows={3}
              spellCheck={false}
              autoComplete="off"
              className="font-mono break-all"
              aria-invalid={key.trim() !== "" && !looksLikeKey}
            />
            <FieldDescription>
              {key.trim() !== "" && !looksLikeKey
                ? __(
                    "A Zipline key starts with zipline1_. Copy the whole key again.",
                    "zipline"
                  )
                : __(
                    "Keep it private: whoever has it can replace that site.",
                    "zipline"
                  )}
            </FieldDescription>
          </Field>
          <Field>
            <FieldLabel htmlFor="zipline-connection-label">
              {__("Name (optional)", "zipline")}
            </FieldLabel>
            <Input
              id="zipline-connection-label"
              value={label}
              onChange={(event) => setLabel(event.target.value)}
              placeholder={__("Live site", "zipline")}
              maxLength={100}
            />
          </Field>
        </FieldGroup>
      </CardContent>
      <CardFooter className="flex-col items-stretch gap-4">
        <Button
          className="self-start"
          disabled={!looksLikeKey || add.isPending}
          onClick={() => add.mutate()}
        >
          {add.isPending ? (
            <Spinner data-icon="inline-start" />
          ) : (
            <PlugIcon data-icon="inline-start" />
          )}
          {add.isPending
            ? __("Checking…", "zipline")
            : __("Check and add", "zipline")}
        </Button>
        {add.isError && <ConnectError error={add.error} />}
        {add.isSuccess && (
          <Alert>
            <CircleCheckIcon />
            <AlertTitle>
              {sprintf(
                /* translators: %s: the connected site's name. */
                __("Added %s", "zipline"),
                connectionName(add.data)
              )}
            </AlertTitle>
            <AlertDescription>
              <p>
                {add.data.handshake.engine
                  ? sprintf(
                      /* translators: 1: the other site's host name, such as example.com, 2: its database, such as MySQL 8.0. */
                      __(
                        "%1$s runs %2$s. You can push to it or pull from it now.",
                        "zipline"
                      ),
                      host(add.data.site.home || add.data.api),
                      add.data.handshake.engine.label
                    )
                  : sprintf(
                      /* translators: %s: the other site's host name, such as example.com. */
                      __(
                        "%s. You can push to it or pull from it now.",
                        "zipline"
                      ),
                      host(add.data.site.home || add.data.api)
                    )}
              </p>
              {!add.data.secure && (
                <p>
                  {__(
                    "The connection isn’t encrypted (http). Requests are signed so nobody can change them, but the site’s data could be read on the way. Use https on live sites.",
                    "zipline"
                  )}
                </p>
              )}
            </AlertDescription>
          </Alert>
        )}
      </CardFooter>
    </Card>
  )
}

function SiteKeyCard() {
  const queryClient = useQueryClient()
  const status = useQuery({ queryKey: SITE_KEY_KEY, queryFn: getSiteKey })
  const [lifetime, setLifetime] = useState("0")
  const [created, setCreated] = useState<CreatedSiteKey | null>(null)
  const create = useMutation({
    mutationFn: () => createSiteKey(Number(lifetime)),
    onSuccess: (key) => {
      setCreated(key)
      queryClient.setQueryData(SITE_KEY_KEY, key)
    },
  })
  const revoke = useMutation({
    mutationFn: revokeSiteKey,
    onSuccess: (key) => {
      setCreated(null)
      queryClient.setQueryData(SITE_KEY_KEY, key)
    },
  })

  const key = status.data
  const working = create.isPending || revoke.isPending
  const lifetimes = keyLifetimes()

  return (
    <Card>
      <CardHeader>
        <CardTitle>{__("This site’s key", "zipline")}</CardTitle>
        <CardDescription>
          {__("Lets another site push to this one or pull from it.", "zipline")}
        </CardDescription>
        <CardAction>
          {key &&
            (key.exists && !key.expired ? (
              <Badge>
                <KeyRoundIcon data-icon="inline-start" />
                {_x("Active", "key status", "zipline")}
              </Badge>
            ) : (
              <Badge variant="secondary">
                {key.expired
                  ? _x("Expired", "key status", "zipline")
                  : _x("No key", "key status", "zipline")}
              </Badge>
            ))}
        </CardAction>
      </CardHeader>
      <CardContent className="flex flex-col gap-4">
        {status.isPending ? (
          <Skeleton className="h-16 w-full" />
        ) : status.isError ? (
          <p className="text-sm text-destructive">{status.error.message}</p>
        ) : (
          <>
            {created ? (
              <CreatedKey created={created} />
            ) : key?.exists ? (
              <p className="text-sm text-muted-foreground">
                {keySummary(key)}{" "}
                {__(
                  "For safety it was shown only once; to connect another site, create a new key (the old one then stops working).",
                  "zipline"
                )}
              </p>
            ) : (
              <p className="text-sm text-muted-foreground">
                {__(
                  "No other site can connect to this one. Create a key on the site you want to push to or pull from, usually the live one.",
                  "zipline"
                )}
              </p>
            )}

            <Field>
              <FieldLabel htmlFor="zipline-key-lifetime">
                {key?.exists ? __("New key", "zipline") : __("Key", "zipline")}
              </FieldLabel>
              <Select
                items={Object.fromEntries(
                  lifetimes.map((item) => [String(item.seconds), item.label])
                )}
                value={lifetime}
                onValueChange={(value) => setLifetime(value as string)}
              >
                <SelectTrigger id="zipline-key-lifetime" className="w-full">
                  <SelectValue />
                </SelectTrigger>
                <SelectContent>
                  <SelectGroup>
                    {lifetimes.map((item) => (
                      <SelectItem
                        key={item.seconds}
                        value={String(item.seconds)}
                      >
                        {item.label}
                      </SelectItem>
                    ))}
                  </SelectGroup>
                </SelectContent>
              </Select>
            </Field>
          </>
        )}
        {(create.isError || revoke.isError) && (
          <p role="alert" className="text-sm text-destructive">
            {(create.error ?? revoke.error)?.message}
          </p>
        )}
      </CardContent>
      <CardFooter className="flex-wrap gap-2">
        {key?.exists ? (
          <>
            <AlertDialog>
              <AlertDialogTrigger
                render={
                  <Button disabled={working}>
                    {create.isPending ? (
                      <Spinner data-icon="inline-start" />
                    ) : (
                      <KeyRoundIcon data-icon="inline-start" />
                    )}
                    {__("Create a new key", "zipline")}
                  </Button>
                }
              />
              <AlertDialogContent>
                <AlertDialogHeader>
                  <AlertDialogTitle>
                    {__("Replace this site’s key?", "zipline")}
                  </AlertDialogTitle>
                  <AlertDialogDescription>
                    {__(
                      "Sites using the current key can no longer connect until you add the new key there.",
                      "zipline"
                    )}
                  </AlertDialogDescription>
                </AlertDialogHeader>
                <AlertDialogFooter>
                  <AlertDialogCancel>
                    {__("Keep the current key", "zipline")}
                  </AlertDialogCancel>
                  <AlertDialogAction onClick={() => create.mutate()}>
                    {__("Create a new key", "zipline")}
                  </AlertDialogAction>
                </AlertDialogFooter>
              </AlertDialogContent>
            </AlertDialog>
            <AlertDialog>
              <AlertDialogTrigger
                render={
                  <Button variant="ghost" disabled={working}>
                    {revoke.isPending && <Spinner data-icon="inline-start" />}
                    {__("Revoke", "zipline")}
                  </Button>
                }
              />
              <AlertDialogContent>
                <AlertDialogHeader>
                  <AlertDialogTitle>
                    {__("Revoke this site’s key?", "zipline")}
                  </AlertDialogTitle>
                  <AlertDialogDescription>
                    {__(
                      "No other site can push to or pull from this one until you create a new key. A push or pull in progress stops.",
                      "zipline"
                    )}
                  </AlertDialogDescription>
                </AlertDialogHeader>
                <AlertDialogFooter>
                  <AlertDialogCancel>
                    {__("Keep it", "zipline")}
                  </AlertDialogCancel>
                  <AlertDialogAction
                    variant="destructive"
                    onClick={() => revoke.mutate()}
                  >
                    {__("Revoke", "zipline")}
                  </AlertDialogAction>
                </AlertDialogFooter>
              </AlertDialogContent>
            </AlertDialog>
          </>
        ) : (
          <Button
            disabled={working || status.isPending}
            onClick={() => create.mutate()}
          >
            {create.isPending ? (
              <Spinner data-icon="inline-start" />
            ) : (
              <KeyRoundIcon data-icon="inline-start" />
            )}
            {__("Create a key", "zipline")}
          </Button>
        )}
      </CardFooter>
    </Card>
  )
}

/** "Key ab12cd, created 3 days ago, never expires." */
function keySummary(key: SiteKeyStatus): string {
  const id = key.id ?? ""

  if (key.created) {
    const created = formatRelativeTime(key.created)

    if (!key.expires) {
      return sprintf(
        /* translators: 1: the key's ID, 2: a relative time, such as "3 days ago". */
        __("Key %1$s, created %2$s, never expires.", "zipline"),
        id,
        created
      )
    }

    return key.expired
      ? sprintf(
          /* translators: 1: the key's ID, 2: a relative time, such as "3 days ago", 3: a relative time, such as "yesterday". */
          __("Key %1$s, created %2$s, expired %3$s.", "zipline"),
          id,
          created,
          formatRelativeTime(key.expires)
        )
      : sprintf(
          /* translators: 1: the key's ID, 2: a relative time, such as "3 days ago", 3: a relative time, such as "in 30 days". */
          __("Key %1$s, created %2$s, expires %3$s.", "zipline"),
          id,
          created,
          formatRelativeTime(key.expires)
        )
  }

  if (!key.expires) {
    return sprintf(
      /* translators: %s: the key's ID. */
      __("Key %s, created earlier, never expires.", "zipline"),
      id
    )
  }

  return key.expired
    ? sprintf(
        /* translators: 1: the key's ID, 2: a relative time, such as "yesterday". */
        __("Key %1$s, created earlier, expired %2$s.", "zipline"),
        id,
        formatRelativeTime(key.expires)
      )
    : sprintf(
        /* translators: 1: the key's ID, 2: a relative time, such as "in 30 days". */
        __("Key %1$s, created earlier, expires %2$s.", "zipline"),
        id,
        formatRelativeTime(key.expires)
      )
}

/** The key just created, ready to copy. It is never shown again. */
function CreatedKey({ created }: { created: CreatedSiteKey }) {
  const [copied, setCopied] = useState(false)

  const copy = async () => {
    try {
      await navigator.clipboard.writeText(created.key)
      setCopied(true)
      window.setTimeout(() => setCopied(false), 2000)
    } catch {
      // No clipboard (plain HTTP): select the key for copying by hand.
      const field = document.getElementById(
        "zipline-created-key"
      ) as HTMLTextAreaElement | null
      field?.focus()
      field?.select()
    }
  }

  return (
    <Field>
      <FieldLabel htmlFor="zipline-created-key">
        {__("Copy this key now", "zipline")}
      </FieldLabel>
      <InputGroup>
        <InputGroupTextarea
          id="zipline-created-key"
          readOnly
          value={created.key}
          rows={4}
          className="font-mono text-xs break-all"
          onFocus={(event) => event.currentTarget.select()}
        />
        <InputGroupAddon align="block-end">
          <InputGroupButton
            className="ml-auto"
            onClick={copy}
            aria-label={
              copied ? __("Copied", "zipline") : __("Copy key", "zipline")
            }
          >
            {copied ? <CheckIcon /> : <CopyIcon />}
            {copied ? __("Copied", "zipline") : __("Copy", "zipline")}
          </InputGroupButton>
        </InputGroupAddon>
      </InputGroup>
      <FieldDescription>
        {__(
          "Paste it on the other site’s Connections screen. It’s shown only this once. Whoever has it can replace this site, so don’t share it anywhere else.",
          "zipline"
        )}
        {created.expires &&
          " " +
            sprintf(
              /* translators: %s: a relative time, such as "in 30 days". */
              __("It stops working %s.", "zipline"),
              formatRelativeTime(created.expires)
            )}
      </FieldDescription>
    </Field>
  )
}

function HowItWorks() {
  return (
    <Card>
      <CardHeader>
        <CardTitle>{__("How connecting works", "zipline")}</CardTitle>
      </CardHeader>
      <CardContent className="flex flex-col gap-4 text-sm">
        {[
          [
            __("On the live site, create a key here.", "zipline"),
            __(
              "The live site can be reached from anywhere, so it receives pushes and serves pulls.",
              "zipline"
            ),
          ],
          [
            __("On your local site, add that key.", "zipline"),
            __(
              "A local site (such as WordPress Studio) always starts the move, so it needs no key of its own.",
              "zipline"
            ),
          ],
          [
            __("Push or pull from the local site.", "zipline"),
            __(
              "Every request is signed with the key, and each answer is checked, so nothing can be changed or replayed on the way.",
              "zipline"
            ),
          ],
        ].map(([title, text], index) => (
          <div key={index} className="flex flex-col gap-4">
            {index > 0 && <Separator />}
            <div className="flex gap-3">
              <span className="flex size-6 shrink-0 items-center justify-center rounded-full bg-muted text-xs font-medium">
                {formatNumber(index + 1)}
              </span>
              <div className="flex flex-col gap-1">
                <span className="font-medium">{title}</span>
                <span className="text-muted-foreground">{text}</span>
              </div>
            </div>
          </div>
        ))}
      </CardContent>
    </Card>
  )
}
