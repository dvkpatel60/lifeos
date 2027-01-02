<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import AiAmount from './AiAmount.vue'
import AiSwitcher from './AiSwitcher.vue'
import PlannerNotes from './PlannerNotes.vue'
import FinanceIcon from './FinanceIcon.vue'
import { OPENROUTER, aiConfig, isFreeModel, loadAi, money, postAi, updateAi, type AiConfig, type AiFeature, type AiFeatureChoice } from './workspace-ai'

const props = withDefaults(defineProps<{t:(s:string,args?:Record<string,string>)=>string; number?:(n:number)=>string}>(),{number:String})
const busy = ref(false), error = ref('')
const lifetime = new AbortController()
onBeforeUnmount(()=>lifetime.abort())

const FEATURES:{id:AiFeature; name:string; about:string}[] = [
  {id:'chat',name:'Chat',about:'Your messages, and the records needed to answer them, go to this provider.'},
  {id:'mail',name:'Email summary',about:'The last 24 hours of email go to this provider once a day.'},
  {id:'finance',name:'Finance suggestions',about:'Totals and category names go to this provider when you ask for suggestions.'},
  {id:'planner',name:'Planner',about:'The title, notes and subtasks of a todo you ask it to plan go to this provider.'},
]
const PAUSED:Record<string,string> = {
  no_provider:'Paused: choose a provider and model.',
  needs_price:'Paused: enter the prices of this model. Its limit needs them.',
  no_price:'Paused: this model has no fixed price, so its limit cannot be kept. Choose another model.',
  limit:'Paused: too little is left of a monthly limit.',
}
const connected = computed(()=>!!aiConfig.value?.connections?.length)
const rows = computed(()=>FEATURES.flatMap(item=>{
  const use = aiConfig.value?.features?.[item.id]
  return use ? [{...item,use,paused:PAUSED[use.state]}] : []
}))
const planner = computed(()=>aiConfig.value?.planner)
const PRESENCE:Record<string,string> = {
  starting:'The planner is starting…',
  running:'The planner is running.',
  stopped:'The planner is not running. Start LifeOS again with “docker compose up -d”.',
}
const presence = computed(()=>aiConfig.value?.plannerPresence)
const START_CHECK = 5000
let startCheck:ReturnType<typeof setInterval>|undefined
watch(presence,now=>{ clearInterval(startCheck); if (now==='starting') startCheck = setInterval(()=>{ if (!busy.value) void loadAi() },START_CHECK) },{immediate:true})
onBeforeUnmount(()=>clearInterval(startCheck))
// OpenRouter tells what each request cost; for other providers LifeOS needs their prices.
const counted = (use:AiFeatureChoice) => use.baseUrl===OPENROUTER || !!use.price || use.spent>0
const asksPrice = (use:AiFeatureChoice) => use.limited && !!use.model && use.baseUrl!==OPENROUTER

async function post(body:object):Promise<boolean> {
  if (busy.value) return false
  busy.value = true; error.value = ''
  try { updateAi(await postAi<AiConfig>(body,lifetime.signal)); return true }
  catch (reason) { error.value = props.t((reason as Error).message || 'Could not update AI settings. Reload and try again.'); return false }
  finally { busy.value = false }
}
async function toggle(feature:AiFeature, event:Event) {
  const field = event.target as HTMLInputElement
  if (!await post({action:'feature',feature,enabled:field.checked})) field.checked = !field.checked
}
const saveLimit = (feature:AiFeature) => (limit:number|null) => post({action:'feature',feature,limit})
// Both prices are needed, so the first one waits here for the second.
const draft = ref<Record<string,{input:number|null; output:number|null}>>({})
const priceKey = (use:AiFeatureChoice) => `${use.connection} ${use.model}`
const priceOf = (use:AiFeatureChoice) => draft.value[priceKey(use)] ?? use.price ?? {input:null,output:null}
const savePrice = (use:AiFeatureChoice, side:'input'|'output') => async(amount:number|null) => {
  const price = {...priceOf(use),[side]:amount}
  draft.value = {...draft.value,[priceKey(use)]:price}
  return price.input===null || price.output===null || post({action:'price',id:use.connection,model:use.model,...price})
}
const stores = computed(()=>(planner.value?.stores ?? []).join(', '))
const storeList = (event:Event) => (event.target as HTMLInputElement).value.split(/[\s,;]+/).filter(Boolean)
async function savePlanner(change:{research?:boolean; region?:string; stores?:string[]; records?:boolean}, event:Event) {
  const field = event.target as HTMLInputElement
  if (await post({action:'planner',...planner.value,...change})) return
  if (change.records!==undefined) field.checked = planner.value!.records!==false
  else if (change.research!==undefined) field.checked = planner.value!.research
  else field.value = change.stores ? stores.value : planner.value!.region
}
onMounted(()=>loadAi())
</script>

