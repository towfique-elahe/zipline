import assert from "node:assert/strict"
import { test } from "node:test"

import { formatBytes, formatDuration, formatTimeLeft } from "./format.ts"
import {
  retryNotice,
  secondsLeft,
  stepLabel,
  stepStates,
  weightedProgress,
} from "./job-steps.ts"

const EXPORT = ["preflight", "scan", "database", "archive", "manifest"]

test("weights progress by how long each step takes", () => {
  // Server: 3 of 5 steps done and half of "archive".
  const job = { steps: EXPORT, step: "archive", progress: (3 + 0.5) / 5 }

  // Done steps weigh 1 + 4 + 15 = 20; half of archive adds 37.5; total 100.
  assert.equal(weightedProgress(job), 0.575)
  assert.equal(weightedProgress({ ...job, step: "preflight", progress: 0 }), 0)
  assert.equal(weightedProgress({ ...job, step: null, progress: 1 }), 1)
})

test("clamps odd server values", () => {
  assert.equal(
    weightedProgress({ steps: EXPORT, step: "scan", progress: 0.9 }),
    (1 + 4) / 100
  )
  assert.equal(
    weightedProgress({ steps: ["unknown"], step: "unknown", progress: 0.5 }),
    0.5
  )
  assert.equal(weightedProgress({ steps: [], step: null, progress: 2 }), 1)
})

test("estimates time left only with enough to go on", () => {
  assert.equal(secondsLeft(0.5, 30), 30)
  assert.equal(secondsLeft(0.25, 60), 180)
  assert.equal(secondsLeft(0.02, 60), null)
  assert.equal(secondsLeft(0.5, 3), null)
  assert.equal(secondsLeft(1, 60), null)
})

test("gives each step a state", () => {
  const states = (step: string | null, status: string) =>
    stepStates({ steps: EXPORT, step, status }).map((s) => s.state)

  assert.deepEqual(states("database", "running"), [
    "done",
    "done",
    "active",
    "pending",
    "pending",
  ])
  assert.deepEqual(states(null, "done"), [
    "done",
    "done",
    "done",
    "done",
    "done",
  ])
  assert.deepEqual(states("archive", "failed"), [
    "done",
    "done",
    "done",
    "failed",
    "pending",
  ])
  assert.deepEqual(states("scan", "cancelled"), [
    "done",
    "pending",
    "pending",
    "pending",
    "pending",
  ])
})

test("labels steps for people", () => {
  assert.equal(stepLabel("archive"), "Pack files")
  assert.equal(stepLabel("swap"), "Switch to the new database")
  assert.equal(stepLabel("something-new"), "something-new")
})

test("explains a step that will be retried", () => {
  const retry = { attempt: 2, of: 5 }

  assert.equal(
    retryNotice(retry, 1_000_008_400, 1_000_000),
    "That step didn’t finish. Trying again in 9 s, at a slower pace (attempt 3 of 5)."
  )
  assert.equal(
    retryNotice(retry, null, 1_000_000),
    "That step didn’t finish. Trying again at a slower pace (attempt 3 of 5)…"
  )
  assert.equal(
    retryNotice(retry, 999_000, 1_000_000),
    "That step didn’t finish. Trying again at a slower pace (attempt 3 of 5)…"
  )
})

test("formats durations and time left", () => {
  assert.equal(formatDuration(7.4), "7 s")
  assert.equal(formatDuration(60), "1 min")
  assert.equal(formatDuration(83), "1 min 23 s")
  assert.equal(formatDuration(3720), "1 h 2 min")
  assert.equal(formatTimeLeft(42), "less than a minute left")
  assert.equal(formatTimeLeft(61), "about 2 min left")
  assert.equal(formatTimeLeft(4000), "about 1 h 10 min left")
})

test("formats sizes exactly as the server does", () => {
  // Same cases as tests/php/Unit/BytesTest.php.
  const cases: [number, string][] = [
    [0, "0 B"],
    [-5, "0 B"],
    [999, "999 B"],
    [1000, "1.0 KB"],
    [53011567, "53.0 MB"],
    [336069765, "336 MB"],
    [999960, "1.0 MB"],
    [4294967296, "4.3 GB"],
    [5e15, "5,000 TB"],
  ]

  for (const [bytes, text] of cases) {
    assert.equal(formatBytes(bytes), text)
  }
})

test("hashes like SHA-256, with and without crypto.subtle", async () => {
  const { createHash, randomBytes } = await import("node:crypto")
  const { sha256Hex, sha256HexFallback } = await import("./sha256.ts")

  // Lengths around the 55/56/64-byte padding edges, and a large random chunk.
  for (const length of [0, 1, 55, 56, 63, 64, 65, 119, 120, 1000, 300_001]) {
    const data = new Uint8Array(randomBytes(length))
    const expected = createHash("sha256").update(data).digest("hex")

    assert.equal(sha256HexFallback(data), expected, `fallback, ${length} bytes`)
    assert.equal(await sha256Hex(data), expected, `subtle, ${length} bytes`)
  }

  assert.equal(
    sha256HexFallback(new TextEncoder().encode("abc")),
    "ba7816bf8f01cfea414140de5dae2223b00361a396177a9cb410ff61f20015ad"
  )
})

test("sizes chunks to the connection", async () => {
  const { MIN_CHUNK, nextChunkSize } = await import("./chunk-size.ts")
  const MB = 1024 * 1024

  // Fast: grows, but at most doubling, and never past the ceiling.
  assert.equal(nextChunkSize(1 * MB, 0.5, 8 * MB), 2 * MB)
  assert.equal(nextChunkSize(4 * MB, 0.5, 7.2 * MB), 7.1875 * MB)
  // Slow: shrinks towards four seconds a chunk.
  assert.equal(nextChunkSize(8 * MB, 16, 8 * MB), 2 * MB)
  // Very slow: never below the minimum.
  assert.equal(nextChunkSize(MIN_CHUNK, 60, 8 * MB), MIN_CHUNK)
  // Always whole 64 KB blocks.
  assert.equal(nextChunkSize(1_000_000, 4, 8 * MB) % MIN_CHUNK, 0)
})
