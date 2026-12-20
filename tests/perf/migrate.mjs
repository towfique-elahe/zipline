// Drives a full migration through two sites' admin screens and times it:
// export on the source, download the archive, upload it to the destination,
// import it. Needs playwright-core (npm i playwright-core) and Chrome.
//
//   SOURCE=http://source.test DEST=http://dest.test WP_USER=admin WP_PASS=secret \
//   CHROME="/Applications/Google Chrome.app/Contents/MacOS/Google Chrome" \
//   OUT=/tmp/zipline-perf node tests/perf/migrate.mjs
//
// Prints one JSON object with each stage's time, the archive's size and the
// requests made. Both sites need Zipline; the destination is replaced.
import { createHash } from "node:crypto"
import { createReadStream, mkdirSync, statSync } from "node:fs"
import { chromium } from "playwright-core"

const { SOURCE, DEST, WP_USER = "admin", WP_PASS, CHROME, OUT = "/tmp/zipline-perf" } = process.env
const HOUR = 60 * 60 * 1000

if (!SOURCE || !DEST || !WP_PASS || !CHROME) {
  console.error("Set SOURCE, DEST, WP_PASS and CHROME (and optionally WP_USER, OUT).")
  process.exit(1)
}

mkdirSync(OUT, { recursive: true })

const browser = await chromium.launch({ executablePath: CHROME })
const result = { stages: {}, requests: {}, errors: [] }
const started = Date.now()
const stage = async (name, work) => {
  const t0 = Date.now()
  const value = await work()
  result.stages[name] = Math.round((Date.now() - t0) / 100) / 10
  console.error(`${name}: ${result.stages[name]} s`)
  return value
}

const pages = []

const open = async (site, hash) => {
  const context = await browser.newContext({ viewport: { width: 1440, height: 1000 }, acceptDownloads: true })
  const page = await context.newPage()
  pages.push(page)
  page.on("pageerror", (error) => result.errors.push(`${site}: ${error.message}`))
  page.on("response", (response) => {
    const match = response.url().match(/zipline\/v1\/(jobs\/[^/?]+\/tick|uploads\/[a-f0-9]+|archives\/[^/?]+\/download)/)
    if (!match) return
    const kind = match[1].replace(/\/[a-z]+-\d{8}-[a-f0-9]{6}\//, "/{id}/").replace(/uploads\/[a-f0-9]+/, "uploads/{id}").replace(/archives\/[^/]+\//, "archives/{name}/")
    const entry = (result.requests[kind] ??= { count: 0, failed: 0 })
    entry.count += 1
    if (response.status() >= 400 && response.status() !== 409) entry.failed += 1
  })
  await page.goto(`${site}/wp-login.php?redirect_to=${encodeURIComponent(`${site}/wp-admin/admin.php?page=zipline${hash}`)}`)
  await page.getByLabel("Username or Email Address").fill(WP_USER)
  await page.getByLabel("Password", { exact: true }).fill(WP_PASS)
  await page.getByRole("button", { name: "Log In" }).click()
  return page
}

const md5 = (file) =>
  new Promise((resolve, reject) => {
    const hash = createHash("md5")
    createReadStream(file).on("data", (chunk) => hash.update(chunk)).on("end", () => resolve(hash.digest("hex"))).on("error", reject)
  })

try {
  const source = await open(SOURCE, "#/export")
  await source.getByRole("button", { name: "Start export" }).waitFor({ timeout: 120000 })

  const name = await stage("export", async () => {
    await source.getByRole("button", { name: "Start export" }).click()
    await source.getByText("Your archive is ready").waitFor({ timeout: 2 * HOUR })
    return (await source.locator("main .rounded-xl .font-medium").first().innerText()).trim()
  })
  result.archive = name

  const file = await stage("download", async () => {
    const [download] = await Promise.all([
      source.waitForEvent("download", { timeout: HOUR }),
      source.getByRole("link", { name: "Download archive" }).or(source.getByRole("button", { name: "Download archive" })).first().click(),
    ])
    const path = `${OUT}/${download.suggestedFilename()}`
    await download.saveAs(path)
    return path
  })
  result.bytes = statSync(file).size
  result.md5 = await md5(file)

  const dest = await open(DEST, "#/import")
  await dest.getByText("Upload an archive").waitFor({ timeout: 120000 })

  await stage("upload", async () => {
    await dest.locator('input[type="file"]').setInputFiles(file)
    await dest.getByText("From this archive to this site").waitFor({ timeout: 2 * HOUR })
  })

  await stage("import", async () => {
    await dest.getByRole("checkbox").click()
    await dest.getByRole("button", { name: "Replace this site" }).click()
    await dest.getByText("Import complete", { exact: true }).waitFor({ timeout: 2 * HOUR })
  })
  await dest.screenshot({ path: `${OUT}/import-complete.png`, fullPage: true })
} catch (error) {
  result.errors.push(String(error))
  for (const [index, page] of pages.entries()) {
    await page.screenshot({ path: `${OUT}/failed-${index}.png`, fullPage: true }).catch(() => undefined)
    result.errors.push(`page ${index}: ${page.url()}`)
  }
} finally {
  result.stages.total = Math.round((Date.now() - started) / 100) / 10
  console.log(JSON.stringify(result, null, 2))
  await browser.close()
}