<template>
  <section class="settings-card" id="ai-features" aria-labelledby="aiFeaturesTitle">
    <header class="section-heading">
      <span class="section-number"><FinanceIcon glyph="spark" :size="20"/></span>
      <div><h2 id="aiFeaturesTitle">{{t('AI features')}}</h2></div>
    </header>
    <p v-if="aiConfig&&!connected" class="hint">{{t('Connect an AI provider first.')}}</p>
    <ul v-else class="features">
      <li v-for="{id,name,about,use,paused} in rows" :key="id" :data-feature="id">
        <div class="feature-head">
          <div><h3 :id="'aiFeature-'+id">{{t(name)}}</h3><p :id="'aiAbout-'+id">{{t(about)}}</p></div>
          <label class="switch"><input type="checkbox" role="switch" :checked="use.enabled" :disabled="busy" :aria-labelledby="'aiFeature-'+id" :aria-describedby="'aiAbout-'+id" @change="toggle(id,$event)"><span aria-hidden="true"></span></label>
        </div>
        <div v-if="use.enabled" class="feature-body">
          <p v-if="paused" class="paused" role="status">{{t(paused)}}</p>
          <AiSwitcher :feature="id" :t="t" :number="number" :disabled="busy"/>
          <fieldset :disabled="busy" class="amounts">
            <AiAmount :id="'aiLimit-'+id" :label="t('Monthly limit (USD)')" :hint="t('No limit')" :required="id==='planner'" :value="use.limit" :save="saveLimit(id)"/>
            <template v-if="asksPrice(use)">
              <AiAmount :id="'aiPriceInput-'+id" :label="t('Input price per million tokens')" :value="priceOf(use).input" :save="savePrice(use,'input')"/>
              <AiAmount :id="'aiPriceOutput-'+id" :label="t('Output price per million tokens')" :value="priceOf(use).output" :save="savePrice(use,'output')"/>
            </template>
          </fieldset>
          <p v-if="counted(use)||!asksPrice(use)" class="used">{{counted(use)?t('{spent} used this month.',{spent:money(use.spent)}):t('Costs are not counted for this provider unless a limit is set.')}}</p>
          <template v-if="id==='planner'&&planner">
            <label class="check" for="plannerRecords"><input id="plannerRecords" type="checkbox" :checked="planner.records!==false" :disabled="busy" @change="savePlanner({records:($event.target as HTMLInputElement).checked},$event)"> <span>{{t('Consider my budget, schedule, goals and habits')}}</span></label>
            <p class="hint">{{t('When a plan needs them, short summaries go to this provider. Never notes, email or single expenses.')}}</p>
            <p v-if="planner.records!==false&&isFreeModel(use.model)" id="plannerFreeModel" class="status error">{{t('This is a free model. Its provider may keep what it is sent.')}}</p>
            <template v-if="use.baseUrl===OPENROUTER">
              <label class="check" for="plannerResearch"><input id="plannerResearch" type="checkbox" :checked="planner.research" :disabled="busy" @change="savePlanner({research:($event.target as HTMLInputElement).checked},$event)"> <span>{{t('Look things up on the web')}}</span></label>
              <p class="hint">{{t('Adds facts with their sources to a plan. Each search costs about one cent, also with a free model. Only short search phrases are sent to the search engine, never your todo.')}}</p>
              <template v-if="planner.research">
                <label for="plannerRegion">{{t('Your region')}} <span class="optional">{{t('optional')}}</span></label>
                <input id="plannerRegion" :value="planner.region" maxlength="80" autocomplete="off" :disabled="busy" :placeholder="t('For example, Ontario, Canada')" @change="savePlanner({region:($event.target as HTMLInputElement).value.trim()},$event)">
                <p class="hint">{{t('Used in searches, so that rules and prices fit where you live.')}}</p>
                <label for="plannerStores">{{t('Stores you like')}} <span class="optional">{{t('optional')}}</span></label>
                <input id="plannerStores" :value="stores" autocomplete="off" :disabled="busy" :placeholder="t('For example, sportchek.ca, costco.ca')" @change="savePlanner({stores:storeList($event)},$event)">
                <p class="hint">{{t('For shopping todos, prices are compared here and at the stores of popular brands.')}}</p>
              </template>
            </template>
            <PlannerNotes :t="t"/>
            <p v-if="presence&&PRESENCE[presence]" id="plannerPresence" class="hint" role="status">{{t(PRESENCE[presence])}}</p>
            <details v-else-if="presence!=='off'"><summary>{{t('Start the planner')}}</summary>
              <ol>
                <li>{{t('Under Agents, add an agent with the access “Plan with your AI” and copy its token.')}}</li>
                <li>{{t('In the planner folder of LifeOS, copy .env.example to .env and paste the token.')}}</li>
                <li>{{t('Run “npm start” in that folder and leave it running.')}}</li>
              </ol>
            </details>
          </template>
        </div>
      </li>
    </ul>
    <p role="status" class="status" :class="{error}">{{busy?t('Loading…'):error}}</p>
  </section>
