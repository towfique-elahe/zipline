import {
  AlertCircleIcon,
  ArrowDownToLineIcon,
  CircleCheckIcon,
  ArrowUpFromLineIcon,
  DatabaseIcon,
  DownloadIcon,
  RefreshCwIcon,
  UploadIcon,
  type LucideIcon,
} from "lucide-react"
import { Bar, BarChart, Cell, XAxis } from "recharts"

import { ServerChecks } from "@/components/server-checks"
import { Alert, AlertDescription, AlertTitle } from "@/components/ui/alert"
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
  ChartContainer,
  ChartTooltip,
  ChartTooltipContent,
  type ChartConfig,
} from "@/components/ui/chart"
import { Separator } from "@/components/ui/separator"
import { Skeleton } from "@/components/ui/skeleton"
import {
  useRefreshSiteSize,
  useSite,
  type SiteInfo,
  type SizePartKey,
} from "@/hooks/use-site"
import { formatBytes, formatNumber, formatRelativeTime } from "@/lib/format"
import { routeHref, screenHref } from "@/lib/router"
import type { RouteId } from "@/routes"

export function Overview() {
  const site = useSite()

  if (site.isPending) {
    return <OverviewSkeleton />
  }

  if (site.isError) {
    return (
      <Alert variant="destructive">
        <AlertCircleIcon />
        <AlertTitle>Couldn’t load this site’s details</AlertTitle>
        <AlertDescription>
          <p>{site.error.message}</p>
          <Button variant="outline" size="sm" onClick={() => site.refetch()}>
            Try again
          </Button>
        </AlertDescription>
      </Alert>
    )
  }

  return (
    <div className="flex flex-col gap-6">
      <ServerChecks checks={site.data.checks ?? []} />
      <div className="grid gap-6 lg:grid-cols-3">
        <SiteCard site={site.data} />
        <SizeCard site={site.data} className="lg:col-span-2" />
      </div>
      <QuickActions />
    </div>
  )
}

function SiteCard({ site }: { site: SiteInfo }) {
  const { engine } = site
  const databaseDetail = `${engine.name} ${engine.version}`.trim()

  const rows: [string, string][] = [
    ["WordPress", site.wpVersion],
    ["PHP", site.phpVersion],
    ["Database", databaseDetail],
    [
      "Tables",
      `${formatNumber(site.database.tables)} · prefix ${site.database.prefix}`,
    ],
    ["Theme", site.theme],
    ["Active plugins", formatNumber(site.plugins)],
  ]

  return (
    <Card>
      <CardHeader>
        <CardTitle>This site</CardTitle>
        <CardDescription className="truncate">
          {new URL(site.url).host}
        </CardDescription>
        <CardAction>
          <Badge variant="secondary">
            <DatabaseIcon data-icon="inline-start" />
            {engine.label}
          </Badge>
        </CardAction>
      </CardHeader>
      <CardContent className="flex flex-col gap-3">
        {(site.checks ?? []).length === 0 && (
          <div className="flex items-center gap-2 text-sm font-medium">
            <CircleCheckIcon className="size-4" />
            Ready to move: nothing on this server stands in the way.
          </div>
        )}
        {rows.map(([label, value]) => (
          <div key={label} className="flex items-center justify-between gap-4">
            <span className="text-muted-foreground">{label}</span>
            <span className="truncate font-medium">{value}</span>
          </div>
        ))}
      </CardContent>
      <CardFooter className="mt-auto">
        <p className="text-xs text-muted-foreground">
          {engine.type === "sqlite"
            ? "Zipline exports this SQLite site as standard SQL, so it can move to MySQL, MariaDB or another SQLite site."
            : `Zipline exports this ${engine.name} site as standard SQL, so it can move to MySQL, MariaDB or SQLite.`}
        </p>
      </CardFooter>
    </Card>
  )
}

const PARTS: Record<SizePartKey, { label: string; color: string }> = {
  database: { label: "Database", color: "var(--chart-5)" },
  media: { label: "Media", color: "var(--chart-4)" },
  plugins: { label: "Plugins", color: "var(--chart-3)" },
  themes: { label: "Themes", color: "var(--chart-2)" },
}

const chartConfig = {
  bytes: { label: "Size" },
  ...PARTS,
} satisfies ChartConfig

