import { __, sprintf } from "@wordpress/i18n"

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
            <EmptyTitle>
              {sprintf(
                /* translators: %s: the screen's name, such as Export. */
                __("%s is on its way", "zipline"),
                route.title()
              )}
            </EmptyTitle>
            <EmptyDescription>
              {sprintf(
                /* translators: %s: a task number in the plan, such as M2.7. */
                __(
                  "This screen is built in task %s of the Zipline plan.",
                  "zipline"
                ),
                route.task
              )}
            </EmptyDescription>
          </EmptyHeader>
        </Empty>
      </CardContent>
    </Card>
  )
}
