// Measures whether the brief makes plans better, with made-up todos. Nothing is read from LifeOS.
// It spends money within PLANNER_MONTHLY_LIMIT_USD. Start small: npm run eval -- --limit 5
import { appendFileSync, existsSync, readFileSync } from 'node:fs'
import { join } from 'node:path'
import { readConfig } from '../src/config.js'
import { createModel } from '../src/model.js'
import { BudgetError, openState, StoppedError } from '../src/state.js'
import { compare, CRITERIA, summarize } from './evaluate.js'

const PARALLEL = 4
const option = name => { const at = process.argv.indexOf(name); return at < 0 ? undefined : process.argv[at + 1] }
const config = readConfig(process.env, { needsLifeOs: false })
const tasks = JSON.parse(readFileSync(new URL('tasks.json', import.meta.url), 'utf8'))
const state = openState({ dir: config.stateDir, limit: config.limit })
const stop = new AbortController()
process.once('SIGINT', () => stop.abort())
try {
  const file = join(config.stateDir, 'eval.jsonl')
  const done = existsSync(file) ? readFileSync(file, 'utf8').split('\n').filter(Boolean).map(line => JSON.parse(line)) : []
  const before = state.spent()
  const ask = createModel({ config, state, isStopped: () => stop.signal.aborted || state.stopRequested(), signal: stop.signal })
  const models = { plan: config.model, triage: config.triageModel, judge: process.env.PLANNER_JUDGE_MODEL?.trim() || config.model }
  // Every dimension gets its turn, also in a short run.
  const order = tasks.map((task, index) => ({ task, turn: tasks.slice(0, index).filter(other => other.dimension === task.dimension).length })).sort((a, b) => a.turn - b.turn).map(({ task }) => task)
  const queue = order.slice(0, Number(option('--limit') ?? order.length)).filter(task => !done.some(result => result.title === task.title))
  const worker = async () => {
    for (let task; (task = queue.shift());) {
      try {
        const result = await compare({ ask, models, task, today: new Date().toISOString().slice(0, 10) })
        done.push(result)
        appendFileSync(file, JSON.stringify(result) + '\n', { mode: 0o600 })
        console.log(`${done.length}. ${task.title}`)
      } catch (error) {
        console.log(`${task.title}: ${error.message}`)
        if (error instanceof BudgetError || error instanceof StoppedError) queue.length = 0
      }
    }
  }
  await Promise.all(Array.from({ length: PARALLEL }, worker))
  const { averages, ...counts } = summarize(done)
  console.log(`\nSpent: $${(state.spent() - before).toFixed(4)}. All plans and scores: ${file}`)
  console.table([counts])
  console.table(Object.fromEntries(CRITERIA.map(name => [name, averages[name]])))
} finally { state.close() }
