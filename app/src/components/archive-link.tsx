import { useState } from "react"
import { CheckIcon, CopyIcon, LinkIcon } from "lucide-react"
import { __, _x, sprintf } from "@wordpress/i18n"

import { Alert, AlertDescription, AlertTitle } from "@/components/ui/alert"
import { Button } from "@/components/ui/button"
import { Field, FieldDescription, FieldLabel } from "@/components/ui/field"
import {
  InputGroup,
  InputGroupAddon,
  InputGroupButton,
  InputGroupInput,
} from "@/components/ui/input-group"
import { Spinner } from "@/components/ui/spinner"
import { createArchiveLink, type ArchiveLink } from "@/lib/archives"
import { interpolate } from "@/lib/interpolate"
import { locale } from "@/lib/locale"

/**
 * Makes a signed download link on request and shows it, ready to copy. The
 * link works without logging in until it expires, so the archive can be
 * fetched straight onto the new server with wget or curl.
 */
export function ArchiveLinkButton({
  name,
  compact = false,
}: {
  name: string
  /** A small button, for lists. */
  compact?: boolean
}) {
  const [link, setLink] = useState<ArchiveLink | null>(null)
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState<string | null>(null)
  const [copied, setCopied] = useState(false)

  const create = async () => {
    setBusy(true)
    setError(null)

    try {
      setLink(await createArchiveLink(name))
    } catch (failure) {
      setError(failure instanceof Error ? failure.message : String(failure))
    } finally {
      setBusy(false)
    }
  }

  const copy = async () => {
    if (!link) {
      return
    }

    try {
      await navigator.clipboard.writeText(link.url)
      setCopied(true)
      window.setTimeout(() => setCopied(false), 2000)
    } catch {
      // No clipboard (plain HTTP): the link is selected for copying by hand.
      document.getElementById(`link-${name}`)?.focus()
    }
  }

  if (!link) {
    return (
      <>
        <Button
          size={compact ? "sm" : "lg"}
          variant={compact ? "ghost" : "outline"}
          disabled={busy}
          onClick={create}
        >
          {busy ? (
            <Spinner data-icon="inline-start" />
          ) : (
            <LinkIcon data-icon="inline-start" />
          )}
          {compact
            ? _x("Link", "noun", "zipline")
            : __("Get a download link", "zipline")}
        </Button>
        {error && (
          <Alert variant="destructive" className="basis-full">
            <AlertTitle>{__("Couldn’t make a link", "zipline")}</AlertTitle>
            <AlertDescription>{error}</AlertDescription>
          </Alert>
        )}
      </>
    )
  }

  const until = new Date(link.expires * 1000).toLocaleTimeString(locale(), {
    hour: "numeric",
    minute: "2-digit",
  })

  return (
    <Field className="basis-full">
      <FieldLabel htmlFor={`link-${name}`}>
        {__("Download link", "zipline")}
      </FieldLabel>
      <InputGroup>
        <InputGroupInput
          id={`link-${name}`}
          readOnly
          value={link.url}
          onFocus={(event) => event.currentTarget.select()}
        />
        <InputGroupAddon align="inline-end">
          <InputGroupButton
            onClick={copy}
            aria-label={
              copied ? __("Copied", "zipline") : __("Copy link", "zipline")
            }
          >
            {copied ? <CheckIcon /> : <CopyIcon />}
            {copied ? __("Copied", "zipline") : _x("Copy", "verb", "zipline")}
          </InputGroupButton>
        </InputGroupAddon>
      </InputGroup>
      <FieldDescription>
        {interpolate(
          sprintf(
            /* translators: 1: a time of day, such as 3:45 PM, 2: the archive's file name. Keep the <code> tags and the command inside them. */
            __(
              "Works without logging in until %1$s, from any computer: paste it into a browser, or fetch the archive straight onto the new server with <code>wget -c -O %2$s 'link'</code>. Anyone with the link can download the archive, so share it only with people you trust.",
              "zipline"
            ),
            until,
            name
          ),
          { code: <code /> }
        )}
      </FieldDescription>
    </Field>
  )
}
