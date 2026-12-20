import { AlertCircleIcon, AlertTriangleIcon } from "lucide-react"

import { Alert, AlertDescription, AlertTitle } from "@/components/ui/alert"
import type { ServerCheck } from "@/hooks/use-site"

/**
 * A server's checks: errors (which stop every job there) in one alert,
 * warnings in another. Nothing when there are none.
 */
export function ServerChecks({
  checks,
  where = "this server",
}: {
  checks: ServerCheck[]
  /** Whose server, for the titles: "this server" or another site's host. */
  where?: string
}) {
  const errors = checks.filter((check) => check.level === "error")
  const warnings = checks.filter((check) => check.level === "warning")

  return (
    <>
      {errors.length > 0 && (
        <Alert variant="destructive">
          <AlertCircleIcon />
          <AlertTitle>
            {where === "this server"
              ? "Zipline can’t move sites here yet"
              : `Zipline can’t move sites on ${where}`}
          </AlertTitle>
          <AlertDescription>
            <CheckList checks={errors} />
          </AlertDescription>
        </Alert>
      )}
      {warnings.length > 0 && (
        <Alert>
          <AlertTriangleIcon />
          <AlertTitle>Worth knowing about {where}</AlertTitle>
          <AlertDescription>
            <CheckList checks={warnings} />
          </AlertDescription>
        </Alert>
      )}
    </>
  )
}

function CheckList({ checks }: { checks: ServerCheck[] }) {
  if (checks.length === 1) {
    return <p>{checks[0].message}</p>
  }

  return (
    <ul className="flex list-disc flex-col gap-1 pl-4">
      {checks.map((check) => (
        <li key={check.id + check.message}>{check.message}</li>
      ))}
    </ul>
  )
}
