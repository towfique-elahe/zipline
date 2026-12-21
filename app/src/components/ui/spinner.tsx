import { cn } from "cn"
import { Loader2Icon } from "lucide-react"
import { __ } from "@wordpress/i18n"

function Spinner({ className, ...props }: React.ComponentProps<"svg">) {
  return (
    <Loader2Icon
      data-slot="spinner"
      role="status"
      aria-label={__("Loading", "zipline")}
      className={cn("size-4 animate-spin", className)}
      {...props}
    />
  )
}

export { Spinner }
