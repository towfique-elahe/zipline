import { useState, type FormEvent, type ReactNode } from "react"
import { useQuery, useQueryClient } from "@tanstack/react-query"
import { AlertCircleIcon, CheckIcon, KeyRoundIcon } from "lucide-react"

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
import { Button } from "@/components/ui/button"
import {
  Card,
  CardContent,
  CardDescription,
  CardFooter,
  CardHeader,
  CardTitle,
} from "@/components/ui/card"
import {
  Field,
  FieldDescription,
  FieldGroup,
  FieldLabel,
} from "@/components/ui/field"
import { Input } from "@/components/ui/input"
import { Skeleton } from "@/components/ui/skeleton"
import { Spinner } from "@/components/ui/spinner"
import { Textarea } from "@/components/ui/textarea"
import { formatBytes } from "@/lib/format"
import {
  getSettings,
  RANGES,
  revokeLinks,
  saveSettings,
  SETTINGS_KEY,
  type Settings as Values,
  type SettingsInfo,
} from "@/lib/settings"

type NumberName = keyof typeof RANGES

/** The form's values: numbers as typed, exclusions one per line. */
type Draft = Record<NumberName, string> & { exclude: string }

const toDraft = (values: Values): Draft => ({
  slice_seconds: String(values.slice_seconds),
  upload_chunk_mb: String(values.upload_chunk_mb),
  keep_jobs_days: String(values.keep_jobs_days),
  keep_backups: String(values.keep_backups),
  exclude: values.exclude.join("\n"),
})

/** Why a number is not allowed, or null when it is. */
function problem(name: NumberName, value: string): string | null {
  const [min, max] = RANGES[name]
  const number = Number(value)

  return value.trim() === "" ||
    !Number.isInteger(number) ||
    number < min ||
    number > max
    ? `Enter a whole number from ${min} to ${max}.`
    : null
}

export function Settings() {
  const info = useQuery({ queryKey: SETTINGS_KEY, queryFn: getSettings })

  if (info.isPending) {
    return <Skeleton className="h-[32rem] rounded-2xl bg-card" />
  }

  if (info.isError) {
    return (
      <Alert variant="destructive">
        <AlertCircleIcon />
        <AlertTitle>Couldn’t load the settings</AlertTitle>
        <AlertDescription>
          <p>{info.error.message}</p>
          <Button variant="outline" size="sm" onClick={() => info.refetch()}>
            Try again
          </Button>
        </AlertDescription>
      </Alert>
    )
  }

  return (
    <div className="grid grid-cols-1 items-start gap-6 lg:grid-cols-3">
      <SettingsForm info={info.data} />
      <div className="flex min-w-0 flex-col gap-6">
        <ServerFacts info={info.data} />
        <Links />
      </div>
    </div>
  )
}

