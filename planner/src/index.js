#!/usr/bin/env node
import { setTimeout as wait } from 'node:timers/promises'
import { createClient } from '../../mcp/src/client.js'
import { ConfigError, readConfig } from './config.js'
import { createModel } from './model.js'
import { openState } from './state.js'
import { runOnce } from './worker.js'

const POLL = 30000
const SLOW_POLL = 300000
const log = message => console.log(new Date().toISOString(), message)

async function main() {
  const config = readConfig()
  if (!config.enabled) return log('The planner is off. Set PLANNER_ENABLED=on to use it.')
  const state = openState({ dir: config.stateDir, limit: config.limit })
  const stop = new AbortController()
  for (const name of ['SIGINT', 'SIGTERM']) process.once(name, () => stop.abort())
  const isStopped = () => stop.signal.aborted || state.stopRequested()
  try {
    const client = createClient({ baseUrl: config.baseUrl, token: config.token })
    const ask = createModel({ config, state, isStopped, signal: stop.signal })
    const once = process.argv.includes('--once')
    log(`Planner started. Spent this month: $${state.spent().toFixed(4)} of $${config.limit}.`)
    let last = ''
    while (!stop.signal.aborted) {
      let result
      try { result = await runOnce({ client, ask, state, config, isStopped }) }
      catch (error) { result = `error ${error.code ?? error.name}` }
      if (result !== last || ['planned', 'asked'].includes(result)) log(`${result}; spent $${state.spent().toFixed(4)}`)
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
})
