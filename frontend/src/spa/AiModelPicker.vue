<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue'
import type { AiModel } from './workspace-ai'

const props=withDefaults(defineProps<{id?:string;modelValue:string;models:AiModel[];t:(s:string,args?:Record<string,string>)=>string;number:(n:number)=>string}>(),{id:'wsAiModel'})
// choose: settled on a model, not just typing.
const emit=defineEmits<{'update:modelValue':[id:string];choose:[id:string]}>()
const input=ref<HTMLInputElement>(), list=ref<HTMLElement>()
const open=ref(false), freeOnly=ref(false), highlighted=ref(-1)
// Empty until something is typed, so opening the list shows every model and not just the chosen one.
const query=ref('')

const freeCount=computed(()=>props.models.filter(m=>m.free).length)
const matches=computed(()=>{
  const words=query.value.toLowerCase().split(/\s+/).filter(Boolean)
  return props.models.filter(m=>(!freeOnly.value||m.free) && words.every(word=>(m.id+' '+m.name).toLowerCase().includes(word)))
})
const showing=computed(()=>open.value && props.models.length>0)
const unlisted=computed(()=>!!props.models.length && !!props.modelValue && !showing.value && !props.models.some(m=>m.id===props.modelValue))

watch(()=>props.models,async models=>{
  query.value=''
  freeOnly.value=false
  open.value=false
  if(!models.length)return
  await nextTick()
  input.value?.focus()
  show()
})
function show(){
  if(open.value)return
  open.value=true
  highlighted.value=matches.value.findIndex(m=>m.id===props.modelValue)
  void reveal()
}
function type(event:Event){
  const value=(event.target as HTMLInputElement).value
  query.value=value
  open.value=true
  highlighted.value=-1
  emit('update:modelValue',value.trim())
}
function choose(model:AiModel){
  emit('update:modelValue',model.id)
  query.value=''
  open.value=false
  emit('choose',model.id)
}
function filterFree(){
  query.value=''
  open.value=false
  input.value?.focus()
  show()
}
function keydown(event:KeyboardEvent){
  if(event.key==='ArrowDown'||event.key==='ArrowUp'){
    if(!props.models.length)return
    event.preventDefault()
    if(!open.value)return show()
    const count=matches.value.length, step=event.key==='ArrowDown'?1:-1
    if(count)highlighted.value=highlighted.value<0?(step>0?0:count-1):(highlighted.value+step+count)%count
    void reveal()
  } else if(event.key==='Enter'){
    event.preventDefault()
    const model=showing.value?matches.value[highlighted.value]:undefined
    if(model)choose(model)
    else if(props.modelValue){open.value=false;emit('choose',props.modelValue)}
  } else if(event.key==='Escape'&&showing.value){
    // Also keeps a surrounding dialog open.
    event.preventDefault()
    event.stopPropagation()
    open.value=false
  }
}
async function reveal(){
  await nextTick()
  list.value?.querySelector('[aria-selected=true]')?.scrollIntoView?.({block:'nearest'})
}
</script>
<template>
  <div class="picker">
    <div class="picker-head">
      <label :for="id">{{ t('Model') }}</label>
      <label v-if="freeCount" class="free-only"><input :id="id+'Free'" v-model="freeOnly" type="checkbox" @change="filterFree"> {{ t('Free only ({count})',{count:number(freeCount)}) }}</label>
    </div>
    <input :id="id" ref="input" :value="modelValue" dir="ltr" maxlength="200" autocomplete="off" spellcheck="false" role="combobox" aria-autocomplete="list" :aria-controls="id+'s'" :aria-expanded="showing" :aria-activedescendant="showing&&highlighted>=0?id+'-'+highlighted:undefined"
      :placeholder="t(models.length?'Search models':'Fetch the list, or type a model ID')" @input="type" @focus="show" @click="show" @blur="open=false" @keydown="keydown">
    <ul v-show="showing" :id="id+'s'" ref="list" role="listbox" :aria-label="t('Model')" dir="ltr" @mousedown.prevent>
      <li v-for="(m,i) in matches" :id="id+'-'+i" :key="m.id" role="option" :aria-selected="i===highlighted" :class="{chosen:m.id===modelValue}" @click="choose(m)">
        <span class="model-name">{{ m.name }}<small v-if="m.name!==m.id">{{ m.id }}</small></span>
        <span v-if="m.free" class="pill active">{{ t('Free') }}</span>
      </li>
      <li v-if="!matches.length" class="none" role="presentation" dir="auto">{{ t('No matching models.') }}</li>
    </ul>
    <p v-if="unlisted" class="hint">{{ t('This ID is not in the list. It will be used as typed.') }}</p>
    <p v-if="freeOnly" class="hint">{{ t('Free models have tighter limits, and some providers may keep or train on what you send.') }}</p>
  </div>
</template>
<style scoped>
.picker{position:relative}
.picker-head{display:flex;align-items:flex-end;justify-content:space-between;gap:12px}
.free-only{display:inline-flex;align-items:center;gap:8px;cursor:pointer;white-space:nowrap}
.free-only input{margin:0}
ul{position:absolute;z-index:10;inset-inline:0;margin:4px 0 0;padding:4px;max-height:288px;overflow-y:auto;overscroll-behavior:contain;list-style:none;background:var(--surface);border:1px solid var(--border-strong);border-radius:9px;box-shadow:0 12px 32px rgba(0,0,0,.28)}
li{display:flex;align-items:center;justify-content:space-between;gap:12px;padding:8px 12px;border-radius:6px;font-size:13px;line-height:1.4;color:var(--text);cursor:pointer}
li:hover,li[aria-selected=true]{background:var(--surface-2)}
li.chosen .model-name{color:var(--accent)}
li.none{color:var(--text-tertiary);cursor:default;background:none}
.model-name{min-width:0;overflow-wrap:anywhere}
small{display:block;font-size:11px;color:var(--text-tertiary)}
</style>
