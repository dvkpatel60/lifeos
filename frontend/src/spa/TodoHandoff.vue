<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref, shallowRef, watch } from 'vue'
import type { Task } from './todo-model'
import { featureOn, loadAi } from './workspace-ai'
import { requestAbout } from './about-you'
import { announceHandoffs, changeHandoff, HANDOFFS_CHANGED, loadHandoff, type Activity, type HandoffDetail, type Purpose } from './handoffs'

const props = defineProps<{
  task:Task; stored:boolean; locale:string
  t:(key:string, params?:Record<string,unknown>)=>string; num:(value:number)=>string; dateLabel:(date:string)=>string
}>()
const emit = defineEmits<{complete:[]; copied:[]}>()

const POLL = 8000
const LOG:Record<Activity['kind'],string> = {progress:'Progress',question:'Question',answer:'Your answer',report:'Report',released:'Stopped'}
const detail = shallowRef<HandoffDetail|null>(null)
const loadFailed = ref(false), failed = ref(false), busy = ref(false), copyFailed = ref(false)
const answer = ref(''), sendingBack = ref(false)
const section = ref<HTMLElement>()
let writes = 0, timer:ReturnType<typeof setInterval>|undefined

const handoff = computed(()=>detail.value?.handoff ?? null)
const state = computed(()=>handoff.value?.state)
const activity = computed(()=>detail.value?.activity ?? [])
const report = computed(()=>activity.value.filter(item=>item.kind==='report').at(-1)?.content)
/** With the planner switched on, a plan is one click away; otherwise it is one of the ways to get help. */
const canPlan = computed(()=>featureOn('planner'))
const planning = computed(()=>handoff.value?.purpose==='plan')
const agent = computed(()=>handoff.value?.agent ?? props.t('An agent'))
const status = computed(()=>{
  if (state.value==='ready') return props.t(planning.value ? canPlan.value ? 'The planner will start on it shortly.' : 'Waiting for an agent to plan it.' : 'Waiting for an agent to start.')
  if (state.value!=='working') return ''
  return props.t(handoff.value?.stalled ? '{agent} went quiet. Another agent can take over.' : '{agent} is working on it.',{agent:agent.value})
})
const when = (time:number) => new Date(time).toLocaleString(props.locale,{month:'short',day:'numeric',hour:'numeric',minute:'2-digit'})

async function load() {
  const before = writes, last = state.value
  loadFailed.value = false
  try {
    const loaded = await loadHandoff(props.task.id)
    // A change made meanwhile is newer than this answer.
    if (before!==writes) return
    const first = !detail.value
    detail.value = loaded
    if (!first && loaded.handoff?.state!==last) announceHandoffs()
  } catch { if (!detail.value) loadFailed.value = true }
}
// A question or a result waits for an answer, so bring it into view when the todo opens.
watch(()=>!!detail.value,async loaded=>{ if (loaded && (state.value==='needs_input' || state.value==='done' && !planning.value)) { await nextTick(); section.value?.scrollIntoView?.({block:'nearest'}) } })
async function keepFocus() { await nextTick(); if (document.activeElement===document.body) section.value?.focus() }
async function change(action:Parameters<typeof changeHandoff>[1]):Promise<boolean> {
  if (busy.value) return false
  busy.value = true; failed.value = false; writes++
  try {
    const result = await changeHandoff(props.task.id,action)
    detail.value = result ?? {handoff:null,activity:activity.value}
    sendingBack.value = false
    return true
  } catch { failed.value = true; return false }
  finally { writes++; busy.value = false; await keepFocus() }
}
const give = (purpose:Purpose) => change({action:'give',purpose})
const takeBack = () => change({action:'take_back'})
async function reply(text:string) { if (text.trim() && await change({action:'answer',answer:text.trim()})) answer.value = '' }

/** What the user answered to the planner, to offer it for later plans. */
const learned = computed(()=>{
  const at = activity.value.map(item=>item.kind).lastIndexOf('question'), next = activity.value[at+1]
  return planning.value && at>=0 && next?.kind==='answer' ? `${activity.value[at].content} ${next.content}` : ''
})
const remembered = ref(false)
async function remember() {
  if (busy.value) return
  busy.value = true; failed.value = false
  try { await requestAbout({action:'remember',todo_id:props.task.id,text:learned.value}); remembered.value = true }
  catch { failed.value = true }
  finally { busy.value = false; await keepFocus() }
}

/** Everything an assistant without a connection needs, as text to paste. */
function brief() {
  const {title,due,notes,subtasks} = props.task, t = props.t
  const open = subtasks.filter(sub=>!sub.done).map(sub=>'- '+sub.title)
  const answers = activity.value.filter(item=>item.kind==='answer').map(item=>'- '+item.content)
  return [t('Help me finish this task: {title}',{title}),due && t('Due date')+': '+due,notes.trim() && t('Description')+':\n'+notes.trim(),
    open.length && t('Subtasks')+':\n'+open.join('\n'),answers.length && t('What I already answered')+':\n'+answers.join('\n'),
    t('Tell me what you did, what is left for me, and the source for any date or price. Ask me at most one question at a time.'),
  ].filter(Boolean).join('\n\n')
}
async function copyBrief() {
  copyFailed.value = false
  try { await navigator.clipboard.writeText(brief()); emit('copied') } catch { copyFailed.value = true }
}

/** Accepting or dismissing a finished plan is the answer to it, so nothing keeps waiting. */
function planDecided() { if (state.value==='done' && planning.value) void takeBack() }
defineExpose({planDecided})

