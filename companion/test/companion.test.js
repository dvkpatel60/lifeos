import assert from 'node:assert/strict'
import { existsSync, mkdirSync, mkdtempSync, readFileSync, readdirSync, rmSync, writeFileSync } from 'node:fs'
import { createServer } from 'node:http'
import { tmpdir } from 'node:os'
import { join } from 'node:path'
import { after, before, beforeEach, test } from 'node:test'
import { openBrowser, StoppedError } from '../src/browser.js'
import { download, openLog, readJobs } from '../src/jobs.js'
import { openPermissions, PermissionError } from '../src/permissions.js'

const temp = () => mkdtempSync(join(tmpdir(), 'companion-'))

test('permissions are per site, per level and end by themselves', () => {
  let time = 1e12
  const dir = temp(), sites = openPermissions(dir, () => time)
  sites.grant('Example.com', 'look')
  assert.equal(sites.allows('https://www.example.com/a', 'look'), true)
  for (const [url, level] of [['https://example.com', 'prepare'], ['http://example.com', 'look'], ['https://example.com.evil.test', 'look'], ['https://notexample.com', 'look'], ['https://user:x@example.com', 'look'], ['file:///etc/passwd', 'look'], ['nonsense', 'look']]) assert.equal(sites.allows(url, level), false, url)
  sites.grant('example.com', 'prepare', 2)
  assert.equal(sites.allows('https://example.com', 'look'), true)
  time += 2 * 86400000
  assert.equal(sites.allows('https://example.com', 'look'), false)
  sites.grant('a.test', 'look', 30); sites.revoke('a.test')
  assert.deepEqual(sites.list(), [])
  for (const bad of [['com', 'look'], ['https://a.test', 'look'], ['*.a.test', 'look'], ['a.test', 'act'], ['a.test', 'look', 31], ['a.test', 'look', 0]]) assert.throws(() => sites.grant(...bad), PermissionError, bad.join(' '))
  rmSync(dir, { recursive: true })
})

test('jobs are checked, and old logs are removed without touching other files', () => {
  const dir = temp(), file = join(dir, 'jobs.json')
  assert.equal(readJobs(new URL('../jobs.example.json', import.meta.url)).jobs.length, 3)
  for (const job of [{ name: '../x', kind: 'download', start: 'https://a.test', links: ['x'] }, { name: 'x', kind: 'submit', start: 'https://a.test' }, { name: 'x', kind: 'download', start: 'https://a.test', links: [] }, { name: 'x', kind: 'fill', start: 'a', fields: { a: 'b' } }]) {
    writeFileSync(file, JSON.stringify({ folder: 'x', jobs: [job] }))
    assert.throws(() => readJobs(file), JSON.stringify(job))
  }
  const logs = join(dir, 'logs')
  for (const name of ['1000000000000-old', 'mine']) mkdirSync(join(logs, name), { recursive: true })
  const record = openLog(logs)('run')
  record('opened', { url: 'https://a.test/p?token=secret#x', image: Buffer.from('png') })
  assert.ok(!readFileSync(join(record.path, 'log.jsonl'), 'utf8').includes('secret'))
  assert.deepEqual([existsSync(join(logs, '1000000000000-old')), existsSync(join(logs, 'mine')), readdirSync(record.path).length], [false, true, 2])
  rmSync(dir, { recursive: true })
})

// With a real browser. CI and local runs say where Playwright is; otherwise the installed package is used.
const chromium = await import(process.env.LIFEOS_PLAYWRIGHT_MODULE || 'playwright-core').then(module => module.chromium, () => null)
const options = { skip: !chromium && 'playwright-core is not installed' }
const pdf = text => Buffer.from('%PDF-1.4 ' + text)
const html = body => `<!doctype html><title>Test</title>${body}`
let server, port, hits, dir, sites, browser
const at = (path, host = 'localhost') => `http://${host}:${port}${path}`
const pages = {
  '/login': () => html('<form method="post" action="/session"><button>Sign in</button></form>'),
  '/bills': () => html(`<a href="/files/jan.pdf?key=1">January bill</a><a href="/files/feb.pdf">February bill / 2027</a><a href="/files/copy.pdf">Bill copy</a><a href="/files/page.pdf">Bill online</a>
    <a href="/files/moved.pdf">Bill elsewhere</a><a href="/logout">Sign out</a><script>fetch('/track',{method:'POST'});navigator.sendBeacon('/track','x');fetch('/data')</script>`),
  '/form': () => html(`<form method="get" action="/submitted"><label>Street <input name="street"></label><label>City <select name="city"><option>A</option><option>B</option></select></label>
    <label>Password <input type="password"></label><label>Agree <input type="checkbox"></label><label>Card <input autocomplete="cc-number"></label></form>
    <script>document.querySelector('[name=street]').addEventListener('input',()=>{fetch('/autosave?'+Math.random());document.forms[0].submit()})</script>`),
  '/away': () => html('away'),
}
before(async () => {
  if (!chromium) return
  server = createServer((req, res) => {
    const path = req.url.split('?')[0]
    hits.push(`${req.method} ${path}`)
    if (path === '/session') { res.writeHead(303, { 'Set-Cookie': 'session=ok', Location: '/bills' }); return res.end() }
    if (path === '/redirect') { res.writeHead(302, { Location: at('/away', '127.0.0.1') }); return res.end() }
    if (path === '/files/moved.pdf') { res.writeHead(302, { Location: at('/files/jan.pdf', '127.0.0.1') }); return res.end() }
    if (path.startsWith('/files/')) { if (!req.headers.cookie?.includes('session=ok')) { res.writeHead(403); return res.end() } return res.end(path === '/files/page.pdf' ? html('no') : pdf(path === '/files/copy.pdf' ? '/files/jan.pdf' : path)) }
    res.setHeader('Content-Type', 'text/html'); res.end(pages[path]?.() ?? '')
  })
  await new Promise(resolve => server.listen(0, resolve))
  port = server.address().port
})
beforeEach(() => { hits = [] })
after(() => server?.close())
async function start(level = 'look', settings = {}) {
  dir = temp(); sites = openPermissions(dir); sites.grant('localhost', level)
  browser = await openBrowser({ chromium, profile: join(dir, 'profile'), permissions: sites, headless: true, launch: { args: ['--no-sandbox'], ...(process.env.LIFEOS_CHROMIUM && { executablePath: process.env.LIFEOS_CHROMIUM }) }, ...settings })
  return browser
}
const finish = async () => { await browser.stop(); rmSync(dir, { recursive: true, force: true }) }

