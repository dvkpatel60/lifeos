<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, shallowRef, watch } from 'vue'
import { normalize } from './todo-model'
import { changeHandoff, HANDOFFS_CHANGED, loadWaiting, type Handoff } from './handoffs'

const props = defineProps<{active:boolean}>()
type Revision = string|null
const browser = window as unknown as {
  appStorageReady:Promise<unknown>
  appStorage:{getItem(key:string):string|null; getRevision(key:string):Revision; writeChecked(key:string,value:string,revision:Revision):Promise<Revision>}
  lifeOsI18n:{t(key:string,params?:Record<string,unknown>):string; number(value:number):string}
}
const t = (key:string,params?:Record<string,unknown>) => browser.lifeOsI18n.t(key,params)
const KEY = 'edi_todos_v1', SHOWN = 5, POLL = 60000
const items = shallowRef<Handoff[]>([])
const busy = ref(''), failed = ref('')
const shown = computed(()=>items.value.slice(0,SHOWN))
const label = (item:Handoff) => {
  const agent = item.agent ?? t('An agent')
  if (item.state==='needs_input') return t('{agent} asks',{agent})
  if (item.state==='suggested') return t('{agent} suggests',{agent})
  return item.purpose==='plan' ? t('{agent} finished planning',{agent}) : t('{agent} says it is finished',{agent})
}
const href = (item:Handoff) => '#todo?task='+encodeURIComponent(item.todo_id)

let request = 0, timer:ReturnType<typeof setInterval>|undefined, ready = false
/** The strip is an extra: when it cannot load, the Overview looks as it does without agents. */
async function refresh() {
  if (!ready || !props.active || document.hidden) return
  const mine = ++request
  try { const loaded = await loadWaiting(); if (mine===request) items.value = loaded } catch { /* Try again at the next refresh. */ }
}
async function act(item:Handoff, work:()=>Promise<unknown>) {
  if (busy.value) return
  busy.value = item.todo_id; failed.value = ''
  try { await work(); items.value = items.value.filter(other=>other.todo_id!==item.todo_id) }
  catch { failed.value = item.todo_id }
  finally { busy.value = '' }
}
const answer = (item:Handoff) => act(item,()=>changeHandoff(item.todo_id,{action:'answer',answer:item.suggested_answer!}))
const dismiss = (item:Handoff) => act(item,()=>changeHandoff(item.todo_id,{action:'take_back'}))
/** The todo keeps the suggestion's ID, so adding again after a failure cannot create two. */
const add = (item:Handoff) => act(item,async()=>{
  const raw = browser.appStorage.getItem(KEY), revision = browser.appStorage.getRevision(KEY)
  const data = normalize(raw ? JSON.parse(raw) : null)
  if (!data.tasks.some(task=>task.id===item.todo_id)) {
    const now = Date.now()
    data.tasks.push({id:item.todo_id,title:item.title ?? '',notes:item.why ?? '',due:'',priority:'none',listId:null,done:false,subtasks:[],createdAt:now,updatedAt:now,completedAt:null})
    await browser.appStorage.writeChecked(KEY,JSON.stringify(data),revision)
  }
  await changeHandoff(item.todo_id,{action:'take_back'})
})

watch(()=>props.active,()=>void refresh())
onMounted(async()=>{
  window.addEventListener('focus',refresh)
  window.addEventListener(HANDOFFS_CHANGED,refresh)
  timer = setInterval(refresh,POLL)
  await browser.appStorageReady
  ready = true
  void refresh()
})
onBeforeUnmount(()=>{ request++; window.removeEventListener('focus',refresh); window.removeEventListener(HANDOFFS_CHANGED,refresh); clearInterval(timer) })
</script>

<template>
  <section v-if="items.length" class="waiting" aria-labelledby="waitingTitle">
    <h2 id="waitingTitle">{{t('Waiting on you')}}</h2>
    <ul>
      <li v-for="item in shown" :key="item.todo_id">
        <div class="waiting-text">
          <span class="waiting-kind">{{label(item)}}</span>
          <a v-if="item.state!=='suggested'" :href="href(item)" dir="auto" data-i18n-skip>{{item.title}}</a>
          <strong v-else dir="auto" data-i18n-skip>{{item.title}}</strong>
          <p v-if="item.question||item.state==='suggested'&&item.why" dir="auto" data-i18n-skip>{{item.question||item.why}}</p>
          <p v-if="failed===item.todo_id" class="waiting-error" role="alert">{{t('That was not saved. Try again.')}}</p>
        </div>
        <div class="waiting-actions">
          <template v-if="item.state==='needs_input'">
            <button v-if="item.suggested_answer" type="button" class="main" :disabled="!!busy" @click="answer(item)"><span dir="auto" data-i18n-skip>{{item.suggested_answer}}</span></button>
            <a :href="href(item)">{{t('Other answer')}}</a>
          </template>
          <template v-else-if="item.state==='suggested'">
            <button type="button" class="main" :disabled="!!busy" @click="add(item)">{{t('Add to Todo')}}</button>
            <button type="button" :disabled="!!busy" @click="dismiss(item)">{{t('Dismiss')}}</button>
          </template>
          <a v-else class="main" :href="href(item)">{{t('Review')}}</a>
        </div>
      </li>
    </ul>
    <p v-if="items.length>SHOWN" class="waiting-more">{{t('{count} more after these.',{count:browser.lifeOsI18n.number(items.length-SHOWN)})}}</p>
  </section>
</template>

<style scoped>
.waiting{margin-bottom:16px;padding:20px var(--pad,24px);border:1px solid var(--border);border-radius:18px;background:var(--surface)}
h2{margin:0 0 4px;font-size:16px;font-weight:700;line-height:1.3}
ul{margin:0;padding:0;list-style:none}
li{display:flex;align-items:center;justify-content:space-between;gap:16px;padding:12px 0}
li+li{border-top:1px solid var(--border)}
.waiting-text{min-width:0;overflow-wrap:anywhere}
.waiting-kind{display:block;margin-bottom:2px;color:var(--text-tertiary);font-size:12px}
.waiting-text a,.waiting-text strong{color:var(--text);font-size:14px;font-weight:600;text-decoration:none}
.waiting-text a:hover{text-decoration:underline}
.waiting-text p{display:-webkit-box;margin:4px 0 0;overflow:hidden;color:var(--text-secondary);font-size:13px;line-height:1.5;-webkit-box-orient:vertical;-webkit-line-clamp:3}
.waiting-text .waiting-error{color:var(--danger,#ff8585)}
.waiting-actions{display:flex;flex-shrink:0;flex-wrap:wrap;justify-content:flex-end;gap:8px;max-width:45%}
.waiting-actions :is(button,a){display:inline-flex;align-items:center;min-height:36px;max-width:100%;padding:6px 14px;border:1px solid var(--border);border-radius:10px;background:transparent;color:var(--text);font:600 13px/1.35 inherit;font-family:inherit;text-align:start;text-decoration:none;cursor:pointer;overflow-wrap:anywhere}
.waiting-actions .main{border-color:var(--accent);background:var(--accent-soft)}
.waiting-actions :is(button,a):hover{border-color:var(--accent)}
.waiting :is(button,a):focus-visible{outline:2px solid var(--accent);outline-offset:2px;border-radius:10px}
.waiting-actions button:disabled{opacity:.55;cursor:default}
.waiting-more{margin:4px 0 0;color:var(--text-tertiary);font-size:12px}
@media(max-width:640px){li{flex-direction:column;align-items:stretch;gap:10px}.waiting-actions{max-width:none;justify-content:flex-start}.waiting-actions :is(button,a){min-height:44px}}
</style>
