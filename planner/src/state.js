import { existsSync, mkdirSync, readFileSync, renameSync, rmSync, writeFileSync } from 'node:fs'
import { join } from 'node:path'

export class BudgetError extends Error {}
export class StoppedError extends Error {}

const HOUR = 3600000
/** How long a todo is left alone after its first, second and later failures. */
const PAUSES = [HOUR, 6 * HOUR, 24 * HOUR]

/** What has to survive a restart: the todos that failed. LifeOS keeps the spending. */
export function openState({ dir, now = Date.now }) {
  mkdirSync(dir, { recursive: true, mode: 0o700 })
  const file = join(dir, 'planner.json')
  const lock = join(dir, 'planner.lock')
  takeLock(lock)
  let state = { failures: {} }
  if (existsSync(file)) {
    const { failures } = JSON.parse(readFileSync(file, 'utf8'))
    if (!failures || typeof failures !== 'object') throw new Error(`The planner cannot read ${file}. Delete it to start again.`)
    state = { failures }
  }
  const save = failures => {
    state = { failures }
    writeFileSync(file + '.tmp', JSON.stringify(state), { mode: 0o600 })
    renameSync(file + '.tmp', file)
  }

  return {
    stopRequested: () => existsSync(join(dir, 'STOP')),
    isPaused: id => (state.failures[id]?.until ?? 0) > now(),
    failed(id) {
      const count = (state.failures[id]?.count ?? 0) + 1
      save({ ...state.failures, [id]: { count, until: now() + PAUSES[Math.min(count, PAUSES.length) - 1] } })
    },
    succeeded(id) {
      if (!state.failures[id]) return
      const { [id]: _, ...failures } = state.failures
      save(failures)
    },
    close: () => rmSync(lock, { force: true }),
  }
}

/** Two planners would retry each other's failures. */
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
