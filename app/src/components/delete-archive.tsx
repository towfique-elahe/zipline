import { useState } from "react"
import { useQueryClient } from "@tanstack/react-query"
import { AlertCircleIcon, Trash2Icon } from "lucide-react"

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
import { Spinner } from "@/components/ui/spinner"
import {
  ARCHIVES_KEY,
  deleteArchive,
  type ArchiveSummary,
} from "@/lib/archives"
import { formatBytes } from "@/lib/format"

/** Deletes an archive after asking; refused while a job uses it. */
export function DeleteArchive({ archive }: { archive: ArchiveSummary }) {
  const queryClient = useQueryClient()
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState<string | null>(null)

  const remove = async () => {
    setBusy(true)
    setError(null)

    try {
      await deleteArchive(archive.name)
      await queryClient.invalidateQueries({ queryKey: ARCHIVES_KEY })
    } catch (failure) {
      setError(failure instanceof Error ? failure.message : String(failure))
      setBusy(false)
    }
  }

  return (
    <AlertDialog onOpenChange={(open) => !open && setError(null)}>
      <AlertDialogTrigger
        render={
          <Button
            variant="ghost"
            size="icon-sm"
            aria-label={`Delete ${archive.name}`}
          >
            <Trash2Icon />
          </Button>
        }
      />
      <AlertDialogContent>
        <AlertDialogHeader>
          <AlertDialogTitle>Delete this archive?</AlertDialogTitle>
          <AlertDialogDescription>
            {archive.name} ({formatBytes(archive.size)}) is removed from this
            server, and download links to it stop working. Copies you downloaded
            are not affected.
          </AlertDialogDescription>
        </AlertDialogHeader>
        {error && (
          <Alert variant="destructive">
            <AlertCircleIcon />
            <AlertTitle>Couldn’t delete it</AlertTitle>
            <AlertDescription>{error}</AlertDescription>
          </Alert>
        )}
        <AlertDialogFooter>
          <AlertDialogCancel>Keep it</AlertDialogCancel>
          {!error && (
            <AlertDialogAction
              variant="destructive"
              disabled={busy}
              onClick={remove}
            >
              {busy && <Spinner data-icon="inline-start" />}
              Delete archive
            </AlertDialogAction>
          )}
        </AlertDialogFooter>
      </AlertDialogContent>
    </AlertDialog>
  )
}
