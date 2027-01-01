<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, shallowRef, watch } from 'vue'
import AiModelPicker from './AiModelPicker.vue'
import FinanceIcon from './FinanceIcon.vue'
import { OPENROUTER, aiConfig, connectionName, loadAi, postAi, type AiModel } from './workspace-ai'

const props = withDefaults(defineProps<{t:(s:string,args?:Record<string,string>)=>string; number?:(n:number)=>string}>(),{number:String})
type Planner = {enabled:boolean; connection:number|null; model:string; limit:number|null; price_input:number|null; price_output:number|null; research:boolean; region:string; state:'off'|'no_provider'|'limit'|'ready'; spent:number}
const browser = window as unknown as {appStorage:{csrfToken():Promise<string>}; lifeOsI18n:{locale():string}}
const saved = shallowRef<Planner>()
const busy = ref(false), error = ref(''), notice = ref('')
const connection = ref<number|null>(null), model = ref(''), research = ref(true), region = ref('')
// A number field that was emptied holds an empty text.
const limit = ref<number|''>(5), priceInput = ref<number|''>(''), priceOutput = ref<number|''>('')
const models = ref<AiModel[]>([])
const lifetime = new AbortController()
onBeforeUnmount(()=>lifetime.abort())

const connections = computed(()=>aiConfig.value?.connections??[])
const chosen = computed(()=>connections.value.find(item=>item.id===connection.value))
const openRouter = computed(()=>chosen.value?.baseUrl===OPENROUTER)
const ready = computed(()=>!!chosen.value && !!model.value && limit.value!=='' && (openRouter.value || (priceInput.value!=='' && priceOutput.value!=='')))
const money = (amount:number) => new Intl.NumberFormat(browser.lifeOsI18n.locale(),{style:'currency',currency:'USD'}).format(amount)
const STATES = {off:'Planning is off.',no_provider:'The chosen AI provider was removed. Choose another one.',limit:'Paused: there is too little left this month for another plan.',ready:'Planning is on.'}
const spending = computed(()=>saved.value?.limit==null ? '' : props.t('{spent} of {limit} used this month.',{spent:money(saved.value.spent),limit:money(saved.value.limit)}))

function show(planner:Planner) {
  saved.value = planner
  // A new planner starts from the provider that is already in use.
  const start = planner.connection===null ? connections.value.find(item=>item.active) ?? connections.value[0] : undefined
  connection.value = connections.value.some(item=>item.id===planner.connection) ? planner.connection : start?.id ?? null
  model.value = planner.model || start?.model || ''
  limit.value = planner.limit ?? 5
  priceInput.value = planner.price_input ?? ''; priceOutput.value = planner.price_output ?? ''
  research.value = planner.research; region.value = planner.region
}
async function request(method:string, body?:object):Promise<Planner> {
  const headers:Record<string,string> = {Accept:'application/json'}
  if (body) { headers['Content-Type'] = 'application/json'; headers['X-CSRF-Token'] = await browser.appStorage.csrfToken() }
  const response = await fetch('/planner-settings.php',{method,headers,cache:'no-store',signal:lifetime.signal,...(body && {body:JSON.stringify(body)})})
  const result = await response.json().catch(()=>null)
  if (!response.ok || !result?.data) throw new Error(result?.error?.message ?? '')
  return result.data
}
async function run(message:string, work:()=>Promise<void>) {
  if (busy.value) return
  busy.value = true; error.value = notice.value = ''
  try { await work() } catch (reason) { error.value = props.t((reason as Error).message || message) } finally { busy.value = false }
}
const load = () => run('Could not load the planner settings.',async()=>{
  if (!aiConfig.value) await loadAi()
  show(await request('GET'))
})
const save = () => run('Could not save the planner settings.',async()=>{
  show(await request('POST',{enabled:true,connection:connection.value,model:model.value,limit:limit.value,research:research.value,region:region.value.trim(),
    ...(!openRouter.value && {price_input:priceInput.value,price_output:priceOutput.value})}))
  notice.value = props.t('Saved.')
})
const turnOff = () => run('Could not save the planner settings.',async()=>{ show(await request('POST',{enabled:false})) })
const listModels = () => run('Could not load the models. You can still type a model ID.',async()=>{
  const {provider,baseUrl} = chosen.value!
  models.value = (await postAi<{models:AiModel[]}>({action:'models',provider,baseUrl,key:''},lifetime.signal)).models
})
function changeProvider() {
  models.value = []
  model.value = chosen.value?.model ?? ''
  priceInput.value = priceOutput.value = ''
}
// A provider that was just connected in AI settings can be used here right away.
watch(connections,()=>{ if (saved.value && !chosen.value) show(saved.value) })
onMounted(load)
</script>

