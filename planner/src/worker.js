import { planWithAgent } from './agent.js'
import { planTodo, prepare, QuestionError, triage } from './plan.js'
import { BudgetError, StoppedError } from './state.js'
import { ModelError, ToolsError } from './model.js'

const LEASE_MINUTES = 15
/** LifeOS no longer wants anything from this claim: the user took the todo back, finished or deleted it. */
const GONE = ['claim_lost', 'todo_closed', 'not_found', 'plan_accepted']

/** A plan is still useful when there is no room for another playbook. */
const ignoreFull = error => { if (error.code !== 'too_many_playbooks') throw error }

/** The agent, or the fixed order of work when the model cannot use tools. */
export async function makePlan(options) {
  const { ask, detail, today, playbooks } = options
  // Both start with the same look at the todo, so it is paid for once.
  const first = await triage({ ask, input: prepare(detail, today).input, playbooks })
  try { return await planWithAgent({ ...options, first }) }
  catch (error) {
    if (!(error instanceof ToolsError)) throw error
    return planTodo({ ...options, first })
  }
}

/** Plans at most one todo, when LifeOS says that planning is on and within its limit. Returns what happened, for the log: never the content of the todo. */
export async function runOnce({ client, ask, state, config, isStopped, plan = makePlan }) {
  if (isStopped()) return 'off'
  const planner = await client.request('GET', '/todo-agent/planner')
  if (planner.state !== 'ready') return planner.state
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
  let lastNote
  try {
    const playbooks = { all: await client.request('GET', '/todo-agent/playbooks'), save: body => client.request('POST', '/todo-agent/playbooks', { body }).catch(ignoreFull) }
    const { proposal, report } = await plan({ ask, playbooks, detail: claim, today, shopping: config.shopping ?? planner.shopping ?? null, research: planner.research ? { region: planner.region } : null,
      about: dimension => client.request('POST', '/todo-agent/planner/context', { body: { todo_id: next.id, dimension_id: dimension } }),
      records: planner.records ? kind => client.request('POST', '/todo-agent/planner/records', { body: { kind } }) : null,
      onProgress: async note => {
        if (note === lastNote) return
        lastNote = note
        await write('progress', { ...held, note, lease_minutes: LEASE_MINUTES })
      } })
    await write('propose', { ...held, plan: proposal })
    await write('finish', { ...held, report })
    state.succeeded(next.id)
    return 'planned'
  } catch (error) {
    if (GONE.includes(error.code)) return 'gone'
    if (error instanceof QuestionError) {
      await write('ask', { ...held, question: error.question, suggested_answer: error.suggested })
      return 'asked'
    }
    // Being switched off or out of budget says nothing about this todo.
    if (!(error instanceof StoppedError || error instanceof BudgetError)) state.failed(next.id)
    const known = error instanceof StoppedError || error instanceof BudgetError || error instanceof ModelError
    await write('release', { ...held, note: known ? error.message : 'The planner could not finish this.' }).catch(() => {})
    if (!known) throw error
    return 'released'
  }
}
