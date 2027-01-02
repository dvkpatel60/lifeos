// Measures whether the brief makes plans better, with made-up todos. Your own todos are not read.
// With --about, it measures whether knowing the user's situation does, with the made-up people in about.json.
// With --agent, it measures whether an agent that chooses its own steps beats the fixed order of work. Both may search the web.
// It uses the AI provider and the monthly limit in LifeOS, Settings, AI features. Start small: npm run eval -- --limit 5
import { appendFileSync, existsSync, readFileSync } from 'node:fs'
import { join } from 'node:path'
import { createClient } from '../../mcp/src/client.js'
import { readConfig } from '../src/config.js'
import { createModel } from '../src/model.js'
import { BudgetError, openState, StoppedError } from '../src/state.js'
import { compare, CRITERIA, summarize } from './evaluate.js'

const PARALLEL = 4
const option = name => { const at = process.argv.indexOf(name); return at < 0 ? undefined : process.argv[at + 1] }
const config = readConfig()
const agent = process.argv.includes('--agent')
const people = agent || process.argv.includes('--about') ? JSON.parse(readFileSync(new URL('about.json', import.meta.url), 'utf8')) : null
const tasks = JSON.parse(readFileSync(new URL('tasks.json', import.meta.url), 'utf8'))
const state = openState({ dir: config.stateDir })
const stop = new AbortController()
process.once('SIGINT', () => stop.abort())
try {
  const client = createClient({ baseUrl: config.baseUrl, token: config.token, timeoutMs: 120000 })
  const planner = () => client.request('GET', '/todo-agent/planner')
  const { state: ready, spent: before, research: canSearch, region } = await planner()
  if (ready !== 'ready') throw new Error(`The planner is not ready (${ready}). See LifeOS, Settings, AI features.`)
  const file = join(config.stateDir, agent ? 'eval-agent.jsonl' : people ? 'eval-about.jsonl' : 'eval.jsonl')
  const done = existsSync(file) ? readFileSync(file, 'utf8').split('\n').filter(Boolean).map(line => JSON.parse(line)) : []
  const ask = createModel({ client, isStopped: () => stop.signal.aborted || state.stopRequested(), signal: stop.signal })
  // Every dimension gets its turn, also in a short run.
  const order = tasks.map((task, index) => ({ task, turn: tasks.slice(0, index).filter(other => other.dimension === task.dimension).length })).sort((a, b) => a.turn - b.turn).map(({ task }) => task)
  const queue = order.slice(0, Number(option('--limit') ?? order.length)).filter(task => !done.some(result => result.title === task.title))
  const worker = async () => {
    for (let task; (task = queue.shift());) {
      try {
        const result = await compare({ ask, task, today: new Date().toISOString().slice(0, 10), about: people?.[task.dimension], agent, research: agent && canSearch ? { region } : null })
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
  console.log(`\nSpent: $${((await planner()).spent - before).toFixed(4)}. All plans and scores: ${file}`)
  console.table([counts])
  console.table(Object.fromEntries(CRITERIA.map(name => [name, averages[name]])))
} finally { state.close() }
