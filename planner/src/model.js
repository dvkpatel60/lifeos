import { StoppedError } from './state.js'

const MAX_TOKENS = 4000
const TIMEOUT = 120000
export class ModelError extends Error {}

/** The highest cost a request can have. Text in any language needs at most about one token per two bytes. */
export const worstCost = (prices, bytes) => (bytes / 2 * prices.input + MAX_TOKENS * prices.output) / 1e6

const SEARCH_RESULTS = 8
/** OpenRouter: 0.007 USD per Exa search with up to 10 results, and excerpts of about 4,000 characters per result. */
const SEARCH_COST = 0.01
const SEARCH_BYTES = SEARCH_RESULTS * 8000
export const worstSearchCost = prices => worstCost(prices, SEARCH_BYTES) + SEARCH_COST
const isOpenRouter = ai => new URL(ai.baseUrl).hostname === 'openrouter.ai'

/**
 * Returns ask(model, system, input, validate): one JSON answer that passed validate, with a single chance to correct it,
 * and ask.search(model, phrase, domains): excerpts of live pages on those domains.
 * Every request goes through the stop switch and the budget.
 */
export function createModel({ config, state, isStopped, signal, fetchImpl = fetch }) {
  async function request(body, worst) {
    if (isStopped()) throw new StoppedError('The planner was switched off.')
    const settle = state.reserve(worst)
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
    // Without a reported cost, a search keeps its booking: its price is not in the tokens.
    else if (!body.includes('"plugins"') && Number.isFinite(input) && Number.isFinite(output)) settle((input * config.prices.input + output * config.prices.output) / 1e6)
    return data.choices?.[0]?.message ?? {}
  }
  async function complete(model, messages) {
    const body = JSON.stringify({ model, messages, max_tokens: MAX_TOKENS, ...(isOpenRouter(config.ai) && { usage: { include: true } }) })
    return String((await request(body, worstCost(config.prices, Buffer.byteLength(body)))).content ?? '')
  }
  /** The phrase is the whole message, because the search engine receives the message. */
  async function search(model, phrase, domains) {
    const body = JSON.stringify({ model, messages: [{ role: 'user', content: phrase }], max_tokens: 200, usage: { include: true }, plugins: [{ id: 'web', engine: 'exa', max_results: SEARCH_RESULTS, include_domains: domains }] })
    const { annotations } = await request(body, worstSearchCost(config.prices))
    return (Array.isArray(annotations) ? annotations : []).filter(item => item?.type === 'url_citation').map(({ url_citation: page }) => ({ url: String(page?.url ?? ''), title: String(page?.title ?? ''), text: String(page?.content ?? '') }))
  }

  return Object.assign(ask, { search })
  async function ask(model, system, input, validate) {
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
