import { afterEach, expect, it, vi } from 'vitest'
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import AiSwitcher from '../src/spa/AiSwitcher.vue'
import { updateAi, type AiConfig } from '../src/spa/workspace-ai'

const claude={provider:'anthropic',model:'claude-test',baseUrl:'',hasKey:true}
const router={provider:'openai_compatible',model:'vendor/paid',baseUrl:'https://openrouter.ai/api/v1',hasKey:true}
const same={...claude,connection:1,custom:false}
const base:AiConfig={...claude,csrf:'token',providers:[{id:'anthropic',name:'Claude'}],
  connections:[{id:1,active:true,...claude},{id:2,active:false,...router}],features:{chat:same,mail:same,finance:same}}
const using=(model:string):AiConfig=>({...base,features:{...base.features!,chat:{...router,model,connection:2,custom:true}}})
let view:VueWrapper|undefined
afterEach(()=>{view?.unmount();view=undefined;updateAi();vi.unstubAllGlobals()})

function open(config:AiConfig,...answers:{ok?:boolean;data:object}[]){
  updateAi(config)
  const fetch=vi.fn(async(_url:string,_init:RequestInit)=>{const {ok=true,data}=answers.shift()!;return {ok,json:async()=>data}})
  vi.stubGlobal('fetch',fetch)
  view=mount(AiSwitcher,{attachTo:document.body,props:{feature:'chat',t:(s:string,args:Record<string,string>={})=>s.replace(/\{(\w+)\}/g,(all,k)=>args[k]??all)}})
  return {view,bodies:()=>fetch.mock.calls.map(call=>JSON.parse(String(call[1].body)))}
}

it('changes one feature to another provider and model, applying each pick at once',async()=>{
  const {view,bodies}=open(base,{data:using('vendor/paid')},{data:{models:[{id:'vendor/paid',name:'Paid'},{id:'vendor/x:free',name:'X',free:true}]}},{data:using('vendor/x:free')})
  expect(view.get('summary').text()).toContain('claude-test')
  expect(view.get('option').text()).toBe('Same as Settings (Claude)')
  expect(view.find('input').exists()).toBe(false)
  await view.get('select').setValue('2')
  await flushPromises()
  await view.findAll('[role=option]')[1].trigger('click')
  await flushPromises()
  expect(bodies()).toEqual([
    {action:'choose',feature:'chat',id:2,model:'vendor/paid'},
    {action:'models',provider:'openai_compatible',baseUrl:router.baseUrl,key:''},
    {action:'choose',feature:'chat',id:2,model:'vendor/x:free'},
  ])
  expect(view.get('summary').text()).toContain('vendor/x:free')
  expect(view.emitted('changed')).toHaveLength(2)
  expect(document.activeElement).toBe(view.get('summary').element)
})

it('returns to the Settings choice',async()=>{
  const {view,bodies}=open(using('vendor/x:free'),{data:base})
  await view.get('select').setValue('')
  await flushPromises()
  expect(bodies()).toEqual([{action:'choose',feature:'chat',id:null,model:''}])
  expect(view.get('summary').text()).toContain('claude-test')
})

it('keeps the previous choice and explains a failed change',async()=>{
  const {view}=open(base,{ok:false,data:{}})
  await view.get('select').setValue('2')
  await flushPromises()
  expect((view.get('select').element as HTMLSelectElement).value).toBe('')
  expect(view.get('[role=status]').text()).toContain('Could not update AI settings.')
})

it('stays hidden until a provider is connected',()=>{
  const {view}=open({...base,connections:[]})
  expect(view.find('details').exists()).toBe(false)
})
