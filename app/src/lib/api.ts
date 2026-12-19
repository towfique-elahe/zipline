import { config } from "@/lib/config"

/** An error response from Zipline's REST API (a WP_Error). */
export class ApiError extends Error {
  readonly status: number
  readonly code: string

  constructor(message: string, status: number, code: string) {
    super(message)
    this.name = "ApiError"
    this.status = status
    this.code = code
  }
}

/**
 * Builds a URL for a zipline/v1 route. Works with pretty permalinks
 * (/wp-json/zipline/v1/) and plain ones (?rest_route=/zipline/v1/).
 */
export function apiUrl(path: string, params?: Record<string, string>): string {
  const url = new URL(config.restUrl, window.location.href)
  const route = url.searchParams.get("rest_route")

  if (route !== null) {
    url.searchParams.set("rest_route", route.replace(/\/?$/, "/") + path)
  } else {
    url.pathname = url.pathname.replace(/\/?$/, "/") + path
  }

  for (const [key, value] of Object.entries(params ?? {})) {
    url.searchParams.set(key, value)
  }

  return url.toString()
}

/** Calls a zipline/v1 route with the logged-in user's cookie and REST nonce. */
export async function apiFetch<T>(
  path: string,
  init: RequestInit & { params?: Record<string, string> } = {}
): Promise<T> {
  const { params, headers, ...rest } = init
  const response = await fetch(apiUrl(path, params), {
    ...rest,
    credentials: "same-origin",
    headers: {
      Accept: "application/json",
      "X-WP-Nonce": config.nonce,
      ...headers,
    },
  })

  const body: unknown = await response.json().catch(() => null)

  if (!response.ok) {
    const error = (body ?? {}) as { message?: string; code?: string }

    throw new ApiError(
      error.message ?? `The request failed with status ${response.status}.`,
      response.status,
      error.code ?? "unknown_error"
    )
  }

  return body as T
}
