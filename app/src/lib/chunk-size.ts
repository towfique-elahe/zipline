/** Smallest chunk tried when a proxy keeps refusing big request bodies. */
export const MIN_CHUNK = 64 * 1024

/**
 * Seconds each chunk should take. Chunks grow on fast connections and shrink
 * on slow ones, so progress keeps moving and no request runs long enough to
 * hit a proxy's timeout.
 */
export const TARGET_SECONDS = 4

/**
 * The next chunk size: aimed at TARGET_SECONDS from how long the last one
 * took, at most doubling at a time, within [MIN_CHUNK, ceiling], in whole
 * 64 KB blocks.
 */
export function nextChunkSize(
  current: number,
  seconds: number,
  ceiling: number
): number {
  const aimed = (current * TARGET_SECONDS) / Math.max(seconds, 0.05)
  const size = Math.min(aimed, current * 2, ceiling)

  return Math.max(MIN_CHUNK, Math.floor(size / MIN_CHUNK) * MIN_CHUNK)
}
