import { __ } from "@wordpress/i18n"

import { ApiError, apiFetch } from "@/lib/api"
import { MIN_CHUNK, nextChunkSize } from "@/lib/chunk-size"
import { sha256Hex } from "@/lib/sha256"

/** An upload as the server reports it (see src/Rest/UploadsController.php). */
type UploadStatus = {
  id: string
  name: string
  size: number
  offset: number
  chunkSize: number
  /** Set once the last chunk arrives: the archive's name in storage. */
  archive?: string
}

export type UploadProgress = {
  sent: number
  total: number
  /** Measured over this session's chunks; null until there is enough to go on. */
  bytesPerSecond: number | null
}

/** Failed chunks in a row before giving up (the next try resumes). */
const MAX_FAILURES = 6

/** A chunk taking longer than this is abandoned and sent again, smaller. */
const CHUNK_TIMEOUT_MS = 120_000

/** Header carrying a chunk's SHA-256 (see src/Rest/UploadsController.php). */
const CHECKSUM_HEADER = "X-Zipline-Chunk-Sha256"

/** A signal that aborts with the user's, or after `ms`. */
function withTimeout(signal: AbortSignal, ms: number) {
  const controller = new AbortController()
  const timer = window.setTimeout(
    () =>
      controller.abort(
        new DOMException(__("The chunk timed out.", "zipline"), "TimeoutError")
      ),
    ms
  )
  const forward = () => controller.abort(signal.reason)

  signal.addEventListener("abort", forward, { once: true })

  return {
    signal: controller.signal,
    done: () => {
      window.clearTimeout(timer)
      signal.removeEventListener("abort", forward)
    },
  }
}

const sleep = (ms: number) =>
  new Promise<void>((resolve) => window.setTimeout(resolve, ms))

// The upload ID is kept per file, so picking the same file again (after a
// reload, a dropped connection or a closed tab) carries on where it stopped.
function resumeKey(file: File): string {
  return `zipline:upload:${file.name}:${file.size}:${file.lastModified}`
}

function savedId(file: File): string | null {
  try {
    return window.localStorage.getItem(resumeKey(file))
  } catch {
    return null
  }
}

function saveId(file: File, id: string | null): void {
  try {
    if (id) {
      window.localStorage.setItem(resumeKey(file), id)
    } else {
      window.localStorage.removeItem(resumeKey(file))
    }
  } catch {
    // Without storage, an interrupted upload starts over.
  }
}

async function start(file: File): Promise<UploadStatus> {
  const id = savedId(file)

  if (id) {
    try {
      return await apiFetch<UploadStatus>(`uploads/${id}`)
    } catch {
      saveId(file, null)
    }
  }

  const upload = await apiFetch<UploadStatus>("uploads", {
    method: "POST",
    body: JSON.stringify({ name: file.name, size: file.size }),
  })
  saveId(file, upload.id)

  return upload
}

/**
 * Sends a .zipline file in chunks and returns the archive's name in storage.
 *
 * Each chunk says where it starts and carries its SHA-256. When the server
 * has a different count it says so and the upload carries on from there; a
 * chunk damaged on the way is sent again. Chunk sizes follow the connection
 * (about TARGET_SECONDS each, never above what the server accepts); a chunk
 * a proxy refuses as too large, or one that stalls, is retried at half the
 * size. Other failures are retried with growing pauses.
 */
export async function uploadArchive(
  file: File,
  onProgress: (progress: UploadProgress) => void,
  signal: AbortSignal
): Promise<string> {
  const upload = await start(file)
  const startedAt = performance.now()
  const startedFrom = upload.offset
  let offset = upload.offset
  // Start small and grow: the first chunks measure the connection.
  let ceiling = upload.chunkSize
  let chunk = Math.min(ceiling, 1024 * 1024)
  let failures = 0

  const report = () => {
    const seconds = (performance.now() - startedAt) / 1000
    const sent = offset - startedFrom

    onProgress({
      sent: offset,
      total: file.size,
      bytesPerSecond: seconds >= 2 && sent > 0 ? sent / seconds : null,
    })
  }

  report()

  while (offset < file.size) {
    signal.throwIfAborted()

    const bytes = new Uint8Array(
      await file
        .slice(offset, Math.min(offset + chunk, file.size))
        .arrayBuffer()
    )
    const checksum = await sha256Hex(bytes)
    const timeout = withTimeout(signal, CHUNK_TIMEOUT_MS)
    const sentAt = performance.now()

    try {
      const status = await apiFetch<UploadStatus>(`uploads/${upload.id}`, {
        method: "POST",
        params: { offset: String(offset) },
        headers: {
          "Content-Type": "application/octet-stream",
          [CHECKSUM_HEADER]: checksum,
        },
        body: bytes as BodyInit,
        signal: timeout.signal,
      })

      const seconds = (performance.now() - sentAt) / 1000

      offset = status.offset
      failures = 0
      chunk = nextChunkSize(chunk, seconds, ceiling)
      report()

      if (status.archive) {
        saveId(file, null)
        return status.archive
      }
    } catch (error) {
      if (signal.aborted) {
        throw error
      }

      // A stalled chunk: try again smaller.
      if (timeout.signal.aborted) {
        chunk = Math.max(MIN_CHUNK, Math.floor(chunk / 2))
      }

      if (error instanceof ApiError) {
        if (typeof error.data.offset === "number" && error.status === 409) {
          offset = error.data.offset
          await sleep(error.code === "zipline_upload_busy" ? 1000 : 0)
          continue
        }

        if (error.status === 413 && chunk > MIN_CHUNK) {
          // Something between here and PHP refuses bodies this big; never grow back past it.
          chunk = Math.max(MIN_CHUNK, Math.floor(chunk / 2))
          ceiling = chunk
          continue
        }

        // Not an archive (on the first chunk, or once complete): retrying cannot help.
        if (
          error.code === "zipline_upload_type" ||
          error.code === "zipline_upload_invalid" ||
          error.status === 404 ||
          error.status === 401 ||
          error.status === 403
        ) {
          saveId(file, null)
          throw error
        }
      }

      failures += 1

      if (failures >= MAX_FAILURES) {
        throw error
      }

      // A damaged chunk is simply sent again; anything else waits a little longer each time.
      const damaged =
        error instanceof ApiError && error.code === "zipline_upload_checksum"
      await sleep(damaged ? 0 : Math.min(1000 * 2 ** failures, 20000))
    } finally {
      timeout.done()
    }
  }

  throw new Error(
    __("The upload ended without an archive. Try again.", "zipline")
  )
}

/** Abandons the upload of a file and deletes what the server has of it. */
export async function cancelUpload(file: File): Promise<void> {
  const id = savedId(file)
  saveId(file, null)

  if (id) {
    await apiFetch(`uploads/${id}`, { method: "DELETE" }).catch(() => undefined)
  }
}
