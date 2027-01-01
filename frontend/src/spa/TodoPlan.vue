<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref, shallowRef, watch } from 'vue'
import type { Subtask } from './todo-model'
import { loadDimensions, type Dimension } from './useTodoRanking'
import { useTodoPlan, type Step } from './useTodoPlan'
import { HANDOFFS_CHANGED } from './handoffs'

const props = defineProps<{
  taskId:string; stored:boolean; due:string; subtasks:Subtask[]
  t:(key:string, params?:Record<string,unknown>)=>string; num:(value:number)=>string; dateLabel:(date:string)=>string
  addSteps:(steps:Step[])=>Promise<boolean>
}>()
const emit = defineEmits<{saved:[]; due:[date:string]; decided:[]}>()
const {plan,loadFailed,saveFailed,unsent,busy,load,patch,setInput} = useTodoPlan(props.taskId,()=>emit('saved'))

const MAX_MINUTES = 100000, MAX_DAYS = 3650
const CONSEQUENCES = ['Little happens','Minor trouble','Significant trouble','Serious harm']
const CERTAINTY:Record<string,string> = {official:'Official date',inferred:'Estimated date',user:'Your date'}
const ROUTES:Record<string,string> = {drop:'Consider dropping',app:'In LifeOS',handoff:'Hand off',you:'Only you'}
const dimensions = shallowRef<Dimension[]>([])
const accepting = ref(false), acceptFailed = ref(false)
const draft = ref<{id:string; action:string; minutes:string|number}[]|null>(null)
const section = ref<HTMLElement>()
/** Half-typed numbers, so a save finishing meanwhile cannot replace them. */
const typed = ref<{estimate_minutes?:string; lead_days?:string}>({})
const typing = (field:'estimate_minutes'|'lead_days', event:Event) => { typed.value = {...typed.value,[field]:(event.target as HTMLInputElement).value} }

const proposed = computed(()=>plan.value?.state==='proposed')
const accepted = computed(()=>plan.value?.state==='accepted')
/** After accepting, subtasks decide what is left: ticked and removed ones are behind us. */
const openSteps = computed(()=>{
  const steps = plan.value?.steps ?? []
  if (!accepted.value) return steps
  const open = new Map(props.subtasks.filter(sub=>!sub.done).map(sub=>[sub.id,sub.title]))
  return steps.filter(step=>open.has(step.id)).map(step=>({...step,action:open.get(step.id) || step.action}))
})
const next = computed(()=>openSteps.value[0])
const later = computed(()=>openSteps.value.slice(1))
const minutes = (count:number) => props.t('{count} min',{count:props.num(count)})
// A saved link opens only when it is a web address.
const webLink = (url:string|null) => url && /^https?:\/\//i.test(url) ? url : undefined
function checkedLabel(time:number) {
  return Date.now()-time<86400000 ? props.t('checked today') : props.t('checked {date}',{date:props.dateLabel(new Date(time).toLocaleDateString('en-CA'))})
}
/** Empty means "not known"; anything else becomes a whole number the server accepts. */
function wholeNumber(value:string|number, max:number) {
  const text = String(value).trim(), parsed = Number(text)
  return text==='' || !Number.isFinite(parsed) ? null : Math.min(max,Math.max(0,Math.round(parsed)))
}
function changeNumber(field:'estimate_minutes'|'lead_days', event:Event) {
  const input = event.target as HTMLInputElement
  const value = wholeNumber(input.value,field==='lead_days' ? MAX_DAYS : MAX_MINUTES)
  input.value = value===null ? '' : String(value)
  setInput(field,value)
  typed.value = {...typed.value,[field]:undefined}
}
const selected = (event:Event) => (event.target as HTMLSelectElement).value

