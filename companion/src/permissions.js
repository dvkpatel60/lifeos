import { existsSync, readFileSync, renameSync, writeFileSync } from 'node:fs'
import { join } from 'node:path'

const DAY = 86400000
export const MAX_DAYS = 30
/** Each level includes the ones before it. There is no level that submits. */
export const LEVELS = ['look', 'prepare']
export class PermissionError extends Error {}
const LOCAL = ['localhost', '127.0.0.1']

/** What the user allows per site, always with an end date. A site includes its subdomains. */
export function openPermissions(dir, now = Date.now) {
  const file = join(dir, 'permissions.json')
  const read = () => existsSync(file) ? JSON.parse(readFileSync(file, 'utf8')) : {}
  const write = sites => { writeFileSync(file + '.tmp', JSON.stringify(sites, null, 2), { mode: 0o600 }); renameSync(file + '.tmp', file) }
  const active = () => Object.entries(read()).filter(([, grant]) => grant.until > now()).map(([site, grant]) => ({ site, ...grant }))

  return {
    list: active,
    grant(site, level, days = 1) {
      const host = siteName(site)
      if (!LEVELS.includes(level)) throw new PermissionError(`Choose one of: ${LEVELS.join(', ')}.`)
      if (!Number.isInteger(days) || days < 1 || days > MAX_DAYS) throw new PermissionError(`Choose 1 to ${MAX_DAYS} days.`)
      const until = now() + days * DAY
      write({ ...Object.fromEntries(active().map(({ site: name, ...grant }) => [name, grant])), [host]: { level, until } })
      return { site: host, level, until }
    },
    revoke(site) { const { [siteName(site)]: _, ...rest } = read(); write(rest) },
    /** Read from disk every time, so that revoking works during a run. */
    allows(address, level) {
      let url
      try { url = new URL(address) } catch { return false }
      if (url.username || url.password || (url.protocol !== 'https:' && !(url.protocol === 'http:' && LOCAL.includes(url.hostname)))) return false
      return active().some(grant => (url.hostname === grant.site || url.hostname.endsWith('.' + grant.site)) && LEVELS.indexOf(grant.level) >= LEVELS.indexOf(level))
    },
  }
}

function siteName(value) {
  const host = String(value).trim().toLowerCase()
  if (!LOCAL.includes(host) && !/^([a-z0-9]([a-z0-9-]*[a-z0-9])?\.)+[a-z][a-z0-9-]*[a-z0-9]$/.test(host)) throw new PermissionError('Give a site such as example.com, without https:// or a path.')
  return host
}
