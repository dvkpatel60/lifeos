import { existsSync, mkdirSync, readFileSync, renameSync, rmSync, writeFileSync } from 'node:fs'
import { join } from 'node:path'

export class BudgetError extends Error {}
export class StoppedError extends Error {}

const HOUR = 3600000
/** How long a todo is left alone after its first, second and later failures. */
const PAUSES = [HOUR, 6 * HOUR, 24 * HOUR]

/**
 * What has to survive a restart: this month's spending and the todos that failed.
 * A damaged file stops the planner, because guessing zero could spend the budget twice.
 */
export function openState({ dir, limit, now = Date.now }) {
  mkdirSync(dir, { recursive: true, mode: 0o700 })
  const file = join(dir, 'planner.json')
  const lock = join(dir, 'planner.lock')
  takeLock(lock)
  let state = { month: '', spent: 0, failures: {} }
  if (existsSync(file)) {
    state = JSON.parse(readFileSync(file, 'utf8'))
    if (typeof state.month !== 'string' || !Number.isFinite(state.spent) || state.spent < 0 || typeof state.failures !== 'object') throw new Error(`Unreadable ${file}`)
  }
  const save = change => {
    state = { ...state, ...change }
    writeFileSync(file + '.tmp', JSON.stringify(state), { mode: 0o600 })
    renameSync(file + '.tmp', file)
  }
  const spent = () => state.month === new Date(now()).toISOString().slice(0, 7) ? state.spent : 0
  const record = value => save({ month: new Date(now()).toISOString().slice(0, 7), spent: Math.max(0, value) })

  return {
    spent,
    canAfford: cost => spent() + cost <= limit,
    /** Books the highest possible cost before a request. settle() replaces it with the real cost; without it, the booking stays. */
    reserve(cost) {
      if (spent() + cost > limit) throw new BudgetError('The monthly limit of the planner is reached.')
      record(spent() + cost)
      return actual => record(spent() - cost + actual)
    },
    stopRequested: () => existsSync(join(dir, 'STOP')),
    isPaused: id => (state.failures[id]?.until ?? 0) > now(),
    failed(id) {
      const count = (state.failures[id]?.count ?? 0) + 1
      save({ failures: { ...state.failures, [id]: { count, until: now() + PAUSES[Math.min(count, PAUSES.length) - 1] } } })
    },
    succeeded(id) {
      if (!state.failures[id]) return
      const { [id]: _, ...failures } = state.failures
      save({ failures })
    },
    close: () => rmSync(lock, { force: true }),
  }
}

/** Two planners would each think the whole budget is theirs. */
function takeLock(lock) {
  try { writeFileSync(lock, String(process.pid), { flag: 'wx', mode: 0o600 }) }
  catch (error) {
    if (error.code !== 'EEXIST') throw error
    const pid = Number(readFileSync(lock, 'utf8'))
    if (pid !== process.pid && isRunning(pid)) throw new Error(`Another planner is running (process ${pid}).`)
    writeFileSync(lock, String(process.pid), { mode: 0o600 })
  }
}
function isRunning(pid) {
  try { process.kill(pid, 0); return true } catch (error) { return error.code === 'EPERM' }
}
