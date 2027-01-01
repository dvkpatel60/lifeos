import { PermissionError } from './permissions.js'

export class StoppedError extends Error { constructor() { super('Stopped.') } }
const READS = ['GET', 'HEAD', 'OPTIONS']
const SECRET_FIELD = /pass(word|code|phrase)|\bpin\b|card.?(number|no)|cvv|cvc|security code|one.?time|signature|mot de passe|code de sécurité/i

/**
 * A window with its own profile. The network is the limit, not the script:
 *   user    the person is in control, nothing is limited or recorded
 *   look    pages on allowed sites, and nothing that changes data: only GET, HEAD and OPTIONS leave the window
 *   frozen  nothing leaves the window at all, while a form is filled in
 *   stopped nothing works any more
 */
export async function openBrowser({ chromium, profile, permissions, record = () => {}, isStopRequested = () => false, headless = false, launch = {} }) {
  const context = await chromium.launchPersistentContext(profile, { headless, viewport: null, serviceWorkers: 'block', acceptDownloads: false, ...launch })
  const page = context.pages()[0] ?? await context.newPage()
  let mode = 'user', level = 'look', strayed = ''

  const stop = async () => {
    if (mode === 'stopped') return
    mode = 'stopped'
    record('stopped')
    await context.close().catch(() => {})
  }
  const check = async () => {
    if (mode !== 'stopped' && isStopRequested()) await stop()
    if (mode === 'stopped') throw new StoppedError()
    if (strayed) throw new PermissionError(`The page moved to ${strayed}, which you have not allowed.`)
  }

  context.on('close', () => { mode = 'stopped' })
  await context.exposeBinding('lifeosCompanionStop', () => void stop())
  await context.addInitScript(addStopButton)
  await context.route('**/*', async route => {
    const request = route.request()
    // "aborted" keeps the page as it is. Any other reason would replace a half-filled form with an error page.
    if (mode === 'user') return route.continue()
    if (mode !== 'look' || isStopRequested() || !READS.includes(request.method())) return route.abort('aborted')
    if (request.isNavigationRequest() && !request.frame().parentFrame() && !permissions.allows(request.url(), level)) { strayed = hostOf(request.url()); return route.abort('aborted') }
    return route.continue()
  })
  await context.routeWebSocket(/.*/, socket => { if (mode === 'user') socket.connectToServer(); else socket.close() })
  // Redirects do not pass through the route, so the address is checked again when it arrives.
  page.on('framenavigated', frame => { if (mode === 'look' && frame === page.mainFrame() && frame.url() !== 'about:blank' && !permissions.allows(frame.url(), level)) strayed = hostOf(frame.url()) })
  context.on('page', other => { if (mode !== 'user') void other.close().catch(() => {}) })

  async function open(address) {
    await check()
    if (!permissions.allows(address, level)) throw new PermissionError(`Allow "${level}" for ${hostOf(address)} first.`)
    try { await page.goto(address, { waitUntil: 'load', timeout: 45000 }) } catch (error) { await check(); throw error }
    await page.waitForLoadState('networkidle', { timeout: 5000 }).catch(() => {})
    await check()
    await capture('opened')
  }
  async function capture(action) {
    const image = await page.screenshot({ mask: [page.locator('input[type=password]')] }).catch(() => null)
    record(action, { url: page.url(), image })
  }

  return {
    page, stop, check, open, capture,
    /** The person uses the window, for example to sign in. Nothing is recorded meanwhile. */
    async handOver(address, wait) {
      await check()
      if (address) {
        if (!permissions.allows(address, level)) throw new PermissionError(`Allow "${level}" for ${hostOf(address)} first.`)
        await page.goto(address, { waitUntil: 'load', timeout: 45000 }).catch(() => {})
      }
      await wait()
      await check()
    },
    takeOver(wanted = 'look') { if (mode === 'stopped') throw new StoppedError(); level = wanted; strayed = ''; mode = 'look' },
    release() { if (mode !== 'stopped') mode = 'user' },

    /** Links whose text contains one of the words. */
    async links(words) {
      await check()
      const all = await page.locator('a[href]').evaluateAll(items => items.map(item => ({ url: item.href, text: (item.innerText || item.getAttribute('aria-label') || item.title || '').replace(/\s+/g, ' ').trim() })))
      const wanted = words.map(word => word.toLowerCase())
      return all.filter((link, index) => wanted.some(word => link.text.toLowerCase().includes(word)) && all.findIndex(other => other.url === link.url) === index)
    },
    /** Reads one file with the cookies of the window. Every redirect has to stay on an allowed site. */
    async read(address, maxBytes) {
      for (let url = address, hop = 0; hop < 6; hop++) {
        await check()
        if (!permissions.allows(url, 'look')) throw new PermissionError(`The file is on ${hostOf(url)}, which you have not allowed.`)
        const response = await context.request.get(url, { maxRedirects: 0, timeout: 45000 })
        if (response.status() >= 300 && response.status() < 400 && response.headers().location) { url = new URL(response.headers().location, url).href; continue }
        if (!response.ok()) throw new Error(`The site answered with HTTP ${response.status()}.`)
        if (Number(response.headers()['content-length'] ?? 0) > maxBytes) throw new Error('The file is too large.')
        const body = await response.body()
        if (body.length > maxBytes) throw new Error('The file is too large.')
        return body
      }
      throw new Error('Too many redirects.')
    },
    /** Fills in text fields by their label. Nothing is sent: the person checks the form and submits it. */
    async fill(fields) {
      await check()
      if (!permissions.allows(page.url(), 'prepare')) throw new PermissionError(`Allow "prepare" for ${hostOf(page.url())} first.`)
      mode = 'frozen'
      const done = []
      for (const [label, value] of Object.entries(fields)) {
        await check()
        const matches = []
        for (const item of await page.$$('input:not([type=hidden]), select, textarea')) if (await item.evaluate(labelOf) === label.trim().toLowerCase()) matches.push(item)
        if (matches.length !== 1) throw new Error(matches.length ? `"${label}" stands for ${matches.length} fields.` : `There is no field "${label}".`)
        const [field] = matches
        const kind = await field.evaluate(item => ({ tag: item.tagName, type: item.type, hint: `${item.autocomplete} ${item.name} ${item.id}` }))
        if (SECRET_FIELD.test(label + ' ' + kind.hint) || /\bcc-/.test(kind.hint)) throw new PermissionError(`"${label}" looks like a password, card or signature. Fill it in yourself.`)
        if (kind.tag === 'SELECT') await field.selectOption({ label: value }, { timeout: 5000 })
        else if (kind.tag === 'TEXTAREA' || ['text', 'email', 'tel', 'url', 'number', 'date', 'month', 'search'].includes(kind.type)) await field.fill(value, { timeout: 5000 })
        else throw new PermissionError(`"${label}" is not a text field. Fill it in yourself.`)
        done.push(label)
      }
      await check()
      await capture('filled')
      return done
    },
  }
}

