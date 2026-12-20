import { ApiError, apiFetch } from "@/lib/api"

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

/** Smallest chunk tried when a proxy keeps refusing big request bodies. */
const MIN_CHUNK = 64 * 1024

/** Failed chunks in a row before giving up (the next try resumes). */
const MAX_FAILURES = 6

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
 * Each chunk says where it starts; when the server has a different count it
 * says so and the upload carries on from the server's count. A chunk a proxy
 * refuses as too large is halved; other failures are retried with growing
 * pauses.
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
  let chunk = upload.chunkSize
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

    try {
      const status = await apiFetch<UploadStatus>(`uploads/${upload.id}`, {
        method: "POST",
        params: { offset: String(offset) },
        headers: { "Content-Type": "application/octet-stream" },
        body: file.slice(offset, Math.min(offset + chunk, file.size)),
        signal,
      })

      offset = status.offset
      failures = 0
      report()

      if (status.archive) {
        saveId(file, null)
        return status.archive
      }
    } catch (error) {
      if (signal.aborted) {
        throw error
      }

      if (error instanceof ApiError) {
        if (typeof error.data.offset === "number" && error.status === 409) {
          offset = error.data.offset
          await sleep(error.code === "zipline_upload_busy" ? 1000 : 0)
          continue
        }

        if (error.status === 413 && chunk > MIN_CHUNK) {
          chunk = Math.max(MIN_CHUNK, Math.floor(chunk / 2))
          continue
        }

        if (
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

      await sleep(Math.min(1000 * 2 ** failures, 20000))
    }
  }

  throw new Error("The upload ended without an archive. Try again.")
}

/** Abandons the upload of a file and deletes what the server has of it. */
export async function cancelUpload(file: File): Promise<void> {
  const id = savedId(file)
  saveId(file, null)

  if (id) {
    await apiFetch(`uploads/${id}`, { method: "DELETE" }).catch(() => undefined)
  }
}