</template>

<style scoped>
.features{list-style:none;margin:16px 0 0;padding:0}
.features>li{padding:16px 0;border-top:1px solid var(--border)}
.feature-head{display:flex;align-items:flex-start;justify-content:space-between;gap:16px}
.feature-head h3{margin:0;font-size:14px;font-weight:600;color:var(--text)}
.feature-head p{margin:4px 0 0;font-size:12px;line-height:1.5;color:var(--text-tertiary)}
.switch{position:relative;flex:none;display:block;width:44px;height:24px;margin:0;cursor:pointer}
.switch input{position:absolute;inset:0;z-index:1;width:100%;height:100%;min-height:0;margin:0;opacity:0;cursor:pointer}
.switch span{position:absolute;inset:0;border:1px solid var(--border-strong,var(--border));border-radius:999px;background:var(--surface-2);transition:background-color .15s ease-out,border-color .15s ease-out}
.switch span::after{content:'';position:absolute;top:3px;left:3px;width:16px;height:16px;border-radius:50%;background:var(--text-secondary);transition:transform .15s ease-out,background-color .15s ease-out}
.switch input:checked+span{background:var(--accent);border-color:var(--accent)}
.switch input:checked+span::after{transform:translateX(20px);background:var(--surface,#fff)}
.switch input:focus-visible+span{outline:2px solid var(--accent);outline-offset:2px}
.switch input:disabled{cursor:default}
.feature-body{margin-top:8px}
.paused{margin:8px 0;font-size:13px;line-height:1.5;color:var(--danger)}
.amounts{display:grid;grid-template-columns:repeat(auto-fill,minmax(184px,1fr));align-items:end;gap:16px;margin:8px 0 0;padding:0;border:0;min-width:0}
.used{margin:8px 0 0;font-size:12px;color:var(--text-tertiary);font-variant-numeric:tabular-nums}
.check{display:flex;align-items:center;gap:8px;cursor:pointer}
.check input{width:auto;min-height:0;margin:0}
details:not(.ai-switch){margin-top:16px}
summary{cursor:pointer;font-size:13px;font-weight:600}
ol{margin:8px 0 0;padding-inline-start:20px;font-size:13px;line-height:1.6;color:var(--text-secondary)}
@media(prefers-reduced-motion:reduce){.switch span,.switch span::after{transition:none}}
</style>
