import { useState } from "react"
import { useQueryClient } from "@tanstack/react-query"
import { AlertCircleIcon, CircleCheckIcon, LogInIcon } from "lucide-react"

import { JobActivity, JobProgress } from "@/components/job-progress"
import { Alert, AlertDescription, AlertTitle } from "@/components/ui/alert"
import { Button } from "@/components/ui/button"
import {
  Card,
  CardDescription,
  CardFooter,
  CardHeader,
  CardTitle,
} from "@/components/ui/card"
import { Skeleton } from "@/components/ui/skeleton"
import { Spinner } from "@/components/ui/spinner"
import { useJobRunner } from "@/hooks/use-job-runner"
import { config } from "@/lib/config"
import { formatNumber } from "@/lib/format"
import { createJob, isFinished } from "@/lib/jobs"

const JOBS_KEY = ["jobs"] as const

/** A rollback in progress, then how it ended. */
export function RollbackJob({
  id,
  onBack,
  onRestart,
  backLabel = "Back to import",
}: {
  id: string
  onBack: () => void
  onRestart: (id: string) => void
  backLabel?: string
}) {
  const queryClient = useQueryClient()
  const runner = useJobRunner(id)
  const { job } = runner
  const [restarting, setRestarting] = useState(false)
  const [restartError, setRestartError] = useState<string | null>(null)

  const back = () => {
    void queryClient.invalidateQueries({ queryKey: JOBS_KEY })
    onBack()
  }

  if (runner.fatal) {
    return (
      <Alert variant="destructive">
        <AlertCircleIcon />
        <AlertTitle>Zipline can’t follow this rollback</AlertTitle>
        <AlertDescription>
          <p>{runner.fatal.message}</p>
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
    return (
      <div className="grid grid-cols-1 gap-6 lg:grid-cols-3">
        <Skeleton className="h-80 rounded-2xl bg-card lg:col-span-2" />
        <Skeleton className="h-80 rounded-2xl bg-card" />
      </div>
    )
  }

  const restored = formatNumber(job.result.restored ?? 0)
  const removed = formatNumber(job.result.removed ?? 0)
  const databaseBack = job.result.database === true

  const restart = async () => {
    setRestarting(true)
    setRestartError(null)

    try {
      const next = await createJob({
        type: "rollback",
        options: { backup: job.result.backup ?? "", confirm: true },
      })
      onRestart(next.id)
    } catch (failure) {
      setRestartError(
        failure instanceof Error ? failure.message : String(failure)
      )
      setRestarting(false)
    }
  }

  return (
    <div className="grid grid-cols-1 items-start gap-6 lg:grid-cols-3">
      <div className="flex min-w-0 flex-col gap-6 lg:col-span-2">
        {job.status === "done" && (
          <Card>
            <CardHeader>
              <CardTitle className="flex items-center gap-2">
                <CircleCheckIcon className="size-5" />
                Import undone
              </CardTitle>
              <CardDescription>
                This site is back to how it was before the import: {restored}{" "}
                files put back, {removed} removed, and its previous database
                restored. Log in with this site’s own accounts.
              </CardDescription>
            </CardHeader>
            <CardFooter className="gap-2">
              <Button
                size="lg"
                nativeButton={false}
                render={<a href={config.loginUrl} />}
              >
                <LogInIcon data-icon="inline-start" />
                Log in
              </Button>
              <Button variant="outline" size="lg" onClick={back}>
                {backLabel}
              </Button>
            </CardFooter>
          </Card>
        )}

        {databaseBack && !isFinished(job) && (
          <Alert>
            <LogInIcon />
            <AlertTitle>The previous database is live again</AlertTitle>
            <AlertDescription>
              Its own users are back, so this tab may show you as logged out.
              Keep it open while Zipline finishes.
            </AlertDescription>
          </Alert>
        )}

        {job.status === "failed" && (
          <Alert variant="destructive">
            <AlertCircleIcon />
            <AlertTitle>The rollback stopped</AlertTitle>
            <AlertDescription>
              <p>{job.error}</p>
              <p>
                The backup is still there, and running the rollback again
                carries on safely from where it stopped. You can also run{" "}
                <code>wp zipline rollback</code>.
              </p>
              <Button
                variant="outline"
                size="sm"
                disabled={restarting}
                onClick={restart}
              >
                {restarting && <Spinner data-icon="inline-start" />}
                Try again
              </Button>
              {restartError && <p>{restartError}</p>}
            </AlertDescription>
          </Alert>
        )}

        <JobProgress
          job={job}
          title="Undoing the import"
          connection={runner.connection}
          retryAt={runner.retryAt}
          onRetry={runner.retry}
        />
      </div>

      <JobActivity log={runner.log} />
    </div>
  )
}
