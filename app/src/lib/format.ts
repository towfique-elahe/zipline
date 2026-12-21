import { __, _x, sprintf } from "@wordpress/i18n"

import { locale } from "./locale.ts"

/** Unit labels, smallest first. Same strings as Zipline\Support\Bytes. */
function units(): string[] {
  return [
    _x("B", "unit: bytes", "zipline"),
    _x("KB", "unit: kilobytes", "zipline"),
    _x("MB", "unit: megabytes", "zipline"),
    _x("GB", "unit: gigabytes", "zipline"),
    _x("TB", "unit: terabytes", "zipline"),
  ]
}

/** 336069765 → "336 MB". Decimal units, as file managers and hosts show them. */
export function formatBytes(bytes: number): string {
  const labels = units()

  if (!Number.isFinite(bytes) || bytes <= 0) {
    return sprintf(
      /* translators: 1: a file size number, 2: its unit, such as MB. */
      __("%1$s %2$s", "zipline"),
      "0",
      labels[0]
    )
  }

  let exponent = Math.min(Math.floor(Math.log10(bytes) / 3), labels.length - 1)
  let value = bytes / 1000 ** exponent
  let digits = value >= 100 || exponent === 0 ? 0 : 1

  // Rounding can carry into the next unit (999.96 KB → 1.0 MB).
  if (Number(value.toFixed(digits)) >= 1000 && exponent < labels.length - 1) {
    exponent += 1
    value = bytes / 1000 ** exponent
    digits = 1
  }

  // Same as Zipline\Support\Bytes::format() on the server.
  return sprintf(
    /* translators: 1: a file size number, 2: its unit, such as MB. */
    __("%1$s %2$s", "zipline"),
    new Intl.NumberFormat(locale(), {
      minimumFractionDigits: digits,
      maximumFractionDigits: digits,
    }).format(Number(value.toFixed(digits))),
    labels[exponent]
  )
}

export function formatNumber(value: number): string {
  return new Intl.NumberFormat(locale()).format(value)
}

/** Unix timestamp (seconds) → "3 minutes ago". */
export function formatRelativeTime(timestamp: number): string {
  const seconds = Math.round(timestamp - Date.now() / 1000)
  const format = new Intl.RelativeTimeFormat(locale(), { numeric: "auto" })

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
    return sprintf(
      /* translators: %d: a number of seconds. */
      __("%d s", "zipline"),
      seconds
    )
  }

  if (seconds < 3600) {
    const minutes = Math.floor(seconds / 60)
    const rest = seconds % 60

    return rest
      ? sprintf(
          /* translators: 1: minutes, 2: seconds. */
          __("%1$d min %2$d s", "zipline"),
          minutes,
          rest
        )
      : sprintf(
          /* translators: %d: a number of minutes. */
          __("%d min", "zipline"),
          minutes
        )
  }

  const hours = Math.floor(seconds / 3600)
  const minutes = Math.floor((seconds % 3600) / 60)

  return minutes
    ? sprintf(
        /* translators: 1: hours, 2: minutes. */
        __("%1$d h %2$d min", "zipline"),
        hours,
        minutes
      )
    : sprintf(
        /* translators: %d: a number of hours. */
        __("%d h", "zipline"),
        hours
      )
}

/** A rough time left: "less than a minute", "about 4 min", "about 1 h 10 min". */
export function formatTimeLeft(seconds: number): string {
  if (seconds < 60) {
    return __("less than a minute left", "zipline")
  }

  return sprintf(
    /* translators: %s: a rough duration, such as "4 min" or "1 h 10 min". */
    __("about %s left", "zipline"),
    formatDuration(
      seconds < 3600
        ? Math.ceil(seconds / 60) * 60
        : Math.ceil(seconds / 600) * 600
    )
  )
}
