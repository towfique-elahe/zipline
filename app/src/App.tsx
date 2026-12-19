import { Button } from "@/components/ui/button"

// Placeholder until the app shell lands (task 0.5).
export function App() {
  return (
    <div className="flex min-h-svh items-start p-6">
      <div className="flex max-w-md min-w-0 flex-col gap-3 text-sm">
        <h1 className="font-heading text-2xl font-medium">Zipline</h1>
        <p className="text-muted-foreground">
          Move your WordPress site to any host, fast and smooth, in just a few
          clicks.
        </p>
        <div className="flex gap-2">
          <Button>Export</Button>
          <Button variant="secondary">Import</Button>
        </div>
      </div>
    </div>
  )
}

export default App
