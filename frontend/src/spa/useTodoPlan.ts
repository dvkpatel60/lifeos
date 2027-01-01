import { onBeforeUnmount, ref, shallowRef } from 'vue'

export type Step = {id:string; action:string; minutes:number|null; payoff:string; watch_out:string; done_when:string; route:string|null}
export type Source = {id:string; url:string; title:string; claim:string; checked_at:number}
export type Inputs = {estimate_minutes:number|null; lead_days:number|null; consequence:number|null; dimension_id:string|null}
export type Plan = Inputs & {
  state:'none'|'proposed'|'accepted'|'dismissed'; steps:Step[]; sources:Source[]
  proposed_due:string|null; proposed_due_url:string|null; proposed_due_certainty:string|null
}
type Changes = Partial<Inputs> & {state?:Plan['state']; steps?:Partial<Step>[]}

const appStorage = () => (window as unknown as {appStorage:{csrfToken():Promise<string>}}).appStorage

/** One todo's plan. It is stored apart from the todo document, so saving it never conflicts with typing. */
export function useTodoPlan(id:string, saved:()=>void) {
  const plan = shallowRef<Plan|null>(null)
  const loadFailed = ref(false), saveFailed = ref(false), busy = ref(false)
  /** True while changed inputs wait for another try. */
  const unsent = ref(false)
  let pending:Partial<Inputs> = {}, writes = 0, disposed = false
  let queue:Promise<unknown> = Promise.resolve()
  const url = '/todo-plans.php?id='+encodeURIComponent(id)

  async function request(options:RequestInit):Promise<Plan> {
    const response = await fetch(url,{cache:'no-store',...options})
    const data = response.ok ? (await response.json())?.data : null
    if (!data?.state) throw new Error('Plan unavailable')
    return data
  }
  async function load() {
    const before = writes
    loadFailed.value = false
    try {
      const loaded = await request({headers:{Accept:'application/json'}})
      // A change made meanwhile is newer than this answer.
      if (before===writes) plan.value = {...loaded,...pending}
    } catch { if (!plan.value) loadFailed.value = true }
  }
  /** One request at a time, together with every input that is still waiting. */
  function patch(changes:Changes={}):Promise<boolean> {
    const run = async () => {
      const inputs = pending, body = {...inputs,...changes}
      if (!Object.keys(body).length) return true
      pending = {}; writes++; busy.value = true; saveFailed.value = false
      try {
        const result = await request({method:'PATCH',body:JSON.stringify(body),
          headers:{'Content-Type':'application/json','X-CSRF-Token':await appStorage().csrfToken()}})
        plan.value = {...result,...pending}
        if (!disposed) saved()
        return true
      } catch {
        // Inputs stay on screen and can be sent again; a state or step change has to be chosen again.
        pending = {...inputs,...pending}; saveFailed.value = true
        return false
      } finally { writes++; busy.value = false; unsent.value = Object.keys(pending).length>0 }
    }
    const result = queue.then(run)
    queue = result
    return result
  }
  function setInput<K extends keyof Inputs>(field:K, value:Inputs[K]) {
    if (!plan.value || plan.value[field]===value) return
    plan.value = {...plan.value,[field]:value}
    pending = {...pending,[field]:value}
    void patch()
  }
  onBeforeUnmount(()=>{ disposed=true })
  return {plan,loadFailed,saveFailed,unsent,busy,load,patch,setInput}
}
