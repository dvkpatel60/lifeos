#!/usr/bin/env node
import { setTimeout as wait } from 'node:timers/promises'
import { createClient } from '../../mcp/src/client.js'
import { ConfigError, readConfig, readTokens } from './config.js'
import { createModel } from './model.js'
import { openState } from './state.js'
import { runOnce } from './worker.js'

const POLL = 10000
const SLOW_POLL = 300000
/** What the owner can do about a result. */
const HELP = {
  off: 'Planning is off. Turn it on in LifeOS, Settings, AI features.',
  no_provider: 'The planner has no AI provider. Choose one in LifeOS, Settings, AI features.',
  needs_price: 'Enter the prices of the planner\'s model in LifeOS, Settings, AI features.',
  no_price: 'The planner\'s model has no fixed price. Choose another one in LifeOS, Settings, AI features.',
  limit: 'The monthly limit is reached.',
  refused: 'LifeOS refused the access of the planner. Switch planning off and on in LifeOS, Settings, AI features.'
}
/** Longer than any other request to LifeOS, because an AI model answers within it. */
const TIMEOUT = 120000
/** Another todo may be waiting. */
const BUSY = ['planned', 'asked', 'taken', 'gone']
/** Nothing to do, or LifeOS is restarting. */
const QUIET = ['idle', 'off', 'refused', 'error connection_error']
const log = message => console.log(new Date().toISOString(), message)

async function main() {
  const config = readConfig()
  const state = openState({ dir: config.stateDir })
  const stop = new AbortController()
  for (const name of ['SIGINT', 'SIGTERM']) process.once(name, () => stop.abort())
  const isStopped = () => stop.signal.aborted || state.stopRequested()
  try {
    const workers = new Map()
    const workerFor = token => {
      if (!workers.has(token)) {
        const client = createClient({ baseUrl: config.baseUrl, token, timeoutMs: TIMEOUT, internalHost: config.internalHost })
        workers.set(token, { client, ask: createModel({ client, isStopped, signal: stop.signal }) })
      }
      return workers.get(token)
    }
    const attempt = async token => {
      try { return await runOnce({ ...workerFor(token), state, config, isStopped }) }
      catch (error) {
        if (!['unauthorized', 'scope_required'].includes(error.code)) return `error ${error.code ?? error.name}`
        if (config.accessDir) return 'refused'
        throw new ConfigError('LifeOS refused PLANNER_TOKEN. In Settings, Agents, add an agent that can plan with your AI and use its token.')
      }
    }
    const once = process.argv.includes('--once')
    log('Planner started.')
    let last = ''
    while (!stop.signal.aborted) {
      const results = []
      for (const token of readTokens(config)) results.push(await attempt(token))
      if (!results.length) results.push('off')
      const news = results.join(', ')
      if (news !== last || results.some(result => ['planned', 'asked'].includes(result))) log(results.map(result => HELP[result] ?? result).join(', '))
      last = news
      if (once) break
      if (results.some(result => BUSY.includes(result))) continue
      await wait(results.some(result => QUIET.includes(result)) ? POLL : SLOW_POLL, undefined, { signal: stop.signal }).catch(() => {})
    }
  } finally { state.close() }
}

main().catch(error => {
  // Other errors may quote a request; the name is enough to look into it.
  console.error(error instanceof ConfigError || /planner/i.test(error.message) ? error.message : `The planner stopped: ${error.name}`)
  process.exitCode = 1
}).finally(() => process.exit())
