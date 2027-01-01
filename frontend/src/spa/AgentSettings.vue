<script setup lang="ts">
import { computed, nextTick, onMounted, ref, shallowRef } from 'vue'
import FinanceIcon from './FinanceIcon.vue'

const props = withDefaults(defineProps<{t:(s:string,args?:Record<string,string>)=>string; number?:(n:number)=>string}>(),{number:String})
type Agent = {id:string; name:string; scopes:string[]; created_at:number; expires_at:number; last_used_at:number|null; revoked_at:number|null}
const browser = window as unknown as {appStorage:{csrfToken():Promise<string>}; lifeOsI18n:{locale():string}}
const agents = shallowRef<Agent[]>([])
const loaded = ref(false), busy = ref(false), error = ref(''), copied = ref('')
const name = ref(''), access = ref<'work'|'read'|'plan'>('work'), days = ref(90)
/** Shown once: the server keeps only a hash of it. */
const created = ref<{name:string; token:string}|null>(null)
const tokenField = ref<HTMLInputElement>()
const SCOPES = {read:['todos:read'],work:['todos:read','todos:agent'],plan:['todos:read','todos:agent','ai:plan']}
const can = (agent:Agent) => agent.scopes.includes('ai:plan') ? 'Can plan with your AI' : agent.scopes.includes('todos:agent') ? 'Can read and work' : 'Can only read'
// Revoked and expired agents can do nothing anymore, so they need no row.
const active = computed(()=>agents.value.filter(agent=>!agent.revoked_at && agent.expires_at>Date.now()))
const date = (time:number) => new Date(time).toLocaleDateString(browser.lifeOsI18n.locale(),{year:'numeric',month:'short',day:'numeric'})
const setup = computed(()=>JSON.stringify({mcpServers:{'lifeos-agent':{command:'node',args:['/path/to/lifeos/mcp/src/index.js'],
  env:{LIFEOS_BASE_URL:location.origin,LIFEOS_API_TOKEN:created.value?.token}}}},null,2))

async function request<T>(method:string, id='', body?:object):Promise<T> {
  const headers:Record<string,string> = {Accept:'application/json'}
  if (method!=='GET') headers['X-CSRF-Token'] = await browser.appStorage.csrfToken()
  if (body) headers['Content-Type'] = 'application/json'
  const response = await fetch('/agent-tokens.php'+(id && '?id='+encodeURIComponent(id)),{method,headers,cache:'no-store',...(body && {body:JSON.stringify(body)})})
  const result = response.ok ? await response.json() : null
  if (!result?.data) throw new Error('Agents unavailable')
  return result.data
}
async function run(message:string, work:()=>Promise<void>) {
  if (busy.value) return
  busy.value = true; error.value = ''
  try { await work() } catch { error.value = props.t(message) } finally { busy.value = false }
}
const load = () => run('Could not load agents.',async()=>{ agents.value = await request<Agent[]>('GET'); loaded.value = true })
const create = () => run('Could not add the agent.',async()=>{
  const {token,...agent} = await request<Agent&{token:string}>('POST','',{name:name.value.trim(),expires_in_days:days.value,scopes:SCOPES[access.value]})
  agents.value = [agent,...agents.value]
  created.value = {name:agent.name,token}; copied.value = ''; name.value = ''
  void nextTick(()=>tokenField.value?.focus())
})
function revoke(agent:Agent) {
  if (!confirm(props.t('Revoke {name}? It loses access right away.',{name:agent.name}))) return
  void run('Could not revoke the agent.',async()=>{
    const revoked = await request<Agent>('DELETE',agent.id)
    agents.value = agents.value.map(item=>item.id===revoked.id?revoked:item)
  })
}
async function copy(text:string, done:string) {
  try { await navigator.clipboard.writeText(text); copied.value = props.t(done) }
  catch { copied.value = props.t('Your browser did not allow copying. Select the text and copy it yourself.') }
}
onMounted(load)
</script>

