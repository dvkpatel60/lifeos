import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import TodoRoute from '../src/spa/TodoRoute.vue'
import DashboardWaiting from '../src/spa/DashboardWaiting.vue'
import AgentSettings from '../src/spa/AgentSettings.vue'
import { updateAi } from '../src/spa/workspace-ai'

vi.mock('../../public_html/todo/static/style.css?raw', () => ({default:''}))
vi.mock('../../public_html/assets/growth-model.js', () => ({dimensions:[]}))

const row = (fields={}) => ({todo_id:'one',state:'ready',purpose:'work',title:'File taxes',why:null,question:null,suggested_answer:null,agent:'Claude',claim_expires_at:null,stalled:false,updated_at:1,...fields})
const plan = {state:'proposed',estimate_minutes:null,lead_days:null,consequence:null,dimension_id:null,steps:[],sources:[],proposed_due:null,proposed_due_url:null,proposed_due_certainty:null}
let raw:string, revision:string, wrapper:VueWrapper, handoff:any, activity:any[], waiting:any[], agents:any[], posts:{url:string;body:any;token?:string}[], fail:boolean, copied:string
const tasks = () => JSON.parse(raw).tasks
const ok = (data:unknown) => ({ok:true,json:async()=>({data:structuredClone(data)})})
const server = vi.fn(async (url:string, options:RequestInit={}) => {
  const id = new URL(url,'http://test').searchParams.get('id')
  const method = options.method ?? 'GET'
  if (method!=='GET') {
    const body = options.body ? JSON.parse(String(options.body)) : undefined
    posts.push({url:method+' '+url,body,token:(options.headers as Record<string,string>)['X-CSRF-Token']})
    if (fail) return {ok:false,json:async()=>({})}
    if (url.startsWith('/agent-tokens.php')) return ok(method==='DELETE' ? {...agents.find(agent=>agent.id===id),revoked_at:2} : {id:'new',name:body.name,scopes:body.scopes,created_at:1,expires_at:Date.now()+1e9,last_used_at:null,revoked_at:null,token:'lifeos_agent_secret'})
    if (url.startsWith('/todo-plans.php')) return ok({...plan,...body})
    if (url.startsWith('/about-you.php')) return ok({health:{better:'',lines:[]}})
    if (body.action==='take_back') { handoff = null; waiting = waiting.filter(item=>item.todo_id!==id); return ok(null) }
    handoff = row({state:'ready',purpose:body.purpose ?? 'work'})
    return ok({handoff,activity})
  }
  if (url.startsWith('/agent-tokens.php')) return ok(agents)
  if (url.startsWith('/finance-analysis.php')) return new Promise<never>(()=>{})
  if (url.startsWith('/todo-plans.php')) return ok(id ? plan : {tasks:[]})
  return ok(id ? {handoff,activity} : waiting)
})
beforeEach(()=>{
  raw = JSON.stringify({tasks:[{id:'one',title:'File taxes',notes:'Ask Sam',due:'',priority:'none',listId:null,done:false,createdAt:1,updatedAt:1,completedAt:null,subtasks:[{id:'s',title:'Find forms',done:false}]}],lists:[],view:'inbox',sort:'smart'})
  revision = 'rev'; handoff = null; activity = []; waiting = []; agents = []; posts = []; fail = false; copied = ''; server.mockClear()
  localStorage.clear()
  vi.stubGlobal('appStorageReady',Promise.resolve())
  vi.stubGlobal('appStorage',{getItem:()=>raw,getRevision:()=>revision,csrfToken:async()=>'token',writeChecked:async(_:string,next:string,expected:string)=>{
    if (expected!==revision) throw Object.assign(new Error('Stale'),{stateConflict:true})
    raw = next; return revision += 'x'
  }})
  vi.stubGlobal('lifeOsI18n',{t:(message:string,params:Record<string,unknown>={})=>message.replace(/\{(\w+)\}/g,(_,token:string)=>String(params[token]??'')),number:String,locale:()=>'en-US'})
  vi.stubGlobal('lifeOsDates',{localDate:()=>new Date(2026,2,19,12)})
  vi.stubGlobal('lifeOsRecordUuid',()=>crypto.randomUUID())
  vi.stubGlobal('matchMedia',()=>({matches:false,addEventListener:vi.fn()}))
  vi.stubGlobal('confirm',()=>true)
  vi.stubGlobal('fetch',server)
  Object.defineProperty(navigator,'clipboard',{configurable:true,value:{writeText:async(text:string)=>{ copied = text }}})
})
afterEach(()=>{wrapper?.unmount();document.body.replaceChildren();vi.unstubAllGlobals()})
const settle = async () => { for (let i=0;i<4;i++) { await flushPromises(); await new Promise(resolve=>setTimeout(resolve,15)) } }
const open = async () => { wrapper = mount(TodoRoute,{props:{active:true,taskId:'one'},attachTo:document.body}); await settle() }
const press = async (label:string, scope='.handoff') => { await wrapper.findAll(scope+' button').find(item=>item.text()===label)!.trigger('click'); await settle() }
const handoffPosts = () => posts.filter(post=>post.url.includes('/todo-handoffs.php'))

