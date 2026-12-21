import { __, sprintf } from "@wordpress/i18n"

import { config } from "@/lib/config"

/** An error response from Zipline's REST API (a WP_Error). */
export class ApiError extends Error {
  readonly status: number
  readonly code: string
  /** The WP_Error's data, such as an upload's offset. */
  readonly data: Record<string, unknown>

  constructor(
    message: string,
    status: number,
    code: string,
    data: Record<string, unknown> = {}
  ) {
    super(message)
    this.name = "ApiError"
    this.status = status
    this.code = code
    this.data = data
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

/** Header that carries a job token (see JobsController). */
export const JOB_TOKEN_HEADER = "X-Zipline-Job-Token"

export type ApiFetchInit = RequestInit & {
  params?: Record<string, string>
  /**
   * Authenticate with a job token instead of the REST nonce. Used for one
   * job's routes, which must keep working after an import swaps the users
   * table and logs the admin out. The nonce is left out on purpose:
   * WordPress rejects a stale nonce before Zipline can check the token.
   */
  jobToken?: string
}

/**
 * Calls a zipline/v1 route with the logged-in user's cookie and REST nonce,
 * or with a job token.
 */
export async function apiFetch<T>(
  path: string,
  init: ApiFetchInit = {}
): Promise<T> {
  const { params, headers, jobToken, ...rest } = init
  const auth: Record<string, string> = jobToken
    ? { [JOB_TOKEN_HEADER]: jobToken }
    : { "X-WP-Nonce": config.nonce }

  // _locale=user: WordPress answers in the admin's language, not the site's.
  const response = await fetch(apiUrl(path, { _locale: "user", ...params }), {
    ...rest,
    credentials: "same-origin",
    cache: "no-store",
    headers: {
      Accept: "application/json",
      ...(typeof rest.body === "string"
        ? { "Content-Type": "application/json" }
        : {}),
      ...auth,
      ...headers,
    },
  })

  const body: unknown = await response.json().catch(() => null)

  if (!response.ok) {
    const error = (body ?? {}) as {
      message?: string
      code?: string
      data?: Record<string, unknown>
    }

    throw new ApiError(
      error.message ??
        sprintf(
          /* translators: %d: an HTTP status code, such as 500. */
          __("The request failed with status %d.", "zipline"),
          response.status
        ),
      response.status,
      error.code ?? "unknown_error",
      error.data ?? {}
    )
  }

  return body as T
}
