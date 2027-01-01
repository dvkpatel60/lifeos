import { onBeforeUnmount, ref, shallowRef } from 'vue'
import type { Ranked } from './todo-model'

type Translate = (key:string, params?:Record<string,unknown>) => string
export type Dimension = {id:string; name:string; color:string}
export type Minimums = Record<string,{minimum:number; done:number}>
export type Suggestion = {dimensionId:string; kind:'todo'|'habit'; id:string; title:string}
const TIMEOUT = 8000

/** Growth owns the names and colours of the parts of life. */
export async function loadDimensions():Promise<Dimension[]> {
  // @ts-expect-error The shared Growth module is plain JavaScript.
  return (await import('../../../public_html/assets/growth-model.js')).dimensions
}

/** The server's ranking. It stays null until the first answer and after a failure, when the page uses its own order. */
export function useTodoRanking() {
  const ranked = shallowRef<Ranked[]|null>(null)
  const dimensions = shallowRef<Dimension[]>([])
  const minimums = shallowRef<Minimums>({})
  const suggestion = shallowRef<Suggestion|null>(null)
  const status = ref<'loading'|'ready'|'failed'>('loading')
  let request:AbortController|undefined

  async function refresh() {
    request?.abort()
    const mine = request = new AbortController()
    const timer = setTimeout(()=>mine.abort(),TIMEOUT)
    try {
      const response = await fetch('/todo-plans.php',{headers:{Accept:'application/json'},cache:'no-store',signal:mine.signal})
      const answer = response.ok ? (await response.json())?.data : null, tasks = answer?.tasks
      if (!Array.isArray(tasks)) throw new Error('Ranking unavailable')
      if (!dimensions.value.length && (answer.suggestion || tasks.some(task=>task.dimensionId))) dimensions.value = await loadDimensions()
      if (request!==mine) return
      // PHP sends an empty map as a list.
      minimums.value = Array.isArray(answer.minimums) ? {} : answer.minimums ?? {}
      suggestion.value = answer.suggestion ?? null
      ranked.value = tasks; status.value = 'ready'
    } catch {
      // A newer request replaces this one; only the latest may report a failure.
      if (request===mine) { ranked.value = null; status.value = 'failed' }
    } finally { clearTimeout(timer) }
  }
  onBeforeUnmount(()=>{ const last=request; request=undefined; last?.abort() })
  return {ranked,dimensions,minimums,suggestion,status,refresh}
}

/** Null removes the minimum. */
export async function saveMinimum(dimension:string, minimum:number|null) {
  const csrf = await (window as unknown as {appStorage:{csrfToken():Promise<string>}}).appStorage.csrfToken()
  const response = await fetch('/todo-plans.php',{method:'PATCH',headers:{Accept:'application/json','Content-Type':'application/json','X-CSRF-Token':csrf},body:JSON.stringify({dimension_id:dimension,weekly_minimum:minimum})})
  if (!response.ok) throw new Error('Unable to save the weekly minimum')
}

/** The server's reason in the user's language. */
export function reasonText(row:Ranked, dimensions:Dimension[], t:Translate, num:(value:number)=>string) {
  const {code,values} = row.reason
  const days = (count=0) => count===1 ? t('1 day') : t('{count} days',{count:num(count)})
  const left = num(values.left ?? 0)
  switch (code) {
    case 'blocked': return t('Waiting for: {title}',{title:values.title})
    case 'unblocks': return t('Do this first. It unblocks: {title}',{title:values.title})
    case 'overdue': return t('Overdue by {time}',{time:days(values.days)})
    case 'due_today': return t('Due today')
    case 'due_soon': return values.left===1 ? t('Due tomorrow') : t('Due in {time}',{time:days(values.left)})
    case 'at_risk': return t('At risk: needs {time}, {left} left',{time:days(values.need),left})
    case 'start_now': return t('Start now: needs {time}, {left} left',{time:days(values.need),left})
    case 'window': return values.left ? t('This opportunity ends in {time}',{time:days(values.left)}) : t('This opportunity ends today')
    case 'below_minimum': return t('Below your weekly minimum for {name}',{name:dimensions.find(item=>item.id===values.dimension)?.name ?? ''})
    case 'approaching': return t('Coming up: {time} left',{time:days(values.left)})
    case 'dormant': return t('Can wait: {time} left',{time:days(values.left)})
    default: return t('No due date')
  }
}
