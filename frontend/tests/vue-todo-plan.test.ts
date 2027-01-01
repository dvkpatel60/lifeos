import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import TodoRoute from '../src/spa/TodoRoute.vue'
import type { Todo } from '../src/spa/todo-model'

vi.mock('../../public_html/todo/static/style.css?raw', () => ({default:''}))
vi.mock('../../public_html/assets/growth-model.js', () => ({dimensions:[{id:'health',name:'Health',color:'#39e6ad'}]}))

const step = (id:string,fields={}) => ({id,action:'Step '+id,minutes:10,payoff:'',watch_out:'',done_when:'',route:null,...fields})
const empty = {state:'none',estimate_minutes:null,lead_days:null,consequence:null,dimension_id:null,steps:[],sources:[],proposed_due:null,proposed_due_url:null,proposed_due_certainty:null}
const proposal = {...empty,state:'proposed',steps:[step('s1',{payoff:'Ready to file',route:'you'}),step('s2')]}
let raw:string, revision:string, wrapper:VueWrapper, plans:Record<string,any>, patches:{id:string;body:any;token:string}[], failPatch:number, conflict:boolean
const data = ():Todo => JSON.parse(raw)
const write = vi.fn(async (_:string, next:string, expected:string|null) => {
  if (conflict || revision!==expected) throw Object.assign(new Error('Stale'),{stateConflict:true})
  raw=next; revision+='x'
  return revision
})
const server = vi.fn(async (url:string, options:RequestInit={}) => {
  const id = new URL(url,'http://test').searchParams.get('id')
  if (!id) return {ok:true,json:async()=>({data:{tasks:[]}})}
  if (!data().tasks.some(task=>task.id===id)) return {ok:false,json:async()=>({})}
  if (options.method==='PATCH') {
    const body = JSON.parse(String(options.body))
    patches.push({id,body,token:(options.headers as Record<string,string>)['X-CSRF-Token']})
    if (failPatch-->0) return {ok:false,json:async()=>({})}
    plans[id] = {...(plans[id]??empty),...body}
  }
  return {ok:true,json:async()=>({data:structuredClone(plans[id]??empty)})}
})
beforeEach(()=>{
  raw=JSON.stringify({tasks:[{id:'one',title:'File taxes',notes:'',due:'',priority:'none',listId:null,done:false,createdAt:1,updatedAt:1,completedAt:null,subtasks:[]}],lists:[],view:'inbox',sort:'smart'})
  revision='rev'; plans={}; patches=[]; failPatch=0; conflict=false; write.mockClear(); server.mockClear()
  localStorage.clear()
  vi.stubGlobal('appStorageReady',Promise.resolve())
  vi.stubGlobal('appStorage',{getItem:()=>raw,getRevision:()=>revision,writeChecked:write,csrfToken:async()=>'token'})
  vi.stubGlobal('lifeOsI18n',{t:(message:string,params:Record<string,unknown>={})=>message.replace(/\{(\w+)\}/g,(_,token:string)=>String(params[token]??'')),number:String,locale:()=>'en-US'})
  vi.stubGlobal('lifeOsDates',{localDate:()=>new Date(2026,2,19,12)})
  vi.stubGlobal('lifeOsRecordUuid',()=>crypto.randomUUID())
  vi.stubGlobal('matchMedia',()=>({matches:false,addEventListener:vi.fn()}))
  vi.stubGlobal('fetch',server)
})
afterEach(()=>{wrapper?.unmount();document.body.replaceChildren();vi.unstubAllGlobals()})
const settle = async () => { for (let i=0;i<4;i++) { await flushPromises(); await new Promise(resolve=>setTimeout(resolve,15)) } }
async function open() {
  wrapper=mount(TodoRoute,{props:{active:true,taskId:'one'},attachTo:document.body})
  await settle()
}
const button = (label:string) => wrapper.findAll('.plan button').find(item=>item.text()===label)!
const press = async (label:string) => { await button(label).trigger('click'); await settle() }