function SettingsForm({ info }: { info: SettingsInfo }) {
  const queryClient = useQueryClient()
  const [draft, setDraft] = useState<Draft>(() => toDraft(info.settings))
  const [saving, setSaving] = useState(false)
  const [saved, setSaved] = useState(false)
  const [error, setError] = useState<string | null>(null)

  const dirty = JSON.stringify(draft) !== JSON.stringify(toDraft(info.settings))
  const problems = Object.fromEntries(
    (Object.keys(RANGES) as NumberName[]).map((name) => [
      name,
      problem(name, draft[name]),
    ])
  ) as Record<NumberName, string | null>
  const valid = Object.values(problems).every((item) => item === null)

  const set = (name: keyof Draft, value: string) => {
    setDraft((current) => ({ ...current, [name]: value }))
    setSaved(false)
  }

  const submit = async (event: FormEvent) => {
    event.preventDefault()

    if (!valid) {
      return
    }

    setSaving(true)
    setError(null)

    try {
      const next = await saveSettings({
        slice_seconds: Number(draft.slice_seconds),
        upload_chunk_mb: Number(draft.upload_chunk_mb),
        keep_jobs_days: Number(draft.keep_jobs_days),
        keep_backups: Number(draft.keep_backups),
        exclude: draft.exclude
          .split("\n")
          .map((line) => line.trim())
          .filter(Boolean),
      })
      queryClient.setQueryData(SETTINGS_KEY, next)
      setDraft(toDraft(next.settings))
      setSaved(true)
    } catch (failure) {
      setError(failure instanceof Error ? failure.message : String(failure))
    } finally {
      setSaving(false)
    }
  }

  const number = (
    name: NumberName,
    label: string,
    description: ReactNode,
    unit: string
  ) => (
    <Field data-invalid={problems[name] !== null || undefined}>
      <FieldLabel htmlFor={`zipline-${name}`}>{label}</FieldLabel>
      <div className="flex items-center gap-2">
        <Input
          id={`zipline-${name}`}
          type="number"
          inputMode="numeric"
          min={RANGES[name][0]}
          max={RANGES[name][1]}
          value={draft[name]}
          onChange={(event) => set(name, event.target.value)}
          aria-invalid={problems[name] !== null || undefined}
          className="w-28"
        />
        <span className="text-sm text-muted-foreground">{unit}</span>
      </div>
      <FieldDescription>{problems[name] ?? description}</FieldDescription>
    </Field>
  )

  return (
    <form
      onSubmit={submit}
      className="flex min-w-0 flex-col gap-6 lg:col-span-2"
    >
      <Card>
        <CardHeader>
          <CardTitle>Speed</CardTitle>
          <CardDescription>
            Zipline works in short requests so no host stops it halfway. Lower
            these if requests fail with 502 or 504 errors.
          </CardDescription>
        </CardHeader>
        <CardContent>
          <FieldGroup>
            {number(
              "slice_seconds",
              "Work per request",
              <>
                Each request from this screen works on a job for at most this
                long. With this server’s limits it gets {info.php.slice_seconds}{" "}
                seconds
                {info.php.max_execution_time > 0 &&
                  ` (PHP stops requests after ${info.php.max_execution_time})`}
                . WP-CLI is not limited.
              </>,
              "seconds"
            )}
            {number(
              "upload_chunk_mb",
              "Largest upload piece",
              <>
                Uploads are sent in pieces of up to this size; 0 sizes them from
                the server’s limits (post_max_size {info.php.post_max_size}).
                Now: {formatBytes(info.php.upload_chunk)}. The browser makes
                them smaller on its own on slow connections.
              </>,
              "MB"
            )}
          </FieldGroup>
        </CardContent>
      </Card>

      <Card>
        <CardHeader>
          <CardTitle>Exports</CardTitle>
          <CardDescription>
            What every export leaves out unless you change it for that export.
          </CardDescription>
        </CardHeader>
        <CardContent>
          <Field>
            <FieldLabel htmlFor="zipline-exclude">Always leave out</FieldLabel>
            <Textarea
              id="zipline-exclude"
              value={draft.exclude}
              onChange={(event) => set("exclude", event.target.value)}
              placeholder={"wp-content/uploads/backups/\n*.mp4"}
              rows={4}
              spellCheck={false}
              className="font-mono"
            />
            <FieldDescription>
              One per line. A folder ends with a slash and starts at the site
              root; a file name such as *.mp4 matches anywhere. The export
              screen starts with these, and <code>wp zipline export</code> uses
              them unless given <code>--exclude-paths</code>.
            </FieldDescription>
          </Field>
        </CardContent>
      </Card>

      <Card>
        <CardHeader>
          <CardTitle>Housekeeping</CardTitle>
          <CardDescription>
            How long Zipline keeps history and backups on this server.
          </CardDescription>
        </CardHeader>
        <CardContent>
          <FieldGroup>
            {number(
              "keep_jobs_days",
              "Keep finished jobs",
              "Finished jobs and their logs are deleted after this many days. 0 keeps them.",
              "days"
            )}
            {number(
              "keep_backups",
              "Keep import backups",
              "After each import, only this many of the newest backups are kept; older ones are deleted. 0 keeps them all. Each backup holds a full copy of the database and the files its import replaced.",
              "backups"
            )}
          </FieldGroup>
        </CardContent>
        <CardFooter className="flex-wrap gap-2">
          <Button type="submit" disabled={!dirty || !valid || saving}>
            {saving && <Spinner data-icon="inline-start" />}
            Save settings
          </Button>
          <Button
            type="button"
            variant="ghost"
            onClick={() => {
              setDraft(toDraft(info.defaults))
              setSaved(false)
            }}
          >
            Use the defaults
          </Button>
          {saved && !dirty && (
            <span
              className="flex items-center gap-1 text-sm text-muted-foreground"
              role="status"
            >
              <CheckIcon className="size-4" />
              Saved
            </span>
          )}
        </CardFooter>
      </Card>

      {error && (
        <Alert variant="destructive">
          <AlertCircleIcon />
          <AlertTitle>Couldn’t save the settings</AlertTitle>
          <AlertDescription>{error}</AlertDescription>
        </Alert>
      )}
    </form>
  )
}

