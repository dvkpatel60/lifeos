<script setup lang="ts">
import { computed, onBeforeUnmount, ref, shallowRef } from 'vue'

type Note = {discipline:string; note:string}
const MAX_NOTE = 2000
const props = defineProps<{t:(key:string,params?:Record<string,string>)=>string}>()
const notes = shallowRef<Note[]>()
const open = ref(''), draft = ref(''), name = ref('')
const busy = ref(false), error = ref('')
const lifetime = new AbortController()
onBeforeUnmount(()=>lifetime.abort())
// A kind the planner only learned about shows up once it has a note.
const shown = computed(()=>notes.value?.filter(item=>item.note) ?? [])

async function request(body?:Note):Promise<boolean> {
  if (busy.value) return false
  busy.value = true; error.value = ''
  try {
    const headers:Record<string,string> = {Accept:'application/json'}
    if (body) Object.assign(headers,{'Content-Type':'application/json','X-CSRF-Token':await (window as unknown as {appStorage:{csrfToken():Promise<string>}}).appStorage.csrfToken()})
    const response = await fetch('/planner-notes.php',{cache:'no-store',signal:lifetime.signal,headers,...(body && {method:'POST',body:JSON.stringify(body)})})
    const data = response.ok ? (await response.json())?.data : null
    if (!Array.isArray(data)) throw new Error('Notes unavailable')
    notes.value = data
    return true
  } catch { if (!lifetime.signal.aborted) error.value = props.t('That did not work. Try again.'); return false }
  finally { busy.value = false }
}
const load = (event:Event) => { if ((event.target as HTMLDetailsElement).open && !notes.value) void request() }
function edit(item:Note) { open.value = open.value===item.discipline ? '' : item.discipline; draft.value = item.note }
const save = async(discipline:string, note:string) => { if (await request({discipline,note:note.trim()})) open.value = '' }
async function add() {
  const discipline = name.value.trim().toLowerCase()
  if (!discipline) return
  const known = notes.value?.find(item=>item.discipline===discipline)
  if (!known) notes.value = [...notes.value ?? [],{discipline,note:' '}]
  else if (!known.note) notes.value = notes.value!.map(item=>item===known ? {...item,note:' '} : item)
  open.value = discipline; draft.value = known?.note ?? ''; name.value = ''
}
</script>

<template>
  <details id="plannerNotes" @toggle="load">
    <summary>{{t('How to handle kinds of todos')}}</summary>
    <p class="hint">{{t('Starting points for the planner. It follows them where they fit.')}}</p>
    <ul v-if="notes">
      <li v-for="item in shown" :key="item.discipline">
        <button type="button" class="name" :aria-expanded="open===item.discipline" @click="edit(item)"><span dir="auto" data-i18n-skip>{{item.discipline}}</span></button>
        <form v-if="open===item.discipline" @submit.prevent="save(item.discipline,draft)">
          <textarea v-model="draft" rows="4" :maxlength="MAX_NOTE" dir="auto" :aria-label="t('Note for {name}',{name:item.discipline})"></textarea>
          <div class="actions"><button type="submit" class="primary" :disabled="busy||!draft.trim()">{{t('Save')}}</button><button type="button" class="secondary" :disabled="busy" @click="save(item.discipline,'')">{{t('Remove')}}</button></div>
        </form>
      </li>
    </ul>
    <form v-if="notes" class="add" @submit.prevent="add">
      <input id="plannerNoteName" v-model="name" maxlength="60" dir="auto" autocomplete="off" :aria-label="t('Kind of todo')" :placeholder="t('For example, home repair')">
      <button type="submit" class="secondary" :disabled="busy||!name.trim()">{{t('Add')}}</button>
    </form>
    <p v-if="error" class="status error" role="alert">{{error}} <button v-if="!notes" type="button" class="secondary" @click="request()">{{t('Retry')}}</button></p>
  </details>
</template>

<style scoped>
details{margin-top:16px}
summary{cursor:pointer;font-size:13px;font-weight:600}
ul{list-style:none;margin:8px 0 0;padding:0}
li{border-top:1px solid var(--border)}
.name{display:block;width:100%;min-height:40px;padding:0;border:0;background:none;color:var(--text);font-size:13px;text-align:start;cursor:pointer}
.name span{display:inline-block}
.name span::first-letter{text-transform:uppercase}
textarea{display:block;width:100%;margin:0;padding:12px 14px;border:1px solid var(--border);border-radius:8px;background:transparent;color:var(--text);font:inherit;font-size:13px;line-height:1.5;resize:vertical}
textarea:focus-visible{outline:2px solid var(--accent);outline-offset:1px}
.actions{display:flex;gap:8px;margin:8px 0 16px}
.add{display:flex;gap:8px;margin-top:8px}
.add input{flex:1;min-width:0;margin:0}
.name:focus-visible{outline:2px solid var(--accent);outline-offset:2px}
</style>