// The server knows a todo only once it is saved.
watch(()=>props.stored,stored=>{ if (stored && !detail.value) void load() },{immediate:true})
const refresh = () => { if (props.stored && !busy.value && !document.hidden) void load() }
onMounted(()=>{
  void loadAi()
  window.addEventListener('focus',refresh)
  window.addEventListener(HANDOFFS_CHANGED,refresh)
  timer = setInterval(()=>{ if (state.value==='ready' || state.value==='working') refresh() },POLL)
})
onBeforeUnmount(()=>{ window.removeEventListener('focus',refresh); window.removeEventListener(HANDOFFS_CHANGED,refresh); clearInterval(timer) })
</script>

<template>
  <section ref="section" class="detail-block plan handoff" tabindex="-1" aria-labelledby="handoffHeading">
    <div class="detail-block-head">
      <h3 id="handoffHeading">{{t('Agent')}}</h3>
      <button v-if="!task.done&&handoff" type="button" class="ghost-btn" @click="copyBrief">{{t('Copy brief')}}</button>
    </div>
    <p v-if="copyFailed" class="plan-note error" role="alert">{{t('Your browser did not allow copying.')}}</p>

    <p v-if="loadFailed" class="plan-note" role="status">{{t('Unable to load the handoff.')}} <button type="button" class="ghost-btn" @click="load">{{t('Retry')}}</button></p>
    <p v-else-if="!detail" class="plan-note" role="status">{{t('Loading…')}}</p>
    <template v-else-if="!task.done">
      <button v-if="!handoff&&canPlan" type="button" class="ghost-btn plan-ask" :disabled="busy" @click="give('plan')">{{t('Plan it')}}</button>
      <details v-if="!handoff" class="plan-later"><summary>{{t(canPlan ? 'Other help' : 'Get help with this')}}</summary>
        <div class="plan-actions">
          <button type="button" class="ghost-btn" :disabled="busy" @click="give('work')">{{t('Hand off')}}</button>
          <button v-if="!canPlan" type="button" class="ghost-btn" :disabled="busy" @click="give('plan')">{{t('Ask for a plan')}}</button>
          <button type="button" class="ghost-btn" @click="copyBrief">{{t('Copy brief')}}</button>
        </div>
        <p class="plan-note">{{t('An agent sees this task, its notes and its plan. Only you can complete it.')}}</p>
      </details>

      <div v-else-if="state==='needs_input'" class="plan-next question">
        <span class="plan-label">{{t('{agent} asks',{agent})}}</span>
        <strong dir="auto" data-i18n-skip>{{handoff.question}}</strong>
        <button v-if="handoff.suggested_answer" type="button" class="btn-primary suggested" :disabled="busy" @click="reply(handoff.suggested_answer)"><span dir="auto" data-i18n-skip>{{handoff.suggested_answer}}</span></button>
        <form class="handoff-reply" @submit.prevent="reply(answer)">
          <label class="sr-only" for="handoffAnswer">{{t('Your answer')}}</label>
          <input id="handoffAnswer" v-model="answer" type="text" maxlength="2000" dir="auto" autocomplete="off" :placeholder="t('Or write your own answer')">
          <button type="submit" class="ghost-btn" :disabled="busy||!answer.trim()">{{t('Answer')}}</button>
        </form>
      </div>

      <div v-else-if="state==='done'" class="plan-next finished">
        <span class="plan-label">{{t(planning ? '{agent} finished planning' : '{agent} says it is finished',{agent})}}</span>
        <p v-if="report" class="handoff-report" dir="auto" data-i18n-skip>{{report}}</p>
        <p v-if="learned" class="plan-note learned" role="status"><template v-if="remembered">{{t('Saved under About you.')}}</template><button v-else type="button" class="ghost-btn" :disabled="busy" @click="remember">{{t('Remember my answer for other plans')}}</button></p>
        <form v-if="sendingBack" class="handoff-reply" @submit.prevent="reply(answer)">
          <label class="sr-only" for="handoffAnswer">{{t('What should change?')}}</label>
          <input id="handoffAnswer" v-model="answer" type="text" maxlength="2000" dir="auto" autocomplete="off" :placeholder="t('What should change?')">
          <button type="submit" class="ghost-btn" :disabled="busy||!answer.trim()">{{t('Send')}}</button>
        </form>
        <div class="plan-actions">
          <button v-if="!planning" type="button" class="btn-primary" :disabled="busy" @click="emit('complete')">{{t('Approve and complete')}}</button>
          <button v-if="!sendingBack" type="button" class="ghost-btn" :disabled="busy" @click="sendingBack=true">{{t('Send back')}}</button>
          <button type="button" class="ghost-btn" :disabled="busy" @click="takeBack">{{t(planning ? 'Close' : 'Keep it open')}}</button>
        </div>
      </div>

      <div v-else class="handoff-status">
        <p class="plan-note" role="status">{{status}} <a v-if="state==='ready'&&!(planning&&canPlan)" href="#settings">{{t('Connected agents')}}</a></p>
        <button type="button" class="ghost-btn" :disabled="busy" @click="takeBack">{{t('Take back')}}</button>
      </div>
      <p v-if="failed" class="plan-note error" role="alert">{{t('That was not saved. Try again.')}}</p>
    </template>

    <details v-if="activity.length" class="plan-later">
      <summary>{{t('Activity ({count})',{count:num(activity.length)})}}</summary>
      <ol class="handoff-log">
        <li v-for="(item,index) in activity" :key="index">
          <span class="handoff-entry"><b>{{t(LOG[item.kind])}}</b><time :datetime="new Date(item.created_at).toISOString()">{{when(item.created_at)}}</time><bdi v-if="item.agent_name" data-i18n-skip>{{item.agent_name}}</bdi></span>
          <p dir="auto" data-i18n-skip>{{item.content}}</p>
        </li>
      </ol>
    </details>
  </section>
</template>
