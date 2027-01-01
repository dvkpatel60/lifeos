import { afterEach, beforeEach, expect, it, vi } from 'vitest'
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import AiSettings from '../src/spa/AiSettings.vue'
import { aiConfig, updateAi } from '../src/spa/workspace-ai'

const providers=[
  {id:'anthropic',name:'Anthropic (Claude)'},{id:'openai',name:'OpenAI'},
  {id:'gemini',name:'Google Gemini'},{id:'openai_compatible',name:'OpenAI-compatible'},
]
const router='https://openrouter.ai/api/v1'
const empty={csrf:'test',provider:'',model:'',baseUrl:'',hasKey:false,providers,connections:[]}
const claudeRow={id:1,active:true,provider:'anthropic',model:'claude-test',baseUrl:'',hasKey:true}
const routerRow={id:2,active:false,provider:'openai_compatible',model:'vendor/paid',baseUrl:router,hasKey:true}
const both={...empty,...claudeRow,connections:[claudeRow,routerRow]}
const switched={...empty,...routerRow,connections:[{...claudeRow,active:false},{...routerRow,active:true}]}
let view:VueWrapper|undefined
beforeEach(()=>updateAi())
afterEach(()=>{view?.unmount();view=undefined;updateAi();vi.unstubAllGlobals()})

async function open(...responses:object[]){
  const fetch=vi.fn(async (_url:string,_init:RequestInit)=>({ok:true,json:async()=>responses.shift()}))
  vi.stubGlobal('fetch',fetch)
  view=mount(AiSettings,{attachTo:document.body,props:{t:(s:string,args:Record<string,string>={})=>s.replace(/\{(\w+)\}/g,(all,k)=>args[k]??all)}})
  await flushPromises()
  const button=(label:string)=>view!.findAll('button').find(b=>b.text().startsWith(label))!
  const sent=()=>JSON.parse(String(fetch.mock.calls.at(-1)![1].body))
  return {view,button,sent}
}

it('offers every provider and shows the address only for compatible ones',async()=>{
  const {view}=await open(empty)
  const values=view.findAll('#wsAiProvider option').map(o=>o.attributes('value'))
  expect(values).toEqual(['','anthropic','openai','gemini','openrouter','openai_compatible'])
  for(const id of values.slice(1)){
    await view.get('#wsAiProvider').setValue(id)
    expect(view.find('input[type=url]').exists()).toBe(id==='openai_compatible')
  }
})

it('lists connected providers, marks the one in use and switches on request',async()=>{
  const {view,sent}=await open(both,switched)
  const rows=()=>view.findAll('.connections li').map(li=>li.text())
  expect(rows()[0]).toMatch(/Anthropic \(Claude\).*Default.*claude-test/)
  expect(rows()[1]).toMatch(/OpenRouter.*vendor\/paid/)
  expect(view.find('#wsAiKey').exists()).toBe(false)
  await view.get('button[aria-label="Make OpenRouter the default"]').trigger('click')
  await flushPromises()
  expect(sent()).toEqual({action:'use',id:2})
  expect(aiConfig.value?.model).toBe('vendor/paid')
  expect(view.get('[role=status]').text()).toBe('Now using OpenRouter.')
})

it('picks a free OpenRouter model from a single list',async()=>{
  const models=[{id:'vendor/paid',name:'Paid',free:false},{id:'vendor/gem:free',name:'Gem (free)',free:true},{id:'vendor/llama:free',name:'Llama (free)',free:true}]
  const {view,button,sent}=await open(empty,{models},switched)
  await view.get('#wsAiProvider').setValue('openrouter')
  await view.get('#wsAiKey').setValue('new-key')
  await button('Fetch models').trigger('click')
  await flushPromises()
  expect(sent()).toMatchObject({action:'models',provider:'openai_compatible',baseUrl:router})
  const shown=()=>view.findAll('[role=option]').map(o=>o.get('small').text())
  expect(view.findAll('select')).toHaveLength(1)
  expect(view.find('datalist').exists()).toBe(false)
  expect(shown()).toHaveLength(3)
  await view.get('#wsAiModelFree').setValue(true)
  expect(shown()).toEqual(['vendor/gem:free','vendor/llama:free'])
  const model=view.get('#wsAiModel')
  await model.setValue('llama')
  expect(shown()).toEqual(['vendor/llama:free'])
  await model.trigger('keydown',{key:'ArrowDown'})
  await model.trigger('keydown',{key:'Enter'})
  expect((model.element as HTMLInputElement).value).toBe('vendor/llama:free')
  expect(model.attributes('aria-expanded')).toBe('false')
  await button('Save and use').trigger('click')
  await flushPromises()
  expect(sent()).toEqual({action:'save',provider:'openai_compatible',model:'vendor/llama:free',baseUrl:router,key:'new-key'})
})

it('keeps a saved key when only the model changes and never displays it',async()=>{
  const {view,button,sent}=await open(both,both)
  await view.get('button[aria-label^="Edit Anthropic"]').trigger('click')
  expect((view.get('#wsAiKey').element as HTMLInputElement).value).toBe('')
  expect((view.get('#wsAiModel').element as HTMLInputElement).value).toBe('claude-test')
  expect(view.text()).toContain('saved · leave blank to keep')
  await view.get('#wsAiModel').setValue('claude-next')
  await button('Save and use').trigger('click')
  await flushPromises()
  expect(sent()).toEqual({action:'save',provider:'anthropic',model:'claude-next',baseUrl:'',key:''})
})

it('requires a key for a provider or address that has none saved',async()=>{
  const {view,button}=await open(both)
  await button('+ Add provider').trigger('click')
  await view.get('#wsAiProvider').setValue('openai')
  await view.get('#wsAiModel').setValue('gpt-test')
  expect(view.text()).not.toContain('saved · leave blank to keep')
  expect(button('Save and use').attributes('disabled')).toBeDefined()
  await view.get('#wsAiKey').setValue('new-key')
  expect(button('Save and use').attributes('disabled')).toBeUndefined()
  await view.get('#wsAiProvider').setValue('openai_compatible')
  await view.get('input[type=url]').setValue('https://two.example.org/v1')
  await view.get('#wsAiModel').setValue('m')
  expect(button('Save and use').attributes('disabled')).toBeDefined()
})

it('allows a local model server without a key',async()=>{
  const {view,button}=await open(empty)
  await view.get('#wsAiProvider').setValue('openai_compatible')
  await view.get('input[type=url]').setValue('http://localhost:11434/v1')
  await view.get('#wsAiModel').setValue('llama')
  expect(view.text()).toContain('optional for local servers')
  expect(button('Save and use').attributes('disabled')).toBeUndefined()
})

it('removes a provider only after confirmation, and says when none is in use',async()=>{
  const confirm=vi.fn(()=>false)
  const {view,sent}=await open(both,{...empty,connections:[routerRow]})
  vi.stubGlobal('confirm',confirm)
  const remove=view.get('button[aria-label^="Remove Anthropic"]')
  await remove.trigger('click')
  expect(sent).toThrow()
  confirm.mockReturnValue(true)
  await remove.trigger('click')
  await flushPromises()
  expect(sent()).toEqual({action:'remove',id:1})
  expect(aiConfig.value?.model).toBe('')
  expect(view.text()).toContain('No default provider is chosen.')
})
