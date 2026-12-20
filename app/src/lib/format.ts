const UNITS = ["B", "KB", "MB", "GB", "TB"] as const

/** 336069765 → "336 MB". Decimal units, as file managers and hosts show them. */
export function formatBytes(bytes: number): string {
  if (!Number.isFinite(bytes) || bytes <= 0) {
    return "0 B"
  }

  let exponent = Math.min(Math.floor(Math.log10(bytes) / 3), UNITS.length - 1)
  let value = bytes / 1000 ** exponent
  let digits = value >= 100 || exponent === 0 ? 0 : 1

  // Rounding can carry into the next unit (999.96 KB → 1.0 MB).
  if (Number(value.toFixed(digits)) >= 1000 && exponent < UNITS.length - 1) {
    exponent += 1
    value = bytes / 1000 ** exponent
    digits = 1
  }

  // Same as Zipline\Support\Bytes::format() on the server.
  return `${value.toFixed(digits)} ${UNITS[exponent]}`
}

export function formatNumber(value: number): string {
  return new Intl.NumberFormat().format(value)
}

/** Unix timestamp (seconds) → "3 minutes ago". */
export function formatRelativeTime(timestamp: number): string {
  const seconds = Math.round(timestamp - Date.now() / 1000)
  const format = new Intl.RelativeTimeFormat(undefined, { numeric: "auto" })

  if (Math.abs(seconds) < 60) {
    return format.format(seconds, "second")
  }
  if (Math.abs(seconds) < 3600) {
    return format.format(Math.round(seconds / 60), "minute")
  }
  if (Math.abs(seconds) < 86400) {
    return format.format(Math.round(seconds / 3600), "hour")
  }
  return format.format(Math.round(seconds / 86400), "day")
}

/** 83 → "1 min 23 s"; 3720 → "1 h 2 min". */
export function formatDuration(totalSeconds: number): string {
  const seconds = Math.max(0, Math.round(totalSeconds))

  if (seconds < 60) {
    return `${seconds} s`
  }
  if (seconds < 3600) {
    const rest = seconds % 60
    return `${Math.floor(seconds / 60)} min${rest ? ` ${rest} s` : ""}`
  }

  const minutes = Math.floor((seconds % 3600) / 60)
  return `${Math.floor(seconds / 3600)} h${minutes ? ` ${minutes} min` : ""}`
}

/** A rough time left: "less than a minute", "about 4 min", "about 1 h 10 min". */
export function formatTimeLeft(seconds: number): string {
  if (seconds < 60) {
    return "less than a minute left"
  }
  if (seconds < 3600) {
    return `about ${Math.ceil(seconds / 60)} min left`
  }
  return `about ${formatDuration(Math.ceil(seconds / 600) * 600)} left`
}