function ServerFacts({ info }: { info: SettingsInfo }) {
  const { storage, php } = info
  const rows: [string, string][] = [
    [
      "Archives",
      `${storage.archives.count} · ${formatBytes(storage.archives.bytes)}`,
    ],
    ["Kept files of backups", formatBytes(storage.backups)],
    ["Jobs and logs", formatBytes(storage.jobs)],
    [
      "Free space",
      storage.free === null ? "unknown" : formatBytes(storage.free),
    ],
    ["PHP", php.version],
    [
      "max_execution_time",
      php.max_execution_time > 0 ? `${php.max_execution_time} s` : "none",
    ],
    ["memory_limit", php.memory_limit],
    ["upload_max_filesize", php.upload_max_filesize],
    ["post_max_size", php.post_max_size],
  ]

  return (
    <Card>
      <CardHeader>
        <CardTitle>Storage and server</CardTitle>
        <CardDescription className="break-all">
          Zipline keeps everything in {storage.path}, which the web server
          refuses to serve.
        </CardDescription>
      </CardHeader>
      <CardContent>
        <dl className="flex flex-col gap-2 text-sm">
          {rows.map(([label, value]) => (
            <div key={label} className="flex justify-between gap-4">
              <dt className="text-muted-foreground">{label}</dt>
              <dd className="text-right tabular-nums">{value}</dd>
            </div>
          ))}
        </dl>
      </CardContent>
    </Card>
  )
}

function Links() {
  const [state, setState] = useState<"idle" | "busy" | "done">("idle")
  const [error, setError] = useState<string | null>(null)
  const [open, setOpen] = useState(false)

  const revoke = async () => {
    setOpen(false)
    setState("busy")
    setError(null)

    try {
      await revokeLinks()
      setState("done")
    } catch (failure) {
      setError(failure instanceof Error ? failure.message : String(failure))
      setState("idle")
    }
  }

  return (
    <Card>
      <CardHeader>
        <CardTitle>Download links</CardTitle>
        <CardDescription>
          Links to archives work without logging in until they expire. Revoke
          them all if one reached the wrong person.
        </CardDescription>
      </CardHeader>
      <CardContent className="flex flex-col gap-3">
        <AlertDialog open={open} onOpenChange={setOpen}>
          <AlertDialogTrigger
            render={
              <Button variant="outline" disabled={state === "busy"}>
                {state === "busy" ? (
                  <Spinner data-icon="inline-start" />
                ) : (
                  <KeyRoundIcon data-icon="inline-start" />
                )}
                Revoke all links
              </Button>
            }
          />
          <AlertDialogContent>
            <AlertDialogHeader>
              <AlertDialogTitle>Revoke every download link?</AlertDialogTitle>
              <AlertDialogDescription>
                Every link handed out so far stops working at once, including
                downloads not yet started. Archives stay; make new links as
                needed.
              </AlertDialogDescription>
            </AlertDialogHeader>
            <AlertDialogFooter>
              <AlertDialogCancel>Keep them</AlertDialogCancel>
              <AlertDialogAction variant="destructive" onClick={revoke}>
                Revoke all links
              </AlertDialogAction>
            </AlertDialogFooter>
          </AlertDialogContent>
        </AlertDialog>
        {state === "done" && (
          <p
            className="flex items-center gap-1 text-sm text-muted-foreground"
            role="status"
          >
            <CheckIcon className="size-4" />
            Every earlier link has stopped working.
          </p>
        )}
        {error && (
          <Alert variant="destructive">
            <AlertCircleIcon />
            <AlertTitle>Couldn’t revoke the links</AlertTitle>
            <AlertDescription>{error}</AlertDescription>
          </Alert>
        )}
      </CardContent>
    </Card>
  )
}
