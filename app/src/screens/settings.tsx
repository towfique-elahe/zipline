import { useState, type FormEvent, type ReactNode } from "react"
import { useQuery, useQueryClient } from "@tanstack/react-query"
import { AlertCircleIcon, CheckIcon, KeyRoundIcon } from "lucide-react"
import { __, _n, _x, sprintf } from "@wordpress/i18n"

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
import { formatBytes, formatNumber } from "@/lib/format"
import { interpolate } from "@/lib/interpolate"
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
    ? sprintf(
        /* translators: 1: the smallest number allowed, 2: the largest number allowed. */
        __("Enter a whole number from %1$s to %2$s.", "zipline"),
        formatNumber(min),
        formatNumber(max)
      )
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
        <AlertTitle>{__("Couldn’t load the settings", "zipline")}</AlertTitle>
        <AlertDescription>
          <p>{info.error.message}</p>
          <Button variant="outline" size="sm" onClick={() => info.refetch()}>
            {__("Try again", "zipline")}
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
          <CardTitle>{__("Speed", "zipline")}</CardTitle>
          <CardDescription>
            {__(
              "Zipline works in short requests so no host stops it halfway. Lower these if requests fail with 502 or 504 errors.",
              "zipline"
            )}
          </CardDescription>
        </CardHeader>
        <CardContent>
          <FieldGroup>
            {number(
              "slice_seconds",
              __("Work per request", "zipline"),
              info.php.max_execution_time > 0
                ? sprintf(
                    /* translators: 1: seconds each request gets, 2: PHP's max_execution_time setting, in seconds. */
                    _n(
                      "Each request from this screen works on a job for at most this long. With this server’s limits it gets %1$s second (PHP stops requests after %2$s). WP-CLI is not limited.",
                      "Each request from this screen works on a job for at most this long. With this server’s limits it gets %1$s seconds (PHP stops requests after %2$s). WP-CLI is not limited.",
                      info.php.slice_seconds,
                      "zipline"
                    ),
                    formatNumber(info.php.slice_seconds),
                    formatNumber(info.php.max_execution_time)
                  )
                : sprintf(
                    /* translators: %s: seconds each request gets. */
                    _n(
                      "Each request from this screen works on a job for at most this long. With this server’s limits it gets %s second. WP-CLI is not limited.",
                      "Each request from this screen works on a job for at most this long. With this server’s limits it gets %s seconds. WP-CLI is not limited.",
                      info.php.slice_seconds,
                      "zipline"
                    ),
                    formatNumber(info.php.slice_seconds)
                  ),
              _x("seconds", "unit after a number field", "zipline")
            )}
            {number(
              "upload_chunk_mb",
              __("Largest upload piece", "zipline"),
              sprintf(
                /* translators: 1: PHP's post_max_size setting, such as 64M, 2: the upload piece size now in use, such as 8 MB. */
                __(
                  "Uploads are sent in pieces of up to this size; 0 sizes them from the server’s limits (post_max_size %1$s). Now: %2$s. The browser makes them smaller on its own on slow connections.",
                  "zipline"
                ),
                info.php.post_max_size,
                formatBytes(info.php.upload_chunk)
              ),
              _x("MB", "unit: megabytes", "zipline")
            )}
          </FieldGroup>
        </CardContent>
      </Card>

      <Card>
        <CardHeader>
          <CardTitle>{__("Exports", "zipline")}</CardTitle>
          <CardDescription>
            {__(
              "What every export leaves out unless you change it for that export.",
              "zipline"
            )}
          </CardDescription>
        </CardHeader>
        <CardContent>
          <Field>
            <FieldLabel htmlFor="zipline-exclude">
              {__("Always leave out", "zipline")}
            </FieldLabel>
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
              {interpolate(
                __(
                  "One per line. A folder ends with a slash and starts at the site root; a file name such as *.mp4 matches anywhere. The export screen starts with these, and <code>wp zipline export</code> uses them unless given <code>--exclude-paths</code>.",
                  "zipline"
                ),
                { code: <code /> }
              )}
            </FieldDescription>
          </Field>
        </CardContent>
      </Card>

      <Card>
        <CardHeader>
          <CardTitle>{__("Housekeeping", "zipline")}</CardTitle>
          <CardDescription>
            {__(
              "How long Zipline keeps history and backups on this server.",
              "zipline"
            )}
          </CardDescription>
        </CardHeader>
        <CardContent>
          <FieldGroup>
            {number(
              "keep_jobs_days",
              __("Keep finished jobs", "zipline"),
              __(
                "Finished jobs and their logs are deleted after this many days. 0 keeps them.",
                "zipline"
              ),
              _x("days", "unit after a number field", "zipline")
            )}
            {number(
              "keep_backups",
              __("Keep import backups", "zipline"),
              __(
                "After each import, only this many of the newest backups are kept; older ones are deleted. 0 keeps them all. Each backup holds a full copy of the database and the files its import replaced.",
                "zipline"
              ),
              _x("backups", "unit after a number field", "zipline")
            )}
          </FieldGroup>
        </CardContent>
        <CardFooter className="flex-wrap gap-2">
          <Button type="submit" disabled={!dirty || !valid || saving}>
            {saving && <Spinner data-icon="inline-start" />}
            {__("Save settings", "zipline")}
          </Button>
          <Button
            type="button"
            variant="ghost"
            onClick={() => {
              setDraft(toDraft(info.defaults))
              setSaved(false)
            }}
          >
            {__("Use the defaults", "zipline")}
          </Button>
          {saved && !dirty && (
            <span
              className="flex items-center gap-1 text-sm text-muted-foreground"
              role="status"
            >
              <CheckIcon className="size-4" />
              {__("Saved", "zipline")}
            </span>
          )}
        </CardFooter>
      </Card>

      {error && (
        <Alert variant="destructive">
          <AlertCircleIcon />
          <AlertTitle>{__("Couldn’t save the settings", "zipline")}</AlertTitle>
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
      __("Archives", "zipline"),
      sprintf(
        /* translators: 1, 2: two short facts shown side by side, such as a size and a time. Keep the separator or use your language’s. */
        __("%1$s · %2$s", "zipline"),
        formatNumber(storage.archives.count),
        formatBytes(storage.archives.bytes)
      ),
    ],
    [__("Kept files of backups", "zipline"), formatBytes(storage.backups)],
    [__("Jobs and logs", "zipline"), formatBytes(storage.jobs)],
    [
      __("Free space", "zipline"),
      storage.free === null
        ? _x("unknown", "free space", "zipline")
        : formatBytes(storage.free),
    ],
    ["PHP", php.version],
    [
      "max_execution_time",
      php.max_execution_time > 0
        ? sprintf(
            /* translators: %d: a number of seconds. */
            __("%d s", "zipline"),
            php.max_execution_time
          )
        : _x("none", "no time limit", "zipline"),
    ],
    ["memory_limit", php.memory_limit],
    ["upload_max_filesize", php.upload_max_filesize],
    ["post_max_size", php.post_max_size],
  ]

  return (
    <Card>
      <CardHeader>
        <CardTitle>{__("Storage and server", "zipline")}</CardTitle>
        <CardDescription className="break-all">
          {sprintf(
            /* translators: %s: a folder path on the server. */
            __(
              "Zipline keeps everything in %s, which the web server refuses to serve.",
              "zipline"
            ),
            storage.path
          )}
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
        <CardTitle>{__("Download links", "zipline")}</CardTitle>
        <CardDescription>
          {__(
            "Links to archives work without logging in until they expire. Revoke them all if one reached the wrong person.",
            "zipline"
          )}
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
                {__("Revoke all links", "zipline")}
              </Button>
            }
          />
          <AlertDialogContent>
            <AlertDialogHeader>
              <AlertDialogTitle>
                {__("Revoke every download link?", "zipline")}
              </AlertDialogTitle>
              <AlertDialogDescription>
                {__(
                  "Every link handed out so far stops working at once, including downloads not yet started. Archives stay; make new links as needed.",
                  "zipline"
                )}
              </AlertDialogDescription>
            </AlertDialogHeader>
            <AlertDialogFooter>
              <AlertDialogCancel>
                {__("Keep them", "zipline")}
              </AlertDialogCancel>
              <AlertDialogAction variant="destructive" onClick={revoke}>
                {__("Revoke all links", "zipline")}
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
            {__("Every earlier link has stopped working.", "zipline")}
          </p>
        )}
        {error && (
          <Alert variant="destructive">
            <AlertCircleIcon />
            <AlertTitle>
              {__("Couldn’t revoke the links", "zipline")}
            </AlertTitle>
            <AlertDescription>{error}</AlertDescription>
          </Alert>
        )}
      </CardContent>
    </Card>
  )
}
