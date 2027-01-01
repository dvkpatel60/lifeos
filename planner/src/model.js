import { StoppedError } from './state.js'

const MAX_TOKENS = 4000
const TIMEOUT = 120000
export class ModelError extends Error {}

/** The highest cost a request can have. Text in any language needs at most about one token per two bytes. */
export const worstCost = (prices, bytes) => (bytes / 2 * prices.input + MAX_TOKENS * prices.output) / 1e6

/**
 * Returns ask(model, system, input, validate): one JSON answer that passed validate, with a single chance to correct it.
 * Every request goes through the stop switch and the budget.
 */
export function createModel({ config, state, isStopped, signal, fetchImpl = fetch }) {
  async function complete(model, messages) {
    if (isStopped()) throw new StoppedError('The planner was switched off.')
    const body = JSON.stringify({ model, messages, max_tokens: MAX_TOKENS, ...(new URL(config.ai.baseUrl).hostname === 'openrouter.ai' && { usage: { include: true } }) })
    const settle = state.reserve(worstCost(config.prices, Buffer.byteLength(body)))
    let response, data
    try {
      response = await fetchImpl(config.ai.baseUrl + '/chat/completions', {
        method: 'POST', redirect: 'error', body, signal: AbortSignal.any([AbortSignal.timeout(TIMEOUT), ...(signal ? [signal] : [])]),
        headers: { 'Content-Type': 'application/json', ...(config.ai.key && { Authorization: 'Bearer ' + config.ai.key }) },
      })
      data = await response.json()
    } catch {
      if (signal?.aborted) throw new StoppedError('The planner was stopped.')
      // The provider may have charged for it, so the booking stays.
      throw new ModelError('The AI provider did not answer.')
    }
    if (!response.ok) {
      settle(0)
      throw new ModelError(`The AI provider refused the request (HTTP ${response.status}).`)
    }
    const { cost, prompt_tokens: input, completion_tokens: output } = data.usage ?? {}
    if (Number.isFinite(cost)) settle(cost)
    else if (Number.isFinite(input) && Number.isFinite(output)) settle((input * config.prices.input + output * config.prices.output) / 1e6)
    return String(data.choices?.[0]?.message?.content ?? '')
  }

  return async function ask(model, system, input, validate) {
    const messages = [{ role: 'system', content: system }, { role: 'user', content: JSON.stringify(input) }]
    const first = await complete(model, messages)
    try { return validate(parse(first)) }
    catch (error) {
      const second = await complete(model, [...messages, { role: 'assistant', content: first.slice(0, 8000) }, { role: 'user', content: `That answer cannot be used: ${error.message} Send the corrected JSON object only.` }])
      try { return validate(parse(second)) } catch { throw new ModelError('The model did not give a usable answer.') }
    }
  }
}

function parse(text) {
  const start = text.indexOf('{'), end = text.lastIndexOf('}')
  try { return JSON.parse(text.slice(start, end + 1)) } catch { throw new Error('It is not a JSON object.') }
}
