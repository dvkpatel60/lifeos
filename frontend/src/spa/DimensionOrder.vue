<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref, shallowRef } from 'vue'
import GrowthIcon from './GrowthIcon.vue'
import { loadDimensions, type Dimension } from './useTodoRanking'

type Item = {id:string; title:string}
type View = {order:string[]; pairs:[Item,Item][]}
type Preview = {before:Item[]; after:Item[]}
type Result = {agreed:number; total:number; order:string[]|null; better:number|null}

const props = defineProps<{t:(key:string,params?:Record<string,string>)=>string; number:(value:number)=>string}>()
const dimensions = shallowRef<Dimension[]>([])
const saved = ref<string[]>([]), draft = ref<string[]>([])
const pairs = shallowRef<View['pairs']>([])
const preview = shallowRef<Preview|null>(null)
const loaded = ref(false), busy = ref(false), error = ref(''), message = ref('')
const dragged = ref(-1)
const question = ref(-1), choices = shallowRef<{first:string;second:string}[]>([]), result = shallowRef<Result|null>(null)
const list = ref<HTMLOListElement>()
const lifetime = new AbortController()
onBeforeUnmount(()=>lifetime.abort())
let previews = 0

const rows = computed(()=>draft.value.flatMap(id=>dimensions.value.find(item=>item.id===id) ?? []))
const names = (order:string[]) => order.map(id=>dimensions.value.find(item=>item.id===id)?.name ?? id).join(', ')
const changed = computed(()=>draft.value.join()!==(saved.value.length ? saved.value : dimensions.value.map(item=>item.id)).join())
const same = computed(()=>!!preview.value && preview.value.before.map(item=>item.id).join()===preview.value.after.map(item=>item.id).join())
const pair = computed(()=>pairs.value[question.value])

async function request<T>(body?:object):Promise<T> {
  const headers:Record<string,string> = {Accept:'application/json'}
  if (body) Object.assign(headers,{'Content-Type':'application/json','X-CSRF-Token':await (window as unknown as {appStorage:{csrfToken():Promise<string>}}).appStorage.csrfToken()})
  const response = await fetch('/dimension-order.php',{cache:'no-store',signal:lifetime.signal,headers,...(body && {method:'POST',body:JSON.stringify(body)})})
  const data = response.ok ? (await response.json())?.data : null
  if (!data) throw new Error('Order unavailable')
  return data
}
function show(view:View) {
  saved.value = view.order; pairs.value = view.pairs
  draft.value = view.order.length ? [...view.order] : dimensions.value.map(item=>item.id)
  preview.value = null; loaded.value = true
}
async function run(action:()=>Promise<void>):Promise<void> {
  if (busy.value) return
  busy.value = true; error.value = ''; message.value = ''
  try { await action() } catch { if (!lifetime.signal.aborted) error.value = props.t('That did not work. Try again.') }
  finally { busy.value = false }
}
const load = () => run(async()=>{ dimensions.value = await loadDimensions(); show(await request<View>()) })
const save = (order:string[]|null) => run(async()=>{ show(await request<View>({action:'save',order})); result.value = null; message.value = props.t('Saved.') })

async function change(order:string[]) {
  draft.value = order; message.value = ''; error.value = ''
  const mine = ++previews
  preview.value = null
  if (!changed.value) return
  try { const answer = await request<Preview>({action:'preview',order}); if (mine===previews) preview.value = answer }
  catch { /* The order can be saved without a preview. */ }
}
function move(from:number, to:number) {
  if (busy.value || from===to || from<0 || to<0 || to>=draft.value.length) return
  const order = [...draft.value]
  order.splice(to,0,...order.splice(from,1))
  void change(order)
}
/** The button moves with its row, so the same key can be pressed again. */
async function step(index:number, by:-1|1) {
  move(index,index+by)
  await nextTick()
  const buttons = list.value?.children[index+by]?.querySelectorAll<HTMLButtonElement>('button')
  const target = buttons?.[by<0 ? 0 : 1]
  ;(target?.disabled ? buttons?.[by<0 ? 1 : 0] : target)?.focus()
}
function drop(index:number) { move(dragged.value,index); dragged.value = -1 }

function ask() { question.value = 0; choices.value = []; result.value = null; message.value = '' }
async function choose(first?:Item, second?:Item) {
  if (first && second) choices.value = [...choices.value,{first:first.id,second:second.id}]
  question.value++
  if (pair.value) return
  question.value = -1
  if (choices.value.length) await run(async()=>{ result.value = await request<Result>({action:'check',choices:choices.value}) })
}
onMounted(load)
</script>

