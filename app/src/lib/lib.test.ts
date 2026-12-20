import assert from "node:assert/strict"
import { test } from "node:test"

import { formatBytes, formatDuration, formatTimeLeft } from "./format.ts"
import {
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
    [5e15, "5000 TB"],
  ]

  for (const [bytes, text] of cases) {
    assert.equal(formatBytes(bytes), text)
  }
})
