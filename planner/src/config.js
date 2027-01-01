import { existsSync, readFileSync } from 'node:fs'
import { fileURLToPath } from 'node:url'
import { readShopping } from './shopping.js'

export class ConfigError extends Error {}

/** Reads and checks the settings. Everything that protects money or data has to be set on purpose. */
export function readConfig(env = process.env, { needsLifeOs = true } = {}) {
  const text = name => (env[name] ?? '').trim()
  const required = (name, why) => text(name) || fail(`Set ${name}: ${why}`)
  const amount = (name, why) => {
    const value = Number(required(name, why))
    return Number.isFinite(value) && value >= 0 ? value : fail(`${name} must be a number of 0 or more.`)
  }
  const token = needsLifeOs ? required('PLANNER_TOKEN', 'create a limited token in LifeOS, Settings, Agents.') : ''
  if (needsLifeOs && !token.startsWith('lifeos_agent_')) fail('PLANNER_TOKEN must be an agent token from Settings, Agents. The full-access API token is refused.')
  const model = required('PLANNER_MODEL', 'the model that writes the plans.')
  const ai = { baseUrl: aiBase(text('PLANNER_AI_BASE_URL') || 'https://openrouter.ai/api/v1'), key: text('PLANNER_AI_KEY') }
  return {
    enabled: text('PLANNER_ENABLED').toLowerCase() === 'on',
    baseUrl: text('LIFEOS_BASE_URL') || 'http://localhost:8080',
    token,
    ai,
    shopping: shoppingList(text('PLANNER_SHOPPING_FILE') || fileURLToPath(new URL('../shopping.json', import.meta.url)), ai),
    model,
    triageModel: text('PLANNER_TRIAGE_MODEL') || model,
    limit: amount('PLANNER_MONTHLY_LIMIT_USD', 'the most the planner may spend per month, in USD.'),
    prices: { input: amount('PLANNER_PRICE_INPUT', 'USD per million input tokens.'), output: amount('PLANNER_PRICE_OUTPUT', 'USD per million output tokens.') },
    stateDir: text('PLANNER_STATE_DIR') || fileURLToPath(new URL('../state', import.meta.url)),
  }
}

/** Prices are only looked up when the owner made a list of stores. */
function shoppingList(file, ai) {
  if (!existsSync(file)) return null
  if (new URL(ai.baseUrl).hostname !== 'openrouter.ai') fail('Looking up prices needs OpenRouter as PLANNER_AI_BASE_URL. Remove shopping.json to plan without prices.')
  try { return readShopping(JSON.parse(readFileSync(file, 'utf8'))) } catch (error) { fail(`shopping.json: ${error.message}`) }
}

function aiBase(value) {
  let url
  try { url = new URL(value) } catch { fail('PLANNER_AI_BASE_URL must be a web address.') }
  const local = ['localhost', '127.0.0.1', '[::1]'].includes(url.hostname)
  if ((url.protocol !== 'https:' && !(local && url.protocol === 'http:')) || url.username || url.password || url.search || url.hash) fail('PLANNER_AI_BASE_URL must use https, without a password or query.')
  return url.href.replace(/\/+$/, '')
}

function fail(message) { throw new ConfigError(message) }
