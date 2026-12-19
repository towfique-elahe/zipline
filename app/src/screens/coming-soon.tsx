import { Card, CardContent } from "@/components/ui/card"
import {
  Empty,
  EmptyDescription,
  EmptyHeader,
  EmptyMedia,
  EmptyTitle,
} from "@/components/ui/empty"
import type { Route } from "@/routes"

/** Stand-in for screens that later tasks build. */
export function ComingSoon({ route }: { route: Route }) {
  return (
    <Card>
      <CardContent>
        <Empty>
          <EmptyHeader>
            <EmptyMedia variant="icon">
              <route.icon />
            </EmptyMedia>
            <EmptyTitle>{route.title} is on its way</EmptyTitle>
            <EmptyDescription>
              This screen is built in task {route.task} of the Zipline plan.
            </EmptyDescription>
          </EmptyHeader>
        </Empty>
      </CardContent>
    </Card>
  )
}