// A proposal waits for an answer, so bring it into view when the todo opens.
watch(()=>!!plan.value,async loaded=>{ if (loaded && proposed.value) { await nextTick(); section.value?.scrollIntoView?.({block:'nearest'}) } })
async function keepFocus() { await nextTick(); if (document.activeElement===document.body) section.value?.focus() }
/** Subtasks first, then the plan. Steps keep their ID, so trying again never adds one twice. */
async function accept() {
  if (!plan.value || accepting.value) return
  accepting.value = true; acceptFailed.value = false
  try { acceptFailed.value = !(await props.addSteps(plan.value.steps) && await patch({state:'accepted'})) }
  finally { accepting.value = false }
  if (!acceptFailed.value) emit('decided')
  await keepFocus()
}
async function setState(state:'proposed'|'dismissed') { acceptFailed.value = false; if (await patch({state}) && state==='dismissed') emit('decided'); await keepFocus() }
function edit() {
  draft.value = (plan.value?.steps ?? []).map(step=>({id:step.id,action:step.action,minutes:step.minutes ?? ''}))
  void nextTick(()=>section.value?.querySelector<HTMLInputElement>('.plan-edit input')?.focus())
}
async function saveDraft() {
  if (!draft.value || !plan.value) return
  const before = new Map(plan.value.steps.map(step=>[step.id,step]))
  const steps = draft.value.filter(row=>row.action.trim()).map(row=>({...before.get(row.id),action:row.action.trim(),minutes:wholeNumber(row.minutes,MAX_MINUTES)}))
  if (await patch({steps})) { draft.value = null; await keepFocus() }
}

// The server knows a todo only once it is saved.
watch(()=>props.stored,stored=>{ if(stored && !plan.value) void load() },{immediate:true})
const refresh = () => { if (props.stored && !draft.value && !accepting.value) void load() }
onMounted(async()=>{
  window.addEventListener('focus',refresh)
  // An agent may have proposed something meanwhile.
  window.addEventListener(HANDOFFS_CHANGED,refresh)
  dimensions.value = await loadDimensions().catch(()=>[])
})
onBeforeUnmount(()=>{ window.removeEventListener('focus',refresh); window.removeEventListener(HANDOFFS_CHANGED,refresh) })
</script>

