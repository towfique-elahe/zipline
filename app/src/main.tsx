import { QueryClient, QueryClientProvider } from "@tanstack/react-query"
import { StrictMode } from "react"
import { createRoot } from "react-dom/client"

import "./index.css"
import App from "./App.tsx"
import { ThemeProvider } from "@/components/theme-provider.tsx"
import { TooltipProvider } from "@/components/ui/tooltip"
import { getPortalContainer, ROOT_ID } from "@/lib/portal"

const root = document.getElementById(ROOT_ID)

const queryClient = new QueryClient({
  defaultOptions: {
    // wp-admin tabs stay open for hours; refetch only when a screen asks.
    queries: { retry: 1, refetchOnWindowFocus: false },
  },
})

if (root) {
  // Create the overlay container up front so the theme class lands on it too.
  getPortalContainer()

  createRoot(root).render(
    <StrictMode>
      <QueryClientProvider client={queryClient}>
        <ThemeProvider>
          <TooltipProvider>
            <App />
          </TooltipProvider>
        </ThemeProvider>
      </QueryClientProvider>
    </StrictMode>
  )
}