function SizeCard({ site, className }: { site: SiteInfo; className?: string }) {
  const refresh = useRefreshSiteSize()
  const { size } = site
  const files = size.parts.reduce((sum, part) => sum + part.files, 0)
  const data = size.parts.map((part) => ({
    ...part,
    label: PARTS[part.key].label,
  }))

  return (
    <Card className={className}>
      <CardHeader>
        <CardTitle>Site size</CardTitle>
        <CardDescription>
          What a full export of this site carries.
        </CardDescription>
        <CardAction>
          <Button
            variant="outline"
            size="sm"
            disabled={refresh.isPending}
            onClick={() => refresh.mutate()}
          >
            <RefreshCwIcon
              data-icon="inline-start"
              className={refresh.isPending ? "animate-spin" : undefined}
            />
            {refresh.isPending ? "Measuring…" : "Measure again"}
          </Button>
        </CardAction>
      </CardHeader>
      <CardContent className="flex flex-col gap-6">
        <div className="flex items-baseline gap-2">
          {!size.complete && (
            <span className="text-sm text-muted-foreground">at least</span>
          )}
          <span className="font-heading text-4xl font-medium tabular-nums">
            {formatBytes(size.total)}
          </span>
        </div>

        <ChartContainer
          config={chartConfig}
          className="aspect-auto h-44 w-full"
        >
          <BarChart
            data={data}
            margin={{ top: 4, right: 0, left: 0, bottom: 0 }}
          >
            <XAxis
              dataKey="label"
              tickLine={false}
              axisLine={false}
              tickMargin={8}
            />
            <ChartTooltip
              cursor={false}
              content={
                <ChartTooltipContent
                  hideLabel
                  formatter={(value, _name, item) => (
                    <div className="flex w-full items-center justify-between gap-4">
                      <span className="text-muted-foreground">
                        {item.payload.label}
                      </span>
                      <span className="font-medium tabular-nums">
                        {formatBytes(Number(value))}
                      </span>
                    </div>
                  )}
                />
              }
            />
            <Bar dataKey="bytes" radius={8} minPointSize={6}>
              {data.map((part) => (
                <Cell key={part.key} fill={`var(--color-${part.key})`} />
              ))}
            </Bar>
          </BarChart>
        </ChartContainer>

        <div className="grid grid-cols-2 gap-4 sm:grid-cols-4">
          {data.map((part, index) => (
            <div key={part.key} className="flex gap-4">
              {index > 0 && (
                <Separator orientation="vertical" className="max-sm:hidden" />
              )}
              <div className="flex flex-col gap-1">
                <span className="text-xs tracking-wide text-muted-foreground uppercase">
                  {part.label}
                </span>
                <span className="font-medium tabular-nums">
                  {formatBytes(part.bytes)}
                </span>
              </div>
            </div>
          ))}
        </div>
      </CardContent>
      <CardFooter>
        <p className="text-xs text-muted-foreground">
          {formatNumber(files)} files · measured{" "}
          {formatRelativeTime(size.measuredAt)}
          {!size.complete &&
            " · stopped early on a very large site, so totals are a minimum"}
        </p>
      </CardFooter>
    </Card>
  )
}

const ACTIONS: {
  title: string
  description: string
  icon: LucideIcon
  route: RouteId
  params?: Record<string, string>
  primary?: boolean
}[] = [
  {
    title: "Export",
    description: "Download this site as a .zipline file.",
    icon: DownloadIcon,
    route: "export",
    primary: true,
  },
  {
    title: "Import",
    description: "Replace this site with one from a .zipline file.",
    icon: UploadIcon,
    route: "import",
  },
  {
    title: "Push",
    description: "Send this site straight to your live host.",
    icon: ArrowUpFromLineIcon,
    route: "push-pull",
    params: { mode: "push" },
  },
  {
    title: "Pull",
    description: "Bring a live site down into this one.",
    icon: ArrowDownToLineIcon,
    route: "push-pull",
    params: { mode: "pull" },
  },
]

function QuickActions() {
  return (
    <div className="grid gap-6 sm:grid-cols-2 xl:grid-cols-4">
      {ACTIONS.map((action) => (
        <Card key={action.title}>
          <CardHeader>
            <div className="mb-2 flex size-10 items-center justify-center rounded-xl bg-muted">
              <action.icon className="size-5" />
            </div>
            <CardTitle>{action.title}</CardTitle>
            <CardDescription>{action.description}</CardDescription>
          </CardHeader>
          <CardFooter className="mt-auto">
            <Button
              className="w-full"
              variant={action.primary ? "default" : "secondary"}
              nativeButton={false}
              render={
                <a
                  href={
                    action.params
                      ? screenHref(action.route, action.params)
                      : routeHref(action.route)
                  }
                />
              }
            >
              {action.title}
            </Button>
          </CardFooter>
        </Card>
      ))}
    </div>
  )
}

// Skeletons sit on the muted canvas, so they use the card colour to stay visible.
function OverviewSkeleton() {
  return (
    <div className="flex flex-col gap-6">
      <div className="grid gap-6 lg:grid-cols-3">
        <Skeleton className="h-96 rounded-2xl bg-card" />
        <Skeleton className="h-96 rounded-2xl bg-card lg:col-span-2" />
      </div>
      <div className="grid gap-6 sm:grid-cols-2 xl:grid-cols-4">
        {ACTIONS.map((action) => (
          <Skeleton key={action.title} className="h-48 rounded-2xl bg-card" />
        ))}
      </div>
    </div>
  )
}
