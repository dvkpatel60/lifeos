import { createHash } from 'node:crypto'
import { existsSync, mkdirSync, readFileSync, readdirSync, rmSync, writeFileSync } from 'node:fs'
import { homedir } from 'node:os'
import { join } from 'node:path'
import { PermissionError } from './permissions.js'
import { StoppedError } from './browser.js'

const MAX_FILES = 24
const MAX_BYTES = 25 * 1024 * 1024
const KEEP_LOGS = 30 * 86400000

export function readJobs(file) {
  const { folder, jobs } = JSON.parse(readFileSync(file, 'utf8'))
  if (typeof folder !== 'string' || !folder.trim() || !Array.isArray(jobs)) throw new Error('jobs.json needs a "folder" and a list of "jobs".')
  for (const job of jobs) {
    const texts = list => Array.isArray(list) && list.length && list.every(item => typeof item === 'string' && item.trim())
    if (!/^[a-z0-9-]{1,40}$/.test(job?.name ?? '') || !URL.canParse(job.start)) throw new Error('Every job needs a "name" (a-z, 0-9, -) and a "start" address.')
    if (job.kind === 'download' ? !texts(job.links) : job.kind !== 'fill' || !texts(Object.values(job.fields ?? {}))) throw new Error(`Job "${job.name}" needs "kind": "download" with "links", or "kind": "fill" with "fields".`)
  }
  return { folder: folder.replace(/^~(?=\/|$)/, homedir()), jobs }
}

/** A log of one run: a line per step, with a screenshot. Addresses are kept without their query, which may hold secrets. */
export function openLog(dir, now = Date.now) {
  for (const name of existsSync(dir) ? readdirSync(dir) : []) {
    const start = /^(\d{13})-[a-z0-9-]+$/.exec(name)
    if (start && Number(start[1]) < now() - KEEP_LOGS) rmSync(join(dir, name), { recursive: true })
  }
  return name => {
    const run = join(dir, `${now()}-${name}`)
    mkdirSync(run, { recursive: true, mode: 0o700 })
    let step = 0
    return Object.assign((action, { url = '', image = null, note = '' } = {}) => {
      const shot = image ? `${String(++step).padStart(3, '0')}-${action}.png` : ''
      if (image) writeFileSync(join(run, shot), image, { mode: 0o600 })
      writeFileSync(join(run, 'log.jsonl'), JSON.stringify({ at: new Date(now()).toISOString(), action, url: url.split(/[?#]/)[0], note, shot }) + '\n', { flag: 'a', mode: 0o600 })
    }, { path: run })
  }
}

/** Saves the PDF files behind matching links into one folder. Files that are already there are not saved twice. */
export async function download({ browser, job, folder, record = () => {} }) {
  mkdirSync(folder, { recursive: true, mode: 0o700 })
  const hash = body => createHash('sha256').update(body).digest('hex')
  const known = new Set(readdirSync(folder).filter(name => name.endsWith('.pdf')).map(name => hash(readFileSync(join(folder, name)))))
  await browser.open(job.start)
  const links = await browser.links(job.links)
  const result = { saved: [], already: 0, failed: [], more: Math.max(0, links.length - MAX_FILES) }
  for (const link of links.slice(0, MAX_FILES)) {
    try {
      const body = await browser.read(link.url, MAX_BYTES)
      if (body.subarray(0, 5).toString('latin1') !== '%PDF-') throw new Error('It is not a PDF file.')
      if (known.has(hash(body))) { result.already++; continue }
      const name = freeName(folder, `${job.name} ${link.text}`)
      writeFileSync(join(folder, name), body, { flag: 'wx', mode: 0o600 })
      known.add(hash(body))
      result.saved.push(name)
      record('saved', { url: link.url, note: name })
    } catch (error) {
      if (error instanceof StoppedError) throw error
      result.failed.push({ text: link.text, reason: error instanceof PermissionError || !/apiRequestContext|\n/.test(error.message) ? error.message : 'The file could not be loaded.' })
      record('failed', { url: link.url, note: link.text })
    }
  }
  return result
}

function freeName(folder, text) {
  const base = text.normalize('NFC').replace(/[^\p{L}\p{N} ._-]+/gu, ' ').replace(/\.pdf$/i, '').replace(/\s+/g, ' ').replace(/^[ .]+|[ .]+$/g, '').slice(0, 100) || 'document'
  for (let number = 1; ; number++) {
    const name = `${base}${number > 1 ? ` (${number})` : ''}.pdf`
    if (!existsSync(join(folder, name))) return name
  }
}
