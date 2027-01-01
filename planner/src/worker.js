import { planTodo } from './plan.js'
import { BudgetError, StoppedError } from './state.js'
import { ModelError, worstCost } from './model.js'

const LEASE_MINUTES = 15
/** Three questions to the model, each with one correction, and room for long notes. */
const JOB_REQUESTS = 6
const JOB_BYTES = 24000
/** LifeOS no longer wants anything from this claim: the user took the todo back, finished or deleted it. */
const GONE = ['claim_lost', 'todo_closed', 'not_found', 'plan_accepted']

/** Plans at most one todo. Returns what happened, for the log: never the content of the todo. */
export async function runOnce({ client, ask, state, config, isStopped, plan = planTodo }) {
  if (isStopped()) return 'off'
  if (!state.canAfford(JOB_REQUESTS * worstCost(config.prices, JOB_BYTES))) return 'limit'
  const { today, todos } = await client.request('GET', '/todo-agent')
  const next = todos.find(({ id, handoff }) => handoff?.state === 'ready' && handoff.purpose === 'plan' && !state.isPaused(id))
  if (!next) return 'idle'

  const path = '/todo-agent/' + encodeURIComponent(next.id)
  const write = (action, body) => client.request('POST', `${path}/${action}`, { body })
  let claim
  try { claim = await write('claim', { lease_minutes: LEASE_MINUTES }) }
  catch (error) {
    if (error.status === 409 || error.status === 404) return 'taken'
    throw error
  }
  const held = { claim_id: claim.claim_id }
  try {
    const { proposal, report } = await plan({ ask, models: { plan: config.model, triage: config.triageModel }, detail: claim, today,
      onProgress: note => write('progress', { ...held, note, lease_minutes: LEASE_MINUTES }) })
    await write('propose', { ...held, plan: proposal })
    await write('finish', { ...held, report })
    state.succeeded(next.id)
    return 'planned'
  } catch (error) {
    if (GONE.includes(error.code)) return 'gone'
    // Being switched off or out of budget says nothing about this todo.
    if (!(error instanceof StoppedError || error instanceof BudgetError)) state.failed(next.id)
    const known = error instanceof StoppedError || error instanceof BudgetError || error instanceof ModelError
    await write('release', { ...held, note: known ? error.message : 'The planner could not finish this.' }).catch(() => {})
    if (!known) throw error
    return 'released'
  }
}
