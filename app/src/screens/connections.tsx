import { useState } from "react"
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query"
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
  KEY_LIFETIMES,
  listConnections,
  needsFileFallback,
  removeConnection,
  revokeSiteKey,
  SITE_KEY_KEY,
  type CheckedConnection,
  type Connection,
  type CreatedSiteKey,
} from "@/lib/connections"
import { formatBytes, formatRelativeTime } from "@/lib/format"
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
        <CardTitle>Sites you can push to and pull from</CardTitle>
        <CardDescription>
          Each one was added with that site’s connection key.
        </CardDescription>
      </CardHeader>
      <CardContent>
        {connections.isPending ? (
          <Skeleton className="h-24 w-full" />
        ) : connections.isError ? (
          <Alert variant="destructive">
            <AlertCircleIcon />
            <AlertTitle>Couldn’t load the connections</AlertTitle>
            <AlertDescription>{connections.error.message}</AlertDescription>
          </Alert>
        ) : connections.data.length === 0 ? (
          <Empty>
            <EmptyHeader>
              <EmptyMedia variant="icon">
                <PlugIcon />
              </EmptyMedia>
              <EmptyTitle>No sites yet</EmptyTitle>
              <EmptyDescription>
                Create a key on the other site’s Connections screen, then add it
                below.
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
            <Badge variant="outline">Zipline {connection.site.zipline}</Badge>
          )}
          {!connection.secure && (
            <Badge variant="outline">
              <LockOpenIcon data-icon="inline-start" />
              Not encrypted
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
          Push here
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
          Pull from here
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
          Check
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
                Remove
              </Button>
            }
          />
          <AlertDialogContent>
            <AlertDialogHeader>
              <AlertDialogTitle>Remove {name}?</AlertDialogTitle>
              <AlertDialogDescription>
                This site forgets the key, so it can no longer push to or pull
                from {host(home)}. The other site isn’t changed: to stop every
                site from connecting, revoke the key there.
              </AlertDialogDescription>
            </AlertDialogHeader>
            <AlertDialogFooter>
              <AlertDialogCancel>Keep it</AlertDialogCancel>
              <AlertDialogAction
                variant="destructive"
                onClick={() => remove.mutate()}
              >
                Remove
              </AlertDialogAction>
            </AlertDialogFooter>
          </AlertDialogContent>
        </AlertDialog>
      </div>

      <p className="text-xs text-muted-foreground">
        {connection.checked
          ? `Last checked ${formatRelativeTime(connection.checked)}`
          : "Not checked yet"}
        {connection.site.wordpress
          ? ` · WordPress ${connection.site.wordpress}`
          : ""}
        {connection.site.php ? ` · PHP ${connection.site.php}` : ""}
        {connection.expires
          ? ` · key expires ${formatRelativeTime(connection.expires)}`
          : ""}
      </p>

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

  return (
    <Alert>
      <CircleCheckIcon />
      <AlertTitle>Connected</AlertTitle>
      <AlertDescription>
        <p>
          {handshake.site?.name || host(checked.api)} answered with a valid
          signature
          {handshake.engine ? ` and runs ${handshake.engine.label}` : ""}.
          {handshake.storage?.free !== null &&
          handshake.storage?.free !== undefined
            ? ` ${formatBytes(handshake.storage.free)} of disk space is free there.`
            : ""}
        </p>
        {handshake.job && (
          <p>
            It is busy with a {handshake.job.type} right now; wait for it to
            finish before pushing or pulling.
          </p>
        )}
        {skew > 60 && (
          <p>
            Its clock is {Math.round(skew / 60)} minutes{" "}
            {handshake.clockOffset > 0 ? "ahead of" : "behind"} this one.
            Zipline allows for it, but check the time settings on both.
          </p>
        )}
      </AlertDescription>
    </Alert>
  )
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
      <AlertTitle>Couldn’t connect</AlertTitle>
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
      You can still move the site with a file: on the site you’re moving,{" "}
      <a href={routeHref("export")}>export it</a> and download the archive; then
      on the other site, <a href={routeHref("import")}>import</a> that file.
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
        <CardTitle>Add a site</CardTitle>
        <CardDescription>
          Paste the key from the other site’s Connections screen. Zipline checks
          it with that site before saving it.
        </CardDescription>
      </CardHeader>
      <CardContent>
        <FieldGroup>
          <Field data-invalid={key.trim() !== "" && !looksLikeKey}>
            <FieldLabel htmlFor="zipline-connection-key">
              Connection key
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
                ? "A Zipline key starts with zipline1_. Copy the whole key again."
                : "Keep it private: whoever has it can replace that site."}
            </FieldDescription>
          </Field>
          <Field>
            <FieldLabel htmlFor="zipline-connection-label">
              Name (optional)
            </FieldLabel>
            <Input
              id="zipline-connection-label"
              value={label}
              onChange={(event) => setLabel(event.target.value)}
              placeholder="Live site"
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
          {add.isPending ? "Checking…" : "Check and add"}
        </Button>
        {add.isError && <ConnectError error={add.error} />}
        {add.isSuccess && (
          <Alert>
            <CircleCheckIcon />
            <AlertTitle>Added {connectionName(add.data)}</AlertTitle>
            <AlertDescription>
              <p>
                {host(add.data.site.home || add.data.api)}
                {add.data.handshake.engine
                  ? ` runs ${add.data.handshake.engine.label}.`
                  : "."}{" "}
                You can push to it or pull from it now.
              </p>
              {!add.data.secure && (
                <p>
                  The connection isn’t encrypted (http). Requests are signed so
                  nobody can change them, but the site’s data could be read on
                  the way. Use https on live sites.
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

  return (
    <Card>
      <CardHeader>
        <CardTitle>This site’s key</CardTitle>
        <CardDescription>
          Lets another site push to this one or pull from it.
        </CardDescription>
        <CardAction>
          {key &&
            (key.exists && !key.expired ? (
              <Badge>
                <KeyRoundIcon data-icon="inline-start" />
                Active
              </Badge>
            ) : (
              <Badge variant="secondary">
                {key.expired ? "Expired" : "No key"}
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
                Key {key.id}, created{" "}
                {key.created ? formatRelativeTime(key.created) : "earlier"}
                {key.expires
                  ? `, ${key.expired ? "expired" : "expires"} ${formatRelativeTime(key.expires)}`
                  : ", never expires"}
                . For safety it was shown only once; to connect another site,
                create a new key (the old one then stops working).
              </p>
            ) : (
              <p className="text-sm text-muted-foreground">
                No other site can connect to this one. Create a key on the site
                you want to push to or pull from, usually the live one.
              </p>
            )}

            <Field>
              <FieldLabel htmlFor="zipline-key-lifetime">
                {key?.exists ? "New key" : "Key"}
              </FieldLabel>
              <Select
                items={Object.fromEntries(
                  KEY_LIFETIMES.map((item) => [
                    String(item.seconds),
                    item.label,
                  ])
                )}
                value={lifetime}
                onValueChange={(value) => setLifetime(value as string)}
              >
                <SelectTrigger id="zipline-key-lifetime" className="w-full">
                  <SelectValue />
                </SelectTrigger>
                <SelectContent>
                  <SelectGroup>
                    {KEY_LIFETIMES.map((item) => (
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
                    Create a new key
                  </Button>
                }
              />
              <AlertDialogContent>
                <AlertDialogHeader>
                  <AlertDialogTitle>Replace this site’s key?</AlertDialogTitle>
                  <AlertDialogDescription>
                    Sites using the current key can no longer connect until you
                    add the new key there.
                  </AlertDialogDescription>
                </AlertDialogHeader>
                <AlertDialogFooter>
                  <AlertDialogCancel>Keep the current key</AlertDialogCancel>
                  <AlertDialogAction onClick={() => create.mutate()}>
                    Create a new key
                  </AlertDialogAction>
                </AlertDialogFooter>
              </AlertDialogContent>
            </AlertDialog>
            <AlertDialog>
              <AlertDialogTrigger
                render={
                  <Button variant="ghost" disabled={working}>
                    {revoke.isPending && <Spinner data-icon="inline-start" />}
                    Revoke
                  </Button>
                }
              />
              <AlertDialogContent>
                <AlertDialogHeader>
                  <AlertDialogTitle>Revoke this site’s key?</AlertDialogTitle>
                  <AlertDialogDescription>
                    No other site can push to or pull from this one until you
                    create a new key. A push or pull in progress stops.
                  </AlertDialogDescription>
                </AlertDialogHeader>
                <AlertDialogFooter>
                  <AlertDialogCancel>Keep it</AlertDialogCancel>
                  <AlertDialogAction
                    variant="destructive"
                    onClick={() => revoke.mutate()}
                  >
                    Revoke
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
            Create a key
          </Button>
        )}
      </CardFooter>
    </Card>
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
      <FieldLabel htmlFor="zipline-created-key">Copy this key now</FieldLabel>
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
            aria-label={copied ? "Copied" : "Copy key"}
          >
            {copied ? <CheckIcon /> : <CopyIcon />}
            {copied ? "Copied" : "Copy"}
          </InputGroupButton>
        </InputGroupAddon>
      </InputGroup>
      <FieldDescription>
        Paste it on the other site’s Connections screen. It’s shown only this
        once. Whoever has it can replace this site, so don’t share it anywhere
        else.
        {created.expires
          ? ` It stops working ${formatRelativeTime(created.expires)}.`
          : ""}
      </FieldDescription>
    </Field>
  )
}

function HowItWorks() {
  return (
    <Card>
      <CardHeader>
        <CardTitle>How connecting works</CardTitle>
      </CardHeader>
      <CardContent className="flex flex-col gap-4 text-sm">
        {(
          [
            [
              "1",
              "On the live site, create a key here.",
              "The live site can be reached from anywhere, so it receives pushes and serves pulls.",
            ],
            [
              "2",
              "On your local site, add that key.",
              "A local site (such as WordPress Studio) always starts the move, so it needs no key of its own.",
            ],
            [
              "3",
              "Push or pull from the local site.",
              "Every request is signed with the key, and each answer is checked, so nothing can be changed or replayed on the way.",
            ],
          ] as const
        ).map(([number, title, text], index) => (
          <div key={number} className="flex flex-col gap-4">
            {index > 0 && <Separator />}
            <div className="flex gap-3">
              <span className="flex size-6 shrink-0 items-center justify-center rounded-full bg-muted text-xs font-medium">
                {number}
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
