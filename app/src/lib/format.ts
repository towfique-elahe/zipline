const UNITS = ["B", "KB", "MB", "GB", "TB"] as const

/** 336069765 → "336 MB". Decimal units, as file managers and hosts show them. */
export function formatBytes(bytes: number): string {
  if (!Number.isFinite(bytes) || bytes <= 0) {
    return "0 B"
  }

  const exponent = Math.min(Math.floor(Math.log10(bytes) / 3), UNITS.length - 1)
  const value = bytes / 1000 ** exponent
  const digits = value >= 100 || exponent === 0 ? 0 : 1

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
