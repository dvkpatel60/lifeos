<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, shallowRef } from 'vue'
import GrowthIcon from './GrowthIcon.vue'
import { requestAbout, type About, type AboutLine, type AboutPart } from './about-you'
import { loadDimensions, type Dimension } from './useTodoRanking'
import { featureAi, loadAi } from './workspace-ai'

const MAX_LINES = 12
const props = defineProps<{t:(key:string,params?:Record<string,string>)=>string; number:(value:number)=>string}>()
const dimensions = shallowRef<Dimension[]>([])
const about = shallowRef<About>()
const drafts = ref<Record<string,string>>({})
const busy = ref(false), error = ref('')
const lifetime = new AbortController()
onBeforeUnmount(()=>lifetime.abort())
/** OpenRouter marks its free models in their names. Their providers may keep what is sent. */
const freeModel = computed(()=>/(:|\/)free$/.test(featureAi('planner')?.model ?? ''))

async function run(action:()=>Promise<About>):Promise<boolean> {
  if (busy.value) return false
  busy.value = true; error.value = ''
  try { about.value = await action(); return true }
  catch { if (!lifetime.signal.aborted) error.value = props.t('That did not work. Try again.'); return false }
  finally { busy.value = false }
}
const load = () => run(async()=>{ dimensions.value = await loadDimensions(); return requestAbout(undefined,lifetime.signal) })
const save = (id:string, change:Partial<AboutPart>) => run(()=>requestAbout({action:'save',dimension_id:id,...about.value![id],...change},lifetime.signal))
const setLine = (id:string, index:number, change:Partial<AboutLine>) => save(id,{lines:about.value![id].lines.map((line,at)=>at===index ? {...line,...change} : line)})
const removeLine = (id:string, index:number) => save(id,{lines:about.value![id].lines.filter((_,at)=>at!==index)})
async function add(id:string) {
  const text = drafts.value[id]?.trim()
  if (text && await save(id,{lines:[...about.value![id].lines,{text,private:false}]})) drafts.value = {...drafts.value,[id]:''}
}
async function setBetter(id:string, event:Event) {
  const input = event.target as HTMLInputElement
  if (!await save(id,{better:input.value.trim()})) input.value = about.value![id].better
}
onMounted(()=>{ void loadAi(); void load() })
</script>

<template>
  <section id="aboutYou" class="settings-card" aria-labelledby="aboutYouTitle">
    <header class="section-heading"><div><h2 id="aboutYouTitle">{{t('About you')}}</h2></div></header>
    <p class="hint">{{t('Helps the planner fit plans to your life. Your AI provider sees only the part a todo belongs to, and never a private line.')}}</p>
    <p v-if="freeModel" id="freeModelWarning" class="status error">{{t('Your planner uses a free model. Its provider may keep what you write here.')}}</p>
    <div v-if="about">
      <details v-for="part in dimensions" :key="part.id" :data-about="part.id">
        <summary><span class="icon" :style="{color:part.color}"><GrowthIcon :dimension="part.id"/></span><strong>{{part.name}}</strong><small v-if="about[part.id].lines.length">{{number(about[part.id].lines.length)}}</small></summary>
        <ul v-if="about[part.id].lines.length">
          <li v-for="(line,index) in about[part.id].lines" :key="line.text+index">
            <span dir="auto" data-i18n-skip>{{line.text}}</span>
            <label><input type="checkbox" :checked="line.private" :disabled="busy" @change="setLine(part.id,index,{private:!line.private})">{{t('Private')}}</label>
            <button type="button" :disabled="busy" :aria-label="t('Remove {name}',{name:line.text})" @click="removeLine(part.id,index)"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg></button>
          </li>
        </ul>
        <form v-if="about[part.id].lines.length<MAX_LINES" @submit.prevent="add(part.id)">
          <input :id="'aboutLine-'+part.id" v-model="drafts[part.id]" maxlength="400" dir="auto" autocomplete="off" :aria-label="t('Something a plan should know')" :placeholder="t('Something a plan should know')">
          <button type="submit" class="secondary" :disabled="busy||!drafts[part.id]?.trim()">{{t('Add')}}</button>
        </form>
        <label :for="'aboutBetter-'+part.id">{{t('What does a better result mean here?')}}</label>
        <input :id="'aboutBetter-'+part.id" :value="about[part.id].better" maxlength="200" dir="auto" autocomplete="off" :placeholder="t('For example, lowest total cost')" @change="setBetter(part.id,$event)">
      </details>
    </div>
    <p v-if="error" class="status error" role="alert">{{error}} <button v-if="!about" type="button" class="secondary" @click="load">{{t('Retry')}}</button></p>
  </section>
</template>

<style scoped>
details{border-top:1px solid var(--border)}
details[open]{padding-bottom:16px}
summary{display:flex;align-items:center;gap:12px;min-height:48px;padding:0 4px;cursor:pointer;list-style:none}
summary::-webkit-details-marker{display:none}
summary::after{content:'';width:8px;height:8px;margin:0 8px;border:solid var(--text-tertiary);border-width:0 1.5px 1.5px 0;transform:translateY(-2px) rotate(45deg);transition:transform .15s ease-out}
details[open]>summary::after{transform:translateY(2px) rotate(225deg)}
.icon{display:grid;font-size:20px}
strong{flex:1;min-width:0;color:var(--text);font-size:14px;font-weight:600}
small{color:var(--text-tertiary);font-size:12px;font-variant-numeric:tabular-nums}
ul{list-style:none;margin:0 0 8px;padding:0}
li{display:flex;align-items:center;gap:12px;min-height:40px}
li>span{flex:1;min-width:0;color:var(--text);font-size:13px;line-height:1.5;overflow-wrap:anywhere}
li label{display:flex;align-items:center;gap:8px;margin:0;font-size:12px;cursor:pointer}
li input{width:auto;min-height:0;margin:0}
li button{display:grid;place-items:center;width:40px;height:40px;padding:0;border:0;border-radius:8px;background:none;color:var(--text-secondary);cursor:pointer}
li button:hover:not(:disabled){background:var(--surface-2)}
li svg{width:16px;height:16px;fill:none;stroke:currentColor;stroke-width:1.8;stroke-linecap:round}
form{display:flex;gap:8px}
form input{flex:1;min-width:0;margin:0}
summary:focus-visible,li button:focus-visible{outline:2px solid var(--accent);outline-offset:2px}
@media(prefers-reduced-motion:reduce){summary::after{transition:none}}
</style>
