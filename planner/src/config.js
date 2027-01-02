import { existsSync, readdirSync, readFileSync } from 'node:fs'
import { join } from 'node:path'
import { fileURLToPath } from 'node:url'
import { readShopping } from './shopping.js'

export class ConfigError extends Error {}

/** The AI provider, the model, the monthly limit and the switch are in LifeOS, Settings, AI features. */
export function readConfig(env = process.env) {
  const text = name => (env[name] ?? '').trim()
  const accessDir = text('PLANNER_ACCESS_DIR')
  const token = accessDir ? '' : text('PLANNER_TOKEN') || fail('Set PLANNER_TOKEN: in LifeOS, Settings, Agents, add an agent that can plan with your AI.')
  if (!accessDir && !token.startsWith('lifeos_agent_')) fail('PLANNER_TOKEN must be an agent token from Settings, Agents. The full-access API token is refused.')
  return {
    baseUrl: text('LIFEOS_BASE_URL') || 'http://localhost:8080',
    internalHost: text('LIFEOS_INTERNAL_HOST'),
    accessDir,
    token,
    shopping: shoppingList(text('PLANNER_SHOPPING_FILE') || fileURLToPath(new URL('../shopping.json', import.meta.url))),
    stateDir: text('PLANNER_STATE_DIR') || fileURLToPath(new URL('../state', import.meta.url)),
  }
}

/** LifeOS keeps one token per account in the shared folder, and removes it when planning is switched off. */
export function readTokens({ accessDir, token }) {
  if (!accessDir) return [token]
  return readdirSync(accessDir).filter(name => /^\d+\.token$/.test(name)).sort().flatMap(name => {
    try {
      const value = readFileSync(join(accessDir, name), 'utf8').trim()
      return value.startsWith('lifeos_agent_') ? [value] : []
    } catch { return [] } // Removed just now.
  })
}

/** Prices are only compared when the owner made a list of stores. */
function shoppingList(file) {
  if (!existsSync(file)) return null
  try { return readShopping(JSON.parse(readFileSync(file, 'utf8'))) } catch (error) { fail(`shopping.json: ${error.message}`) }
}

function fail(message) { throw new ConfigError(message) }