<template>
  <section id="priorities" class="settings-card" aria-labelledby="prioritiesTitle">
    <header class="section-heading"><div><h2 id="prioritiesTitle">{{t('What matters most')}}</h2></div></header>
    <p class="hint">{{t('When todos are equally urgent and important, Do next starts with the part of life you put higher. Deadlines still come first.')}}</p>
    <ol v-if="loaded" ref="list" class="order">
      <li v-for="(row,index) in rows" :key="row.id" :data-dimension="row.id" draggable="true" :class="{dragged:dragged===index}"
        @dragstart="dragged=index" @dragend="dragged=-1" @dragover.prevent @drop.prevent="drop(index)">
        <span class="place">{{number(index+1)}}</span>
        <span class="icon" :style="{color:row.color}"><GrowthIcon :dimension="row.id"/></span>
        <strong>{{row.name}}</strong>
        <button type="button" :disabled="busy||index===0" :aria-label="t('Move {name} up',{name:row.name})" @click="step(index,-1)"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m6 15 6-6 6 6"/></svg></button>
        <button type="button" :disabled="busy||index===rows.length-1" :aria-label="t('Move {name} down',{name:row.name})" @click="step(index,1)"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg></button>
      </li>
    </ol>
    <div v-if="preview&&preview.after.length" id="orderPreview" class="preview" role="status">
      <p>{{same ? t('Your next three todos stay the same.') : t('Your next todos would be:')}}</p>
      <ol v-if="!same"><li v-for="item in preview.after" :key="item.id" :class="{moved:preview.before.findIndex(other=>other.id===item.id)!==preview.after.indexOf(item)}" dir="auto" data-i18n-skip>{{item.title}}</li></ol>
    </div>
    <div v-if="loaded" class="order-actions">
      <button v-if="changed||!saved.length" id="saveOrder" type="button" class="primary" :disabled="busy" @click="save(draft)">{{t('Save order')}}</button>
      <button v-if="changed" type="button" class="secondary" :disabled="busy" @click="change(saved.length ? [...saved] : dimensions.map(item=>item.id))">{{t('Cancel')}}</button>
      <button v-else-if="saved.length" type="button" class="secondary" :disabled="busy" @click="save(null)">{{t('Treat all the same')}}</button>
      <button v-if="!changed&&pairs.length&&question<0" id="checkOrder" type="button" class="secondary" :disabled="busy" @click="ask">{{t('Test it on my todos')}}</button>
    </div>

    <div v-if="pair" id="orderQuestion" class="question" role="group" aria-labelledby="orderQuestionTitle">
      <p id="orderQuestionTitle">{{t('Which would you do first?')}} <small>{{t('{current} of {total}',{current:number(question+1),total:number(pairs.length)})}}</small></p>
      <button type="button" class="choice" dir="auto" data-i18n-skip @click="choose(pair[0],pair[1])">{{pair[0].title}}</button>
      <button type="button" class="choice" dir="auto" data-i18n-skip @click="choose(pair[1],pair[0])">{{pair[1].title}}</button>
      <button type="button" class="skip" @click="choose()">{{t('Can’t say')}}</button>
    </div>
    <div v-if="result" id="orderResult" class="preview" role="status">
      <p>{{t('Do next agreed with you {agreed} out of {total} times.',{agreed:number(result.agreed),total:number(result.total)})}}</p>
      <template v-if="result.order&&result.better!==null">
        <p>{{t('This order would agree {count} times: {order}.',{count:number(result.better),order:names(result.order)})}}</p>
        <button type="button" class="secondary" @click="change([...result.order])">{{t('Try this order')}}</button>
      </template>
    </div>
    <p v-if="message" class="status" role="status">{{message}}</p>
    <p v-if="error" class="status error" role="alert">{{error}} <button v-if="!loaded" type="button" class="secondary" @click="load">{{t('Retry')}}</button></p>
  </section>
</template>

<style scoped>
.order{list-style:none;margin:16px 0 0;padding:0}
.order li{display:flex;align-items:center;gap:12px;min-height:48px;padding:0 4px;border-top:1px solid var(--border);cursor:grab}
.order li:first-child{border-top:0}
.order li.dragged{opacity:.5}
.place{width:16px;color:var(--text-tertiary);font-size:12px;font-variant-numeric:tabular-nums}
.icon{display:grid;font-size:20px}
.order strong{flex:1;min-width:0;color:var(--text);font-size:14px;font-weight:600}
.order button{display:grid;place-items:center;width:40px;height:40px;padding:0;border:0;border-radius:8px;background:none;color:var(--text-secondary);cursor:pointer;transition:background-color .15s ease-out}
.order button:hover:not(:disabled){background:var(--surface-2)}
.order button:disabled{opacity:.3;cursor:default}
.order svg{width:20px;height:20px;fill:none;stroke:currentColor;stroke-width:1.8;stroke-linecap:round;stroke-linejoin:round}
.order-actions{display:flex;flex-wrap:wrap;gap:8px;margin-top:16px}
.preview,.question{margin-top:16px;padding:16px;border:1px solid var(--border);border-radius:12px;background:var(--surface-2)}
.preview p,.question p{margin:0;color:var(--text);font-size:13px;line-height:1.5}
.preview p+p,.preview button{margin-top:8px}
.preview ol{margin:8px 0 0;padding-inline-start:20px;color:var(--text-secondary);font-size:13px;line-height:1.7}
.preview .moved{color:var(--text);font-weight:600}
.question small{margin-inline-start:4px;color:var(--text-tertiary);font-size:12px;font-variant-numeric:tabular-nums}
.choice{display:block;width:100%;min-height:48px;margin-top:8px;padding:12px 16px;border:1px solid var(--border-strong,var(--border));border-radius:8px;background:var(--surface);color:var(--text);font-size:14px;text-align:start;overflow-wrap:anywhere;cursor:pointer;transition:border-color .15s ease-out}
.choice:hover{border-color:var(--accent)}
.skip{min-height:40px;margin-top:8px;padding:0;border:0;background:none;color:var(--text-secondary);font-size:13px;cursor:pointer}
button:focus-visible{outline:2px solid var(--accent);outline-offset:2px}
@media(prefers-reduced-motion:reduce){.order button,.choice{transition:none}}
</style>
