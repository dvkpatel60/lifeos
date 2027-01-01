<script setup lang="ts">
import { computed, ref, onMounted, onBeforeUnmount } from 'vue'
import { OPENROUTER, aiConfig, money, connectionName, loadAi, postAi, updateAi, type AiConfig, type AiConnection, type AiModel } from './workspace-ai'
import AiAmount from './AiAmount.vue'
import AiModelPicker from './AiModelPicker.vue'
import FinanceIcon from './FinanceIcon.vue'

const props=withDefaults(defineProps<{t:(s:string,args?:Record<string,string>)=>string;number?:(n:number)=>string}>(),{number:String})
const busy = ref(false), error = ref(''), notice = ref('')
// OpenRouter is a shortcut for the compatible provider with its address filled in.
const choice = ref(''), baseUrl = ref(''), model = ref(''), key = ref('')
const models = ref<AiModel[]>([])
const adding = ref(false)
const csrf = ref('')
const lifetime = new AbortController()
onBeforeUnmount(()=>lifetime.abort())

const connections = computed(()=>aiConfig.value?.connections??[])
const formOpen = computed(()=>adding.value||!connections.value.length)
const choices = computed(()=>{
  const providers=aiConfig.value?.providers??[]
  return [...providers.filter(p=>p.id!=='openai_compatible'),
    ...providers.filter(p=>p.id==='openai_compatible').flatMap(p=>[{id:'openrouter',name:'OpenRouter'},p])]
})
const provider = computed(()=>choice.value==='openrouter'?'openai_compatible':choice.value)
const compatible = computed(()=>choice.value==='openai_compatible')
const address = computed(()=>choice.value==='openrouter'?OPENROUTER:compatible.value?baseUrl.value.replace(/\/+$/,''):'')
const local = computed(()=>/^https?:\/\/(localhost|127\.0\.0\.1|\[::1\])(?=[:/]|$)/i.test(address.value))
// The server keeps a saved key only for the provider and address it was saved with.
const existing = computed(()=>connections.value.find(c=>c.provider===provider.value && c.baseUrl===address.value))
const ready = computed(()=>!!provider.value && (!compatible.value||!!address.value) && (!!key.value||!!existing.value?.hasKey||local.value))
const keyNote = computed(()=>existing.value?.hasKey?'saved · leave blank to keep':compatible.value?'optional for local servers':'')

function changeHost(){
  key.value=''
  models.value=[]
  model.value=existing.value?.model??''
}
function openForm(connection?:AiConnection){
  error.value=notice.value=''
  choice.value=!connection?'':connection.baseUrl===OPENROUTER?'openrouter':connection.provider
  baseUrl.value=connection?.baseUrl??''
  changeHost()
  adding.value=true
}
function show(config:AiConfig){
  csrf.value=config.csrf
  choice.value=baseUrl.value=model.value=key.value=''
  models.value=[]
  adding.value=false
}
async function request(action:string,details:object={}){
  if(busy.value) return
  busy.value=true
  error.value=notice.value=''
  try {
    if(action==='load'){
      if(!aiConfig.value) await loadAi()
      if(!aiConfig.value) throw Error()
      show(aiConfig.value)
      return
    }
    const data=await postAi<AiConfig&{models:AiModel[]}>({action,...details},lifetime.signal)
    if(action==='models'){
      models.value=data.models
      if(!models.value.length) error.value=props.t('No models found. Enter a model ID.')
      return
    }
    updateAi(data)
    show(data)
    if(action==='save'||action==='use') notice.value=props.t('Now using {name}.',{name:connectionName(data)})
  } catch(reason) {
    error.value=action==='models'&&(reason as Error).message||props.t(action==='load'?'Could not load AI settings.':['use','remove','provider_limit'].includes(action)?'Could not update AI settings. Reload and try again.':'Check the API address, key and model.')
  } finally {busy.value=false}
}
const listModels=()=>request('models',{provider:provider.value,baseUrl:address.value,key:key.value})
const save=()=>request('save',{provider:provider.value,baseUrl:address.value,key:key.value,model:model.value})
async function saveLimit(connection:AiConnection,limit:number|null){
  await request('provider_limit',{id:connection.id,limit})
  return !error.value
}
function remove(connection:AiConnection){
  if(confirm(props.t('Remove {name}? Its saved key is deleted from LifeOS.',{name:connectionName(connection)}))) void request('remove',{id:connection.id})
}