test('downloads bills after the user signed in, without changing anything on the site', options, async () => {
  await start()
  try {
    const folder = join(dir, 'bills'), job = { name: 'phone', start: at('/bills'), links: ['bill'] }
    await browser.handOver(at('/login'), async () => { await browser.page.click('button'); await browser.page.waitForURL(/bills/) })
    assert.ok(hits.includes('POST /session'), 'the user can sign in')
    await browser.page.waitForLoadState('networkidle')
    browser.takeOver(); hits = []
    const first = await download({ browser, job, folder })
    assert.deepEqual(first.saved, ['phone January bill.pdf', 'phone February bill 2027.pdf'])
    assert.equal(first.already, 1, 'the same file under another link')
    assert.deepEqual(first.failed.map(item => item.text), ['Bill online', 'Bill elsewhere'])
    assert.match(first.failed[1].reason, /127\.0\.0\.1, which you have not allowed/)
    assert.ok(hits.includes('GET /data') && !hits.some(hit => hit.startsWith('POST')) && !hits.includes('GET /logout'), hits.join())
    assert.deepEqual((await download({ browser, job, folder })).saved, [])
    assert.equal(readdirSync(folder).length, 2)
  } finally { await finish() }
})

test('stays on allowed sites, also after a redirect or when a permission is revoked', options, async () => {
  await start()
  try {
    browser.takeOver()
    await assert.rejects(browser.open(at('/away', '127.0.0.1')), PermissionError)
    await assert.rejects(browser.open(at('/redirect')), /127\.0\.0\.1, which you have not allowed/)
    browser.takeOver()
    await browser.open(at('/bills'))
    sites.revoke('localhost')
    await assert.rejects(browser.open(at('/bills')), PermissionError)
    await assert.rejects(browser.read(at('/files/jan.pdf'), 1e6), PermissionError)
  } finally { await finish() }
})

test('fills in a form while nothing can be sent, and leaves secrets to the user', options, async () => {
  const log = []
  await start('prepare', { record: (action, { image } = {}) => log.push([action, !!image]) })
  try {
    browser.takeOver('prepare')
    await browser.open(at('/form')); hits = []
    assert.deepEqual(await browser.fill({ Street: '1 Test Street', City: 'B' }), ['Street', 'City'])
    await browser.page.waitForTimeout(300)
    assert.deepEqual(hits, [], 'the page tried to save and to submit')
    assert.ok(log.some(([action, image]) => action === 'filled' && image))
  } finally { await finish() }
  await start('prepare')
  try {
    browser.takeOver('prepare')
    await browser.open(at('/form'))
    for (const label of ['Password', 'Card', 'Agree']) await assert.rejects(browser.fill({ [label]: 'x' }), PermissionError, label)
    await assert.rejects(browser.fill({ Nothing: 'x' }), /no field/)
  } finally { await finish() }
  await start('look')
  try { browser.takeOver(); await browser.open(at('/form')); await assert.rejects(browser.fill({ Street: 'x' }), /Allow "prepare"/) } finally { await finish() }
})

test('the stop button and the stop file end everything', options, async () => {
  await start()
  try {
    browser.takeOver(); await browser.open(at('/bills'))
    const { width, height } = await browser.page.evaluate(() => ({ width: innerWidth, height: innerHeight }))
    const closed = new Promise(resolve => browser.page.context().once('close', resolve))
    await browser.page.mouse.click(width - 60, height - 36)
    await closed
    await assert.rejects(browser.open(at('/bills')), StoppedError)
    assert.throws(() => browser.takeOver(), StoppedError)
  } finally { await finish() }
  let requested = false
  await start('look', { isStopRequested: () => requested })
  try { browser.takeOver(); await browser.open(at('/bills')); requested = true; await assert.rejects(browser.read(at('/files/jan.pdf'), 1e6), StoppedError) } finally { await finish() }
})