<template>
  <section ref="section" class="detail-block plan" tabindex="-1" aria-labelledby="planHeading">
    <div class="detail-block-head">
      <h3 id="planHeading">{{t('Plan')}}</h3>
      <span v-if="proposed" class="plan-state">{{t('Proposal')}}</span>
    </div>

    <p v-if="loadFailed" class="plan-note" role="status">{{t('Unable to load the plan.')}} <button type="button" class="ghost-btn" @click="load">{{t('Retry')}}</button></p>
    <p v-else-if="!plan" class="plan-note" role="status">{{t('Loading…')}}</p>
    <template v-else>
      <form v-if="draft" class="plan-edit" @submit.prevent="saveDraft">
        <div v-for="(row,index) in draft" :key="row.id" class="plan-edit-row">
          <input v-model="row.action" type="text" maxlength="300" dir="auto" :aria-label="t('Step {number}',{number:num(index+1)})">
          <input v-model="row.minutes" type="number" min="0" :max="MAX_MINUTES" inputmode="numeric" :aria-label="t('Minutes')" :placeholder="t('min')">
          <button type="button" class="icon-btn" :aria-label="t('Remove step')" :title="t('Remove step')" @click="draft.splice(index,1)"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m6 6 12 12M18 6 6 18"/></svg></button>
        </div>
        <div class="plan-actions">
          <button type="submit" class="btn-primary" :disabled="busy">{{t('Save')}}</button>
          <button type="button" class="ghost-btn" @click="draft=null">{{t('Cancel')}}</button>
        </div>
      </form>

      <template v-else-if="proposed || accepted">
        <div v-if="next" class="plan-next">
          <span class="plan-label">{{t('Next step')}}</span>
          <strong dir="auto" data-i18n-skip>{{next.action}}</strong>
          <div v-if="next.minutes || next.route" class="task-meta">
            <span v-if="next.minutes" class="chip">{{minutes(next.minutes)}}</span>
            <span v-if="next.route && ROUTES[next.route]" class="chip">{{t(ROUTES[next.route])}}</span>
          </div>
          <dl v-if="next.payoff || next.watch_out || next.done_when">
            <template v-if="next.payoff"><dt>{{t('Why')}}</dt><dd dir="auto" data-i18n-skip>{{next.payoff}}</dd></template>
            <template v-if="next.watch_out"><dt>{{t('Watch out')}}</dt><dd dir="auto" data-i18n-skip>{{next.watch_out}}</dd></template>
            <template v-if="next.done_when"><dt>{{t('Done when')}}</dt><dd dir="auto" data-i18n-skip>{{next.done_when}}</dd></template>
          </dl>
        </div>
        <p v-else-if="accepted && plan.steps.length" class="plan-note">{{t('Every step is done.')}}</p>

        <details v-if="later.length" class="plan-later">
          <summary>{{later.length===1 ? t('1 later step') : t('{count} later steps',{count:num(later.length)})}}</summary>
          <ol><li v-for="step in later" :key="step.id"><span dir="auto" data-i18n-skip>{{step.action}}</span><span v-if="step.minutes">{{minutes(step.minutes)}}</span></li></ol>
        </details>

        <p v-if="plan.proposed_due && plan.proposed_due!==due" class="plan-due">
          <span>{{t(CERTAINTY[plan.proposed_due_certainty ?? ''] ?? 'Suggested date')}}: <b>{{dateLabel(plan.proposed_due)}}</b>
            <a v-if="webLink(plan.proposed_due_url)" :href="webLink(plan.proposed_due_url)" target="_blank" rel="noopener noreferrer">{{t('Source')}}</a></span>
          <button type="button" class="ghost-btn" @click="emit('due',plan.proposed_due)">{{t('Use this date')}}</button>
        </p>
        <ul v-if="plan.sources.length" class="plan-sources" :aria-label="t('Sources')">
          <li v-for="source in plan.sources" :key="source.id">
            <a :href="webLink(source.url)" target="_blank" rel="noopener noreferrer" dir="auto" data-i18n-skip>{{source.title}}</a>
            <span>{{checkedLabel(source.checked_at)}}</span>
            <p v-if="source.claim" dir="auto" data-i18n-skip>{{source.claim}}</p>
          </li>
        </ul>

        <div v-if="proposed" class="plan-actions">
          <button type="button" class="btn-primary" :disabled="accepting || busy" @click="accept">{{t('Accept plan')}}</button>
          <button v-if="plan.steps.length" type="button" class="ghost-btn" :disabled="accepting || busy" @click="edit">{{t('Edit')}}</button>
          <button type="button" class="ghost-btn" :disabled="accepting || busy" @click="setState('dismissed')">{{t('Dismiss')}}</button>
        </div>
      </template>
      <p v-else-if="plan.state==='dismissed'" class="plan-note">{{t('You dismissed this plan.')}} <button type="button" class="ghost-btn" :disabled="busy" @click="setState('proposed')">{{t('Show it again')}}</button></p>

      <p v-if="acceptFailed" class="plan-note error" role="alert">{{t('The plan was not accepted. Try again; nothing will be added twice.')}}</p>
      <p v-else-if="saveFailed" class="plan-note error" role="alert">{{t('The plan was not saved.')}} <button v-if="unsent" type="button" class="ghost-btn" @click="patch()">{{t('Retry')}}</button></p>

      <details class="plan-later plan-tuning"><summary>{{t('Time and importance')}}</summary>
      <div class="detail-fields plan-inputs">
        <label class="field"><span>{{t('Time needed (min)')}}</span>
          <input id="planEstimate" type="number" min="0" :max="MAX_MINUTES" inputmode="numeric" :value="typed.estimate_minutes ?? plan.estimate_minutes ?? ''" :placeholder="num(30)" @input="typing('estimate_minutes',$event)" @change="changeNumber('estimate_minutes',$event)"></label>
        <label class="field"><span>{{t('Waiting time (days)')}}</span>
          <input id="planLead" type="number" min="0" :max="MAX_DAYS" inputmode="numeric" :value="typed.lead_days ?? plan.lead_days ?? ''" :placeholder="num(0)" @input="typing('lead_days',$event)" @change="changeNumber('lead_days',$event)"></label>
        <label class="field"><span>{{t('If it is not done')}}</span>
          <select id="planConsequence" class="select" :value="plan.consequence ?? ''" @change="setInput('consequence',selected($event)==='' ? null : Number(selected($event)))">
            <option value="">{{t('Not set')}}</option>
            <option v-for="(label,level) in CONSEQUENCES" :key="level" :value="level">{{t(label)}}</option>
          </select></label>
        <label class="field"><span>{{t('Part of life')}}</span>
          <select id="planDimension" class="select" :value="plan.dimension_id ?? ''" @change="setInput('dimension_id',selected($event) || null)">
            <option value="">{{t('Not set')}}</option>
            <option v-for="item in dimensions" :key="item.id" :value="item.id" data-i18n-skip>{{item.name}}</option>
          </select></label>
      </div>
      <p class="plan-note">{{t('These decide the order in Do next. Empty ones use a guess.')}}</p>
      </details>
    </template>
  </section>
</template>