describe('Handing off a todo',()=>{
  it('hands off and takes back without touching the todo',async()=>{
    await open()
    const before = raw
    await press('Hand off')
    expect(handoffPosts()).toEqual([{url:'POST /todo-handoffs.php?id=one',body:{action:'give',purpose:'work'},token:'token'}])
    expect(wrapper.get('.handoff').text()).toContain('Waiting for an agent to start.')
    await press('Take back')
    expect(wrapper.get('.handoff').text()).toContain('Hand off')
    expect(raw).toBe(before)
  })
  it('answers a question with one tap, or in your own words',async()=>{
    handoff = row({state:'needs_input',question:'Joint or single?',suggested_answer:'Joint'})
    await open()
    expect(wrapper.get('.question').text()).toContain('Claude asks')
    await press('Joint')
    expect(handoffPosts()[0].body).toEqual({action:'answer',answer:'Joint'})
    handoff = row({state:'needs_input',question:'Which year?',suggested_answer:'2026'})
    window.dispatchEvent(new Event('focus')); await settle()
    await wrapper.get('#handoffAnswer').setValue(' 2025 '); await wrapper.get('.handoff-reply').trigger('submit'); await settle()
    expect(handoffPosts()[1].body).toEqual({action:'answer',answer:'2025'})
  })
  it('keeps the answer after a failure',async()=>{
    handoff = row({state:'needs_input',question:'Which year?',suggested_answer:'2026'}); fail = true
    await open()
    await wrapper.get('#handoffAnswer').setValue('2025'); await wrapper.get('.handoff-reply').trigger('submit'); await settle()
    expect(wrapper.get('.handoff [role=alert]').text()).toContain('not saved')
    expect((wrapper.get('#handoffAnswer').element as HTMLInputElement).value).toBe('2025')
  })
  it('completes only when the user approves',async()=>{
    handoff = row({state:'done'}); activity = [{author:'agent',agent_name:'Claude',kind:'report',content:'Filed online.',created_at:1}]
    await open()
    expect(wrapper.get('.finished').text()).toContain('Filed online.')
    expect(tasks()[0].done).toBe(false)
    await press('Approve and complete')
    expect(tasks()[0].done).toBe(true)
  })
  it('closes a finished plan once it is accepted, and never offers to complete the task',async()=>{
    handoff = row({state:'done',purpose:'plan'})
    await open()
    expect(wrapper.get('.finished').text()).not.toContain('Approve and complete')
    await press('Accept plan','.plan')
    expect(handoffPosts().map(post=>post.body.action)).toEqual(['take_back'])
    expect(tasks()[0].done).toBe(false)
  })
  it('plans with one click while the planner is on',async()=>{
    updateAi({features:{planner:{enabled:true,model:'m'}}} as any)
    try {
      await open()
      expect(wrapper.get('.handoff summary').text()).toBe('Other help')
      await press('Plan it')
      expect(handoffPosts()).toMatchObject([{body:{action:'give',purpose:'plan'}}])
      expect(wrapper.get('.handoff-status').text()).toContain('The planner will start on it shortly.')
    } finally { updateAi(undefined) }
  })
  it('copies a brief for assistants without a connection',async()=>{
    activity = [{author:'user',agent_name:null,kind:'answer',content:'Joint',created_at:1}]
    await open()
    await press('Copy brief')
    for (const part of ['File taxes','Ask Sam','- Find forms','- Joint']) expect(copied).toContain(part)
  })
  it('saves a quick task first, then asks for a plan',async()=>{
    await open()
    await wrapper.get('#quickTitle').setValue('Renew passport'); await wrapper.get('#planIt').trigger('click'); await settle()
    const added = tasks().find((task:any)=>task.title==='Renew passport')
    expect(handoffPosts()).toMatchObject([{url:'POST /todo-handoffs.php?id='+added.id,body:{action:'give',purpose:'plan'}}])
    fail = true
    await wrapper.get('#quickTitle').setValue('Second'); await wrapper.get('#planIt').trigger('click'); await settle()
    expect(tasks().some((task:any)=>task.title==='Second')).toBe(true)
    expect(wrapper.get('#toast').text()).toContain('not requested')
  })
})