onMounted(()=>request('load'))
</script>
<template>
  <section class="settings-card" id="workspace-ai" aria-labelledby="workspaceAiTitle">
    <header class="section-heading">
      <span class="section-number"><FinanceIcon glyph="spark" :size="20"/></span>
      <div><h2 id="workspaceAiTitle">{{ t('AI providers') }}</h2>
      <p>{{ t('Connect one or more AI providers and choose the default one. Each AI feature can use a different one.') }}</p></div>
    </header>
    <p class="hint">{{ t('Keys are stored encrypted on this server and are never shown again. A monthly limit covers every feature that uses the provider, but only what LifeOS spends.') }}</p>
    <fieldset :disabled="busy||!csrf">
      <ul v-if="connections.length" class="connections" :aria-label="t('Connected providers')">
        <li v-for="c in connections" :key="c.id">
          <div class="connection-info">
            <strong><bdi>{{ connectionName(c) }}</bdi> <span v-if="c.active" class="pill active">{{ t('Default') }}</span></strong>
            <small dir="ltr">{{ c.model }}</small>
            <small v-if="c.spent||c.limit!=null||c.baseUrl===OPENROUTER">{{ t('{spent} used this month.',{spent:money(c.spent??0)}) }}</small>
          </div>
          <div class="connection-actions">
            <button v-if="!c.active" type="button" class="secondary" :aria-label="t('Make {name} the default',{name:connectionName(c)})" @click="request('use',{id:c.id})">{{ t('Make default') }}</button>
            <button type="button" class="secondary" :aria-label="t('Edit {name}',{name:connectionName(c)})" @click="openForm(c)">{{ t('Edit') }}</button>
            <button type="button" class="secondary" :aria-label="t('Remove {name}',{name:connectionName(c)})" @click="remove(c)"><FinanceIcon glyph="trash" :size="16"/></button>
          </div>
          <AiAmount class="connection-limit" :id="'aiProviderLimit-'+c.id" :label="t('Monthly limit (USD)')" :hint="t('No limit')" :value="c.limit??null" :save="limit=>saveLimit(c,limit)"/>
        </li>
      </ul>
      <p v-if="connections.length&&!aiConfig?.model" class="hint">{{ t('No default provider is chosen. Features without their own choice are paused.') }}</p>
      <button v-if="!formOpen&&csrf" type="button" class="secondary add" @click="openForm()">+ {{ t('Add provider') }}</button>
      <div v-if="formOpen" class="connection-form" :class="{framed:connections.length}">
        <div class="form-grid">
          <div><label for="wsAiProvider">{{ t('Provider') }}</label><select id="wsAiProvider" v-model="choice" @change="baseUrl='';changeHost()"><option value="" disabled>{{ t('Choose a provider') }}</option><option v-for="p in choices" :key="p.id" :value="p.id">{{ p.name }}</option></select></div>
          <div v-if="compatible"><label for="wsAiBaseUrl">{{ t('Base URL') }}</label><input id="wsAiBaseUrl" v-model.trim="baseUrl" type="url" dir="ltr" maxlength="255" placeholder="https://…/v1" @input="changeHost"></div>
        </div>
        <label for="wsAiKey">{{ t('API key') }} <span id="wsAiKeyNote" class="optional">{{ keyNote && t(keyNote) }}</span></label>
        <input id="wsAiKey" v-model.trim="key" type="password" dir="ltr" maxlength="2048" autocomplete="off" :placeholder="existing?.hasKey?'••••••••':''" @input="models=[]">
        <div class="model-row">
          <AiModelPicker v-model="model" :models="models" :t="t" :number="number"/>
          <button type="button" class="secondary" :disabled="!ready" @click="listModels"><FinanceIcon glyph="refresh" :size="16"/> {{ t('Fetch models') }}</button>
        </div>
      </div>
      <div class="form-footer">
        <p role="status" class="status" :class="error?'error':notice&&!busy?'success':''">{{ busy?t('Loading…'):error||notice }}</p>
        <div v-if="formOpen" class="footer-actions">
          <button v-if="connections.length" type="button" class="secondary" @click="adding=false">{{ t('Cancel') }}</button>
          <button type="button" class="primary" :disabled="!ready||!model" @click="save"><FinanceIcon glyph="check" :size="16"/> {{ t('Save and use') }}</button>
        </div>
      </div>
    </fieldset>
    <button v-if="!busy&&!csrf" class="secondary" @click="request('load')"><FinanceIcon glyph="refresh" :size="16"/>{{ t('Retry') }}</button>
  </section>
</template>
<style scoped>
fieldset{padding:0;border:0;margin:0;min-width:0}
button{display:inline-flex;align-items:center;justify-content:center;gap:8px}
.form-grid select{margin-top:0}
.connections{list-style:none;margin:16px 0 0;padding:0}
.connections li{display:flex;align-items:center;justify-content:space-between;gap:16px;padding:16px 0;border-top:1px solid var(--border)}
.connections li{flex-wrap:wrap}
.connection-info{flex:1;min-width:0}
.connection-limit{flex-basis:100%;max-width:240px}
.connection-info strong{display:flex;align-items:center;flex-wrap:wrap;gap:8px;font-size:13px;font-weight:600;color:var(--text);overflow-wrap:anywhere}
.connection-info small{display:block;margin-top:4px;font-size:12px;color:var(--text-tertiary);overflow-wrap:anywhere}
.connection-actions{display:flex;gap:8px;flex-shrink:0}
.add{margin-top:8px}
.framed{border-top:1px solid var(--border);padding-top:8px}
.model-row{align-items:flex-start}
.model-row>button{margin-top:44px}
@media(max-width:760px){.connection-info{flex-basis:100%}.model-row{align-items:stretch}.model-row>button{margin-top:0}}
</style>