/** Runs in the page: the text of the label without the field inside it, because the options of a list would count as text. */
function labelOf(field) {
  const textOf = node => node.nodeType === Node.TEXT_NODE ? node.textContent : ['INPUT', 'SELECT', 'TEXTAREA', 'BUTTON'].includes(node.nodeName) ? '' : [...node.childNodes].map(textOf).join('')
  const own = [...field.labels ?? []].map(textOf).join(' ')
  return (field.getAttribute('aria-label') || own || field.placeholder || '').replace(/[\s*:]+/g, ' ').trim().toLowerCase()
}

const hostOf = address => { try { return new URL(address).hostname || 'another page' } catch { return 'another page' } }

/** Runs in every page. Pressing it can only stop the companion. */
function addStopButton() {
  if (window.top !== window) return
  const add = () => {
    const host = document.createElement('div')
    host.style.cssText = 'all:initial;position:fixed;right:16px;bottom:16px;z-index:2147483647'
    const button = document.createElement('button')
    button.textContent = 'Stop LifeOS companion'
    button.style.cssText = 'padding:12px 18px;border:2px solid #fff;border-radius:999px;background:#b3261e;color:#fff;font:600 14px system-ui,sans-serif;cursor:pointer;box-shadow:0 4px 16px rgba(0,0,0,.35)'
    button.addEventListener('click', event => { if (event.isTrusted) window.lifeosCompanionStop() })
    host.attachShadow({ mode: 'closed' }).append(button)
    document.documentElement.append(host)
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', add); else add()
}
