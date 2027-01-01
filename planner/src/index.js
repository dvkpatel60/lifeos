#!/usr/bin/env node
import { setTimeout as wait } from 'node:timers/promises'
import { createClient } from '../../mcp/src/client.js'
import { ConfigError, readConfig } from './config.js'
import { createModel } from './model.js'
import { openState } from './state.js'
import { runOnce } from './worker.js'

const POLL = 30000
const SLOW_POLL = 300000
/** What the owner can do about a result. */
const HELP = {
  off: 'Planning is off. Turn it on in LifeOS, Settings, AI features.',
  no_provider: 'The planner has no AI provider. Choose one in LifeOS, Settings, AI features.',
  needs_price: 'Enter the prices of the planner\'s model in LifeOS, Settings, AI features.',
  no_price: 'The planner\'s model has no fixed price. Choose another one in LifeOS, Settings, AI features.',
  limit: 'The monthly limit is reached.'
}
/** Longer than any other request to LifeOS, because an AI model answers within it. */
const TIMEOUT = 120000
const log = message => console.log(new Date().toISOString(), message)

async function main() {
  const config = readConfig()
  const state = openState({ dir: config.stateDir })
  const stop = new AbortController()
  for (const name of ['SIGINT', 'SIGTERM']) process.once(name, () => stop.abort())
  const isStopped = () => stop.signal.aborted || state.stopRequested()
  try {
    const client = createClient({ baseUrl: config.baseUrl, token: config.token, timeoutMs: TIMEOUT })
    const ask = createModel({ client, isStopped, signal: stop.signal })
    const once = process.argv.includes('--once')
    log('Planner started.')
    let last = ''
    while (!stop.signal.aborted) {
      let result
      try { result = await runOnce({ client, ask, state, config, isStopped }) }
      catch (error) {
        if (['unauthorized', 'scope_required'].includes(error.code)) throw new ConfigError('LifeOS refused PLANNER_TOKEN. In Settings, Agents, add an agent that can plan with your AI and use its token.')
        result = `error ${error.code ?? error.name}`
      }
      if (result !== last || ['planned', 'asked'].includes(result)) log(HELP[result] ?? result)
      last = result
      if (once) break
      if (!['planned', 'asked', 'taken', 'gone'].includes(result)) await wait(['idle', 'off'].includes(result) ? POLL : SLOW_POLL, undefined, { signal: stop.signal }).catch(() => {})
    }
  } finally { state.close() }
}

main().catch(error => {
  // Other errors may quote a request; the name is enough to look into it.
  console.error(error instanceof ConfigError || /planner/i.test(error.message) ? error.message : `The planner stopped: ${error.name}`)
  process.exitCode = 1
}).finally(() => process.exit())