<template>
  <section class="settings-card" id="agents" aria-labelledby="agentsTitle">
    <header class="section-heading">
      <span class="section-number"><FinanceIcon glyph="spark" :size="20"/></span>
      <div><h2 id="agentsTitle">{{t('Agents')}}</h2>
      <p>{{t('Let an assistant such as Claude Code or Codex work on the todos you hand off.')}}</p></div>
    </header>
    <p class="hint">{{t('Each agent gets its own token. It can read your open todos, including their notes and plans, and nothing else in LifeOS. It can never complete a todo.')}}</p>

    <ul v-if="active.length" class="agents" :aria-label="t('Connected agents')">
      <li v-for="agent in active" :key="agent.id">
        <div><strong><bdi data-i18n-skip>{{agent.name}}</bdi></strong>
          <small>{{t(can(agent))}} · {{agent.last_used_at ? t('Last used {date}',{date:date(agent.last_used_at)}) : t('Never used')}} · {{t('Expires {date}',{date:date(agent.expires_at)})}}</small></div>
        <button type="button" class="secondary" :disabled="busy" :aria-label="t('Revoke {name}',{name:agent.name})" @click="revoke(agent)">{{t('Revoke')}}</button>
      </li>
    </ul>
    <p v-else-if="loaded" class="hint">{{t('No agents are connected.')}}</p>

    <div v-if="created" class="token" role="group" :aria-label="t('Token for {name}',{name:created.name})">
      <label for="agentToken">{{t('Token for {name}',{name:created.name})}}</label>
      <input id="agentToken" ref="tokenField" :value="created.token" readonly dir="ltr" spellcheck="false" @focus="tokenField?.select()">
      <p class="hint">{{t('Copy it now. LifeOS keeps no copy and cannot show it again.')}}</p>
      <details><summary>{{t('Setup for an MCP client')}}</summary><pre dir="ltr" data-i18n-skip>{{setup}}</pre></details>
      <div class="token-actions">
        <button type="button" class="primary" @click="copy(created.token,'Token copied.')">{{t('Copy token')}}</button>
        <button type="button" class="secondary" @click="copy(setup,'Setup copied.')">{{t('Copy setup')}}</button>
        <button type="button" class="secondary" @click="created=null">{{t('Done')}}</button>
      </div>
      <p class="status" role="status">{{copied}}</p>
    </div>
    <form v-else-if="loaded" @submit.prevent="create">
      <label for="agentName">{{t('Agent name')}}</label>
      <input id="agentName" v-model="name" maxlength="100" required autocomplete="off" :placeholder="t('For example, Claude on my laptop')">
      <div class="form-grid">
        <div><label for="agentAccess">{{t('Access')}}</label><select id="agentAccess" v-model="access"><option value="work">{{t('Read and work on todos')}}</option><option value="read">{{t('Only read todos')}}</option><option value="plan">{{t('Plan with your AI (for the planner)')}}</option></select></div>
        <div><label for="agentDays">{{t('Expires after')}}</label><select id="agentDays" v-model.number="days"><option v-for="count in [30,90,365]" :key="count" :value="count">{{t('{count} days',{count:number(count)})}}</option></select></div>
      </div>
      <p v-if="access==='plan'" class="hint">{{t('Only for the planner. It can use the AI provider and the monthly limit you choose under Planner.')}}</p>
      <div class="form-footer"><p></p><button type="submit" class="primary" :disabled="busy||!name.trim()">{{t('Add agent')}}</button></div>
    </form>
    <p v-if="error" class="status error" role="alert">{{error}}</p>
    <button v-if="!loaded&&!busy" type="button" class="secondary" @click="load">{{t('Retry')}}</button>
  </section>
</template>

<style scoped>
.form-grid select{margin-top:0}
.agents{list-style:none;margin:16px 0 0;padding:0}
.agents li{display:flex;align-items:center;justify-content:space-between;gap:16px;padding:16px 0;border-top:1px solid var(--border)}
.agents li>div{min-width:0}
.agents strong{display:block;color:var(--text);font-size:13px;font-weight:600;overflow-wrap:anywhere}
.agents small{display:block;margin-top:4px;color:var(--text-tertiary);font-size:12px;line-height:1.5}
.token{margin-top:16px;padding:16px;border:1px solid var(--accent);border-radius:12px}
.token label{margin-top:0}
.token input{font-family:ui-monospace,monospace}
.token summary{cursor:pointer;font-size:13px;font-weight:600}
.token pre{margin:8px 0 0;padding:12px;overflow-x:auto;border-radius:8px;background:var(--surface-2,transparent);font-size:12px;line-height:1.5}
.token-actions{display:flex;flex-wrap:wrap;gap:8px;margin-top:16px}
</style>