<template>
  <section class="settings-card" id="planner" aria-labelledby="plannerTitle">
    <header class="section-heading">
      <span class="section-number"><FinanceIcon glyph="spark" :size="20"/></span>
      <div><h2 id="plannerTitle">{{t('Planner')}}</h2>
      <p>{{t('Writes a plan for the todos you ask it to plan, with an AI provider you already connected.')}}</p></div>
    </header>
    <p v-if="saved&&!connections.length" class="hint">{{t('Connect an AI provider under AI settings first.')}}</p>
    <form v-else-if="saved" @submit.prevent="save">
      <p class="state" :class="saved.state"><strong>{{t(STATES[saved.state])}}</strong> <span v-if="spending">{{spending}}</span></p>
      <fieldset :disabled="busy">
        <div class="form-grid">
          <div><label for="plannerProvider">{{t('Provider')}}</label><select id="plannerProvider" v-model="connection" @change="changeProvider"><option v-for="item in connections" :key="item.id" :value="item.id">{{connectionName(item)}}</option></select></div>
          <div><label for="plannerLimit">{{t('Monthly limit (USD)')}}</label><input id="plannerLimit" v-model.number="limit" type="number" min="0" max="1000" step="any" inputmode="decimal" required></div>
        </div>
        <div class="model-row">
          <AiModelPicker id="plannerModel" v-model="model" :models="models" :t="t" :number="number"/>
          <button type="button" class="secondary" :disabled="!chosen" @click="listModels"><FinanceIcon glyph="refresh" :size="16"/> {{t('Fetch models')}}</button>
        </div>
        <template v-if="openRouter">
          <label class="check" for="plannerResearch"><input id="plannerResearch" v-model="research" type="checkbox"> <span>{{t('Look things up on the web')}}</span></label>
          <p class="hint">{{t('Adds facts with their sources to a plan. Each search costs about one cent, also with a free model. Only short search phrases are sent to the search engine, never your todo.')}}</p>
          <template v-if="research">
            <label for="plannerRegion">{{t('Your region')}} <span class="optional">{{t('optional')}}</span></label>
            <input id="plannerRegion" v-model="region" maxlength="80" autocomplete="off" :placeholder="t('For example, Ontario, Canada')">
            <p class="hint">{{t('Used in searches, so that rules and prices fit where you live.')}}</p>
          </template>
        </template>
        <template v-else>
          <div class="form-grid">
            <div><label for="plannerPriceInput">{{t('Input price (USD per million tokens)')}}</label><input id="plannerPriceInput" v-model.number="priceInput" type="number" min="0" max="1000" step="any" inputmode="decimal" required></div>
            <div><label for="plannerPriceOutput">{{t('Output price (USD per million tokens)')}}</label><input id="plannerPriceOutput" v-model.number="priceOutput" type="number" min="0" max="1000" step="any" inputmode="decimal" required></div>
          </div>
          <p class="hint">{{t('Your provider lists these prices. LifeOS needs them to keep the limit. Looking things up on the web needs OpenRouter.')}}</p>
        </template>
      </fieldset>
      <p class="hint">{{t('The title, notes and subtasks of a todo you ask it to plan go to this provider.')}}</p>
      <details><summary>{{t('Start the planner')}}</summary>
        <ol>
          <li>{{t('Under Agents, add an agent with the access “Plan with your AI” and copy its token.')}}</li>
          <li>{{t('In the planner folder of LifeOS, copy .env.example to .env and paste the token.')}}</li>
          <li>{{t('Run “npm start” in that folder and leave it running.')}}</li>
        </ol>
      </details>
      <div class="form-footer">
        <p role="status" class="status" :class="error?'error':notice&&!busy?'success':''">{{busy?t('Loading…'):error||notice}}</p>
        <div class="footer-actions">
          <button v-if="saved.enabled" type="button" class="secondary" :disabled="busy" @click="turnOff">{{t('Turn off')}}</button>
          <button type="submit" class="primary" :disabled="busy||!ready">{{t(saved.enabled?'Save':'Turn on')}}</button>
        </div>
      </div>
    </form>
    <p v-else-if="error" class="status error" role="alert">{{error}}</p>
    <button v-if="!saved&&!busy" type="button" class="secondary" @click="load">{{t('Retry')}}</button>
  </section>
</template>

<style scoped>
fieldset{padding:0;border:0;margin:0;min-width:0}
button{display:inline-flex;align-items:center;justify-content:center;gap:8px}
.form-grid select{margin-top:0}
.state{margin:16px 0 0;font-size:13px;line-height:1.5;color:var(--text-secondary)}
.state strong{font-weight:600;color:var(--text)}
.state.ready strong{color:var(--good,var(--accent))}
.state.limit strong,.state.no_provider strong{color:var(--danger)}
.model-row{align-items:flex-start}
.model-row>button{margin-top:44px}
.check{display:flex;align-items:center;gap:8px;cursor:pointer}
.check input{width:auto;min-height:0;margin:0}
details{margin-top:16px}
summary{cursor:pointer;font-size:13px;font-weight:600}
ol{margin:8px 0 0;padding-inline-start:20px;font-size:13px;line-height:1.6;color:var(--text-secondary)}
@media(max-width:760px){.model-row{align-items:stretch}.model-row>button{margin-top:0}}
</style>
