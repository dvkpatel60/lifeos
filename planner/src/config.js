import { existsSync, readFileSync } from 'node:fs'
import { fileURLToPath } from 'node:url'
import { readShopping } from './shopping.js'

export class ConfigError extends Error {}

/** The AI provider, the model, the monthly limit and the switch are in LifeOS, Settings, AI features. */
export function readConfig(env = process.env) {
  const text = name => (env[name] ?? '').trim()
  const token = text('PLANNER_TOKEN') || fail('Set PLANNER_TOKEN: in LifeOS, Settings, Agents, add an agent that can plan with your AI.')
  if (!token.startsWith('lifeos_agent_')) fail('PLANNER_TOKEN must be an agent token from Settings, Agents. The full-access API token is refused.')
  return {
    baseUrl: text('LIFEOS_BASE_URL') || 'http://localhost:8080',
    token,
    shopping: shoppingList(text('PLANNER_SHOPPING_FILE') || fileURLToPath(new URL('../shopping.json', import.meta.url))),
    stateDir: text('PLANNER_STATE_DIR') || fileURLToPath(new URL('../state', import.meta.url)),
  }
}

/** Prices are only compared when the owner made a list of stores. */
function shoppingList(file) {
  if (!existsSync(file)) return null
  try { return readShopping(JSON.parse(readFileSync(file, 'utf8'))) } catch (error) { fail(`shopping.json: ${error.message}`) }
}

function fail(message) { throw new ConfigError(message) }
