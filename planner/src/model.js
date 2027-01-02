import { BudgetError, StoppedError } from './state.js'

export class ModelError extends Error {}
/** The chosen model answers, but cannot use tools. */
export class ToolsError extends Error {}

/** What LifeOS answers when the owner has to do something first. It says nothing about the todo. */
const STOPPED = ['ai_off', 'planner_unavailable', 'ai_secret_unreadable', 'ai_price_missing']

/**
 * Returns ask(system, input, validate): one JSON answer that passed validate, with a single chance to correct it,
 * and ask.search(phrase, domains): excerpts of live pages, only from those domains when given, and ask.step(system, messages, tools).
 * LifeOS makes the requests with the saved provider and keeps the monthly limit; the key never comes here.
 */
export function createModel({ client, isStopped, signal }) {
  const aborted = new Promise((_, reject) => signal?.addEventListener('abort', () => reject(new StoppedError('The planner was stopped.')), { once: true }))
  aborted.catch(() => {})
  async function request(action, body) {
    if (isStopped()) throw new StoppedError('The planner was switched off.')
    try { return await Promise.race([client.request('POST', '/todo-agent/planner/' + action, { body }), aborted]) }
    catch (error) {
      if (error instanceof StoppedError) throw error
      if (STOPPED.includes(error.code)) throw new StoppedError(error.message)
      if (error.code === 'ai_limit') throw new BudgetError(error.message)
      if (['ai_failed', 'ai_price_unknown'].includes(error.code)) throw new ModelError(error.message)
      if (error.code === 'tools_unsupported') throw new ToolsError(error.message)
      if (error.code === 'timeout') throw new ModelError('The AI provider did not answer.')
      throw error
    }
  }
  const complete = async (system, prompt) => String((await request('ask', { system, prompt })).text ?? '')
  const search = async (phrase, domains = []) => (await request('search', { phrase, domains })).pages

  /** One step of work with tools: { calls, raw, tokens }. */
  const step = (system, messages, tools) => request('step', { system, messages, tools })

  return Object.assign(ask, { search, step })
  async function ask(system, input, validate) {
    const prompt = JSON.stringify(input)
    const first = await complete(system, prompt)
    try { return validate(parse(first)) }
    catch (error) {
      const second = await complete(system, `${prompt}\n\nYour previous answer:\n${first.slice(0, 8000)}\n\nThat answer cannot be used: ${error.message} Send the corrected JSON object only.`)
      try { return validate(parse(second)) } catch { throw new ModelError('The model did not give a usable answer.') }
    }
  }
}

function parse(text) {
  const start = text.indexOf('{'), end = text.lastIndexOf('}')
  try { return JSON.parse(text.slice(start, end + 1)) } catch { throw new Error('It is not a JSON object.') }
}
