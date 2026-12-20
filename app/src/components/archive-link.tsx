import { useState } from "react"
import { CheckIcon, CopyIcon, LinkIcon } from "lucide-react"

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
          {compact ? "Link" : "Get a download link"}
        </Button>
        {error && (
          <Alert variant="destructive" className="basis-full">
            <AlertTitle>Couldn’t make a link</AlertTitle>
            <AlertDescription>{error}</AlertDescription>
          </Alert>
        )}
      </>
    )
  }

  const until = new Date(link.expires * 1000).toLocaleTimeString([], {
    hour: "numeric",
    minute: "2-digit",
  })

  return (
    <Field className="basis-full">
      <FieldLabel htmlFor={`link-${name}`}>Download link</FieldLabel>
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
            aria-label={copied ? "Copied" : "Copy link"}
          >
            {copied ? <CheckIcon /> : <CopyIcon />}
            {copied ? "Copied" : "Copy"}
          </InputGroupButton>
        </InputGroupAddon>
      </InputGroup>
      <FieldDescription>
        Works without logging in until {until}, from any computer: paste it into
        a browser, or fetch the archive straight onto the new server with{" "}
        <code>wget -c -O {name} 'link'</code>. Anyone with the link can download
        the archive, so share it only with people you trust.
      </FieldDescription>
    </Field>
  )
}