describe('Plan panel',()=>{
  it('saves inputs without touching the todo document',async()=>{
    await open()
    expect(wrapper.find('.plan-next').exists()).toBe(false)
    await wrapper.get('#planEstimate').setValue('240'); await wrapper.get('#planEstimate').trigger('change')
    await wrapper.get('#planConsequence').setValue('3'); await wrapper.get('#planDimension').setValue('health')
    await settle()
    expect(Object.assign({},...patches.map(item=>item.body))).toEqual({estimate_minutes:240,consequence:3,dimension_id:'health'})
    expect(patches.every(item=>item.token==='token')).toBe(true)
    await wrapper.get('#planEstimate').setValue(''); await wrapper.get('#planEstimate').trigger('change'); await settle()
    expect(patches.at(-1)?.body).toEqual({estimate_minutes:null})
    expect(write).not.toHaveBeenCalled()
  })
  it('keeps a half-typed number while another field saves',async()=>{
    await open()
    await wrapper.get('#planEstimate').setValue('60'); await wrapper.get('#planEstimate').trigger('change')
    await wrapper.get('#planLead').setValue('14'); await settle()
    expect((wrapper.get('#planLead').element as HTMLInputElement).value).toBe('14')
    await wrapper.get('#planLead').trigger('change'); await settle()
    expect(plans.one).toMatchObject({estimate_minutes:60,lead_days:14})
  })
  it('accepts steps as subtasks with the same IDs',async()=>{
    plans.one=proposal
    await open()
    expect(wrapper.get('.plan-state').text()).toBe('Proposal')
    expect(wrapper.get('.plan-next').text()).toContain('Ready to file')
    expect(wrapper.get('.plan:not(.handoff) .plan-later summary').text()).toBe('1 later step')
    await press('Accept plan')
    expect(data().tasks[0].subtasks).toEqual([{id:'s1',title:'Step s1',done:false},{id:'s2',title:'Step s2',done:false}])
    expect(patches.map(item=>item.body)).toEqual([{state:'accepted'}])
    expect(button('Accept plan')).toBeUndefined()
    await wrapper.get('[data-sub="s1"] input[type=checkbox]').setValue(true); await settle()
    expect(wrapper.get('.plan-next strong').text()).toBe('Step s2')
    await wrapper.get('[data-sub="s2"] input[type=checkbox]').setValue(true); await settle()
    expect(wrapper.get('[aria-labelledby=planHeading]').text()).toContain('Every step is done.')
  })
  it('can accept again after a failure without adding steps twice',async()=>{
    plans.one=proposal; failPatch=1
    await open()
    await press('Accept plan')
    expect(wrapper.get('.plan [role=alert]').text()).toContain('not accepted')
    expect(data().tasks[0].subtasks).toHaveLength(2)
    await press('Accept plan')
    expect(data().tasks[0].subtasks).toHaveLength(2)
    expect(plans.one.state).toBe('accepted')
    expect(wrapper.find('.plan [role=alert]').exists()).toBe(false)
  })
  it('does not accept on the server when the subtasks were not saved',async()=>{
    plans.one=proposal; conflict=true
    await open()
    await press('Accept plan')
    expect(patches).toEqual([])
    expect(wrapper.get('.plan [role=alert]').text()).toContain('not accepted')
  })
  it('edits, dismisses and brings back a proposal',async()=>{
    plans.one=proposal
    await open()
    await press('Edit')
    await wrapper.get('.plan-edit-row input').setValue('Find slips')
    await wrapper.findAll('.plan-edit-row')[1].get('button').trigger('click')
    await wrapper.get('.plan-edit').trigger('submit'); await settle()
    expect(patches[0].body.steps).toEqual([{...proposal.steps[0],action:'Find slips'}])
    expect(wrapper.get('.plan-next strong').text()).toBe('Find slips')
    await press('Dismiss')
    expect(wrapper.find('.plan-next').exists()).toBe(false)
    expect(data().tasks[0].subtasks).toEqual([])
    await press('Show it again')
    expect(wrapper.find('.plan-next').exists()).toBe(true)
  })
  it('forgets a failed edit once it is cancelled',async()=>{
    plans.one=proposal; failPatch=1
    await open()
    await press('Edit')
    await wrapper.get('.plan-edit-row input').setValue('Wrong')
    await wrapper.get('.plan-edit').trigger('submit'); await settle()
    expect(wrapper.find('.plan-edit').exists()).toBe(true)
    await press('Cancel')
    await wrapper.get('#planLead').setValue('3'); await wrapper.get('#planLead').trigger('change'); await settle()
    expect(patches.at(-1)?.body).toEqual({lead_days:3})
  })
  it('keeps the plan when a todo is deleted and restored',async()=>{
    plans.one=proposal
    await open()
    await wrapper.get('#deleteTask').trigger('click'); await settle()
    expect(wrapper.find('.plan').exists()).toBe(false)
    await wrapper.get('#toast button').trigger('click'); await settle()
    expect(wrapper.get('.plan-next strong').text()).toBe('Step s1')
  })
  it('shows a plan that arrives while the user types, without a save conflict',async()=>{
    await open()
    await wrapper.get('#detailNotes').setValue('My own notes')
    plans.one=proposal
    await new Promise(resolve=>setTimeout(resolve,350)); await settle()
    window.dispatchEvent(new Event('focus')); await settle()
    expect(wrapper.find('.plan-next').exists()).toBe(true)
    expect(data().tasks[0].notes).toBe('My own notes')
    expect(wrapper.get('#saveStatus').attributes('data-state')).toBe('saved')
  })
  it('uses a suggested date only after a click, and opens only web links',async()=>{
    plans.one={...proposal,proposed_due:'2026-04-30',proposed_due_url:'javascript:alert(1)',proposed_due_certainty:'official',
      sources:[{id:'x',url:'https://example.org/',title:'Dates',claim:'',checked_at:Date.now()}]}
    await open()
    expect(data().tasks[0].due).toBe('')
    expect(wrapper.find('.plan-due a').exists()).toBe(false)
    expect(wrapper.get('.plan-sources').text()).toContain('checked today')
    await press('Use this date')
    expect(data().tasks[0].due).toBe('2026-04-30')
    expect(wrapper.find('.plan-due').exists()).toBe(false)
  })
  it('keeps a failed change and can send it again',async()=>{
    failPatch=1
    await open()
    await wrapper.get('#planLead').setValue('21'); await wrapper.get('#planLead').trigger('change'); await settle()
    expect(wrapper.get('.plan [role=alert]').text()).toContain('not saved')
    await press('Retry')
    expect(plans.one.lead_days).toBe(21)
    expect(wrapper.find('.plan [role=alert]').exists()).toBe(false)
  })
})
