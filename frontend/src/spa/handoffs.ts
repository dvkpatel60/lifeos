/** What agents are doing with todos. The server owns these states; nothing here is part of the todo document. */
export type Purpose = 'work'|'plan'
export type Handoff = {
  todo_id:string; state:'suggested'|'ready'|'working'|'needs_input'|'done'; purpose:Purpose; title:string|null; why:string|null
  question:string|null; suggested_answer:string|null; agent:string|null; stalled:boolean; updated_at:number
}
export type Activity = {author:'agent'|'user'; agent_name:string|null; kind:'progress'|'question'|'answer'|'report'|'released'; content:string; created_at:number}
export type HandoffDetail = {handoff:Handoff|null; activity:Activity[]}
type Change = {action:'give'; purpose:Purpose}|{action:'take_back'}|{action:'answer'; answer:string}

export const HANDOFFS_CHANGED = 'lifeos-handoffs-change'
export const announceHandoffs = () => window.dispatchEvent(new Event(HANDOFFS_CHANGED))

const URL_PATH = '/todo-handoffs.php'
const appStorage = () => (window as unknown as {appStorage:{csrfToken():Promise<string>}}).appStorage

async function request<T>(url:string, options:RequestInit={}):Promise<T> {
  const response = await fetch(url,{cache:'no-store',...options,headers:{Accept:'application/json',...options.headers}})
  const body = response.ok ? await response.json() : null
  if (!body || !('data' in body)) throw new Error('Handoffs unavailable')
  return body.data
}
export const loadWaiting = () => request<Handoff[]>(URL_PATH)
export const loadHandoff = (id:string) => request<HandoffDetail>(URL_PATH+'?id='+encodeURIComponent(id))
/** Returns the new state, or null after taking a todo back. */
export async function changeHandoff(id:string, change:Change):Promise<HandoffDetail|null> {
  const result = await request<HandoffDetail|null>(URL_PATH+'?id='+encodeURIComponent(id),{method:'POST',body:JSON.stringify(change),
    headers:{'Content-Type':'application/json','X-CSRF-Token':await appStorage().csrfToken()}})
  announceHandoffs()
  return result
}
