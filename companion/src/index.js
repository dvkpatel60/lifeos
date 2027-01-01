#!/usr/bin/env node
import { existsSync, mkdirSync } from 'node:fs'
import { join } from 'node:path'
import { createInterface } from 'node:readline/promises'
import { fileURLToPath } from 'node:url'
import { openBrowser, StoppedError } from './browser.js'
import { download, openLog, readJobs } from './jobs.js'
import { LEVELS, MAX_DAYS, openPermissions } from './permissions.js'

const HELP = `LifeOS companion: looks things up and prepares forms in its own browser window. It never submits.

  allow <site> <${LEVELS.join('|')}> [days]   let it work on a site, for 1 day unless you say more (at most ${MAX_DAYS})
  revoke <site>                     take that back, also during a run
  sites                             what is allowed now
  jobs                              the jobs in jobs.json
  run <job>                         open the window, let you sign in, then do the job

Stop it with the red button in the window, Ctrl+C here, or a file named STOP in the state folder.`

const home = fileURLToPath(new URL('..', import.meta.url))
const state = process.env.COMPANION_STATE_DIR || join(home, 'state')
mkdirSync(state, { recursive: true, mode: 0o700 })
const permissions = openPermissions(state)
const day = time => new Date(time).toLocaleString()

async function run(name) {
  const { folder, jobs } = readJobs(process.env.COMPANION_JOBS || join(home, 'jobs.json'))
  const job = jobs.find(item => item.name === name)
  if (!job) throw new Error(`There is no job "${name ?? ''}". Jobs: ${jobs.map(item => item.name).join(', ')}.`)
  const level = job.kind === 'fill' ? 'prepare' : 'look', { hostname } = new URL(job.start)
  if (!permissions.allows(job.start, level)) throw new Error(`Allow it first: npm start -- allow ${hostname} ${level}`)
  const isStopRequested = () => existsSync(join(state, 'STOP'))
  if (isStopRequested()) throw new Error('There is a STOP file in the state folder. Delete it to continue.')

  const { chromium } = await import('playwright-core')
  const record = openLog(join(state, 'logs'))(job.name)
  const browser = await openBrowser({ chromium, profile: join(state, 'profile'), permissions, record, isStopRequested })
  const terminal = createInterface({ input: process.stdin, output: process.stdout })
  const closed = new Promise((_, reject) => browser.page.context().once('close', () => reject(new StoppedError())))
  closed.catch(() => {})
  const ask = text => Promise.race([terminal.question(text), closed])
  terminal.on('SIGINT', () => void browser.stop())
  process.once('SIGTERM', () => void browser.stop())
  try {
    await browser.handOver(job.start, () => ask('Sign in yourself if the site asks for it. Nothing is recorded yet. Then press Enter here. '))
    browser.takeOver(level)
    if (job.kind === 'download') {
      const { saved, already, failed, more } = await download({ browser, job, folder, record })
      console.log(`Saved ${saved.length} new file(s) in ${folder}. Already there: ${already}.`)
      for (const file of saved) console.log('  ' + file)
      for (const { text, reason } of failed) console.log(`  Not saved: ${text}. ${reason}`)
      if (more) console.log(`  ${more} more link(s) were left out. Use more exact words in "links".`)
      if (!saved.length && !already && !failed.length) console.log('No link on the page contains these words: ' + job.links.join(', '))
    } else {
      await browser.open(job.start)
      const filled = await browser.fill(job.fields)
      console.log(`Filled in: ${filled.join(', ')}. Nothing was sent.`)
      await ask('Press Enter to take over the window. Check the form and submit it yourself. ')
      browser.release()
      await ask('Press Enter when you are finished, to close the window. ')
    }
  } finally {
    terminal.close()
    await browser.stop()
    console.log(`Log and screenshots: ${record.path}`)
  }
}

const [command, ...args] = process.argv.slice(2)
try {
  if (command === 'allow') { const grant = permissions.grant(args[0], args[1], Number(args[2] ?? 1)); console.log(`Allowed: ${grant.level} on ${grant.site} until ${day(grant.until)}.`) }
  else if (command === 'revoke') { permissions.revoke(args[0]); console.log('Revoked.') }
  else if (command === 'sites') console.log(permissions.list().map(item => `${item.site}: ${item.level} until ${day(item.until)}`).join('\n') || 'Nothing is allowed.')
  else if (command === 'jobs') console.log(readJobs(process.env.COMPANION_JOBS || join(home, 'jobs.json')).jobs.map(job => `${job.name}: ${job.kind} at ${new URL(job.start).hostname}`).join('\n'))
  else if (command === 'run') await run(args[0])
  else console.log(HELP)
} catch (error) {
  console.error(error instanceof StoppedError ? 'Stopped.' : error.code === 'ENOENT' ? 'Copy jobs.example.json to jobs.json and edit it first.' : error.message.split('\n')[0])
  process.exitCode = 1
}
