<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import AiModelPicker from './AiModelPicker.vue'
import { aiConfig, connectionName, featureAi, postAi, updateAi, type AiConfig, type AiFeature, type AiModel } from './workspace-ai'

const props=withDefaults(defineProps<{feature:AiFeature;t:(s:string,args?:Record<string,string>)=>string;number?:(n:number)=>string;disabled?:boolean}>(),{number:String,disabled:false})
const emit=defineEmits<{changed:[]}>()
const busy=ref(false), error=ref(''), draft=ref('')
const models=ref<AiModel[]>([])
const panel=ref<HTMLDetailsElement>()
const id=computed(()=>'ai-'+props.feature)
let listed:number|undefined
const lifetime=new AbortController()
onBeforeUnmount(()=>lifetime.abort())

const connections=computed(()=>aiConfig.value?.connections??[])
const standard=computed(()=>connections.value.find(c=>c.active))
const current=computed(()=>featureAi(props.feature))
const chosen=computed(()=>current.value?.custom?connections.value.find(c=>c.id===current.value?.connection):undefined)
// The provider chosen for this feature was removed; nothing replaces it unasked.
const missing=computed(()=>!!current.value?.custom&&!chosen.value)
const selected=computed(()=>missing.value?'missing':chosen.value?.id??'')
watch(()=>current.value?.model,model=>{draft.value=model??''},{immediate:true})

async function choose(connection:number|null,model=''){
  if(busy.value)return false
  busy.value=true
  error.value=''
  try{
    updateAi(await postAi<AiConfig>({action:'choose',feature:props.feature,id:connection,model},lifetime.signal))
    emit('changed')
    return true
  }catch{
    error.value=props.t('Could not update AI settings. Reload and try again.')
    draft.value=current.value?.model??''
    return false
  }finally{busy.value=false}
}
async function pickProvider(event:Event){
  const field=event.target as HTMLSelectElement
  const connection=connections.value.find(c=>String(c.id)===field.value)
  models.value=[]
  listed=undefined
  if(await choose(connection?.id??null,connection?.model)){if(connection)await list()}
  else field.value=String(selected.value)
}
async function pickModel(model:string){
  if(!chosen.value||!await choose(chosen.value.id,model)||!panel.value)return
  panel.value.open=false
  panel.value.querySelector('summary')?.focus()
}
async function list(){
  const connection=chosen.value
  if(!connection||busy.value||listed===connection.id)return
  busy.value=true
  error.value=''
  try{
    const data=await postAi<{models:AiModel[]}>({action:'models',provider:connection.provider,baseUrl:connection.baseUrl,key:''},lifetime.signal)
    listed=connection.id
    models.value=data.models
  }catch(reason){error.value=(reason as Error).message||props.t('Could not load the models. You can still type a model ID.')}
  finally{busy.value=false}
}
</script>
<template>
  <details v-if="connections.length" ref="panel" class="ai-switch">
    <summary><span>{{ t('AI model') }}</span> <bdi dir="ltr">{{ current?.model||t('Not chosen') }}</bdi></summary>
    <div class="ai-switch-panel">
      <label :for="id+'-provider'">{{ t('Provider') }}</label>
      <select :id="id+'-provider'" :value="selected" :disabled="busy||disabled" @change="pickProvider">
        <option v-if="missing" value="missing" disabled>{{ t('Choose a provider') }}</option>
        <option value="">{{ standard?t('Default ({name})',{name:connectionName(standard)}):t('Default') }}</option>
        <option v-for="c in connections" :key="c.id" :value="c.id">{{ connectionName(c) }}</option>
      </select>
      <fieldset v-if="chosen" :disabled="disabled" @focusin="list">
        <AiModelPicker :id="id+'-model'" v-model="draft" :models="models" :t="t" :number="number" @choose="pickModel"/>
      </fieldset>
      <p role="status" :class="{error}">{{ busy?t('Loading…'):error||(chosen?t('Only used here. Other features keep their own choice.'):'') }}</p>
    </div>
  </details>
</template>
<style scoped>
.ai-switch{font-size:12px;color:var(--text-secondary);text-align:start}
summary{display:flex;align-items:center;gap:8px;min-height:32px;cursor:pointer;list-style:none}
summary::-webkit-details-marker{display:none}
summary::after{content:'';flex:none;width:6px;height:6px;margin-inline-start:auto;border:solid currentColor;border-width:0 1.5px 1.5px 0;transform:rotate(45deg) translate(-2px,-2px);transition:transform .15s ease-out}
.ai-switch[open]>summary::after{transform:rotate(225deg) translate(-2px,-2px)}
summary:focus-visible{outline:2px solid var(--accent);outline-offset:2px;border-radius:6px}
summary bdi{min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;color:var(--text)}
.ai-switch-panel{padding:4px 0 8px}
fieldset{border:0;margin:8px 0 0;padding:0;min-width:0}
.ai-switch-panel :deep(label){display:block;margin:0 0 4px;font-size:12px;color:var(--text-secondary)}
.ai-switch-panel :deep(.free-only){display:inline-flex}
.ai-switch-panel select,.ai-switch-panel :deep(input:not([type=checkbox])){box-sizing:border-box;width:100%;min-height:40px;padding:8px 12px;font:inherit;font-size:13px;color:var(--text);background:var(--surface-2);border:1px solid var(--border-strong,var(--border));border-radius:8px}
.ai-switch-panel :deep(input[type=checkbox]){accent-color:var(--accent)}
.ai-switch-panel :deep(ul){position:static;max-height:168px;box-shadow:none}
.ai-switch-panel :deep(.pill){padding:2px 8px;border:1px solid var(--border);border-radius:999px;font-size:10.5px;color:var(--good,var(--accent))}
.ai-switch-panel p,.ai-switch-panel :deep(.hint){margin:8px 0 0;font-size:12px;line-height:1.5;color:var(--text-tertiary,var(--text-secondary))}
.ai-switch-panel p:empty{display:none}
.ai-switch-panel p.error{color:var(--danger)}
@media(max-width:760px){.ai-switch-panel select,.ai-switch-panel :deep(input:not([type=checkbox])){font-size:16px}}
@media(prefers-reduced-motion:reduce){summary::after{transition:none}}
@media print{.ai-switch{display:none}}
</style>