describe('Waiting on you',()=>{
  const show = async () => { wrapper = mount(DashboardWaiting,{props:{active:true},attachTo:document.body}); await settle() }
  it('is hidden when nothing waits',async()=>{ await show(); expect(wrapper.find('section').exists()).toBe(false) })
  it('answers with the suggestion and links to finished work',async()=>{
    waiting = [row({state:'needs_input',question:'Joint?',suggested_answer:'Yes'}),row({todo_id:'two',state:'done',title:'Compare'})]
    await show()
    expect(wrapper.findAll('li')[1].get('.waiting-actions a').attributes('href')).toBe('#todo?task=two')
    await wrapper.get('.main').trigger('click'); await settle()
    expect(posts[0].body).toEqual({action:'answer',answer:'Yes'})
  })
  it('adds a suggestion once, even when the last part fails',async()=>{
    waiting = [row({todo_id:'idea',state:'suggested',title:'Renew passport',why:'Expires in March'})]
    await show(); fail = true
    await press('Add to Todo','.waiting')
    expect(wrapper.text()).toContain('not saved'); fail = false
    await press('Add to Todo','.waiting')
    expect(tasks().filter((task:any)=>task.id==='idea')).toMatchObject([{title:'Renew passport',notes:'Expires in March',done:false}])
    expect(wrapper.find('section').exists()).toBe(false)
  })
})

describe('Agents in Settings',()=>{
  const t = (key:string,params:Record<string,string>={}) => key.replace(/\{(\w+)\}/g,(_,token:string)=>params[token]??'')
  const show = async () => { wrapper = mount(AgentSettings,{props:{t},attachTo:document.body}); await settle() }
  it('shows a new token once',async()=>{
    await show()
    await wrapper.get('#agentName').setValue('Codex'); await wrapper.get('#agentAccess').setValue('read'); await wrapper.get('form').trigger('submit'); await settle()
    expect(posts[0]).toMatchObject({token:'token',body:{name:'Codex',scopes:['todos:read'],expires_in_days:90}})
    await press('Copy token','.token'); expect(copied).toBe('lifeos_agent_secret')
    await press('Done','.token')
    expect(wrapper.html()).not.toContain('lifeos_agent_secret')
    expect(wrapper.get('.agents').text()).toContain('Codex')
  })
  it('lists working agents only and revokes one',async()=>{
    const agent = {id:'a',name:'Claude',scopes:['todos:read','todos:agent'],created_at:1,expires_at:Date.now()+1e9,last_used_at:null,revoked_at:null}
    agents = [agent,{...agent,id:'b',name:'Old',revoked_at:5},{...agent,id:'c',name:'Expired',expires_at:5}]
    await show()
    expect(wrapper.findAll('.agents li')).toHaveLength(1)
    await wrapper.get('.agents button').trigger('click'); await settle()
    expect(posts[0].url).toBe('DELETE /agent-tokens.php?id=a')
    expect(wrapper.find('.agents').exists()).toBe(false)
  })
})
