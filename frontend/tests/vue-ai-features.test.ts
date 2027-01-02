import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import AiFeatures from '../src/spa/AiFeatures.vue'
import AiSettings from '../src/spa/AiSettings.vue'
import { OPENROUTER, featureOn, updateAi } from '../src/spa/workspace-ai'

const t = (key:string,params:Record<string,string>={}) => key.replace(/\{(\w+)\}/g,(_,token:string)=>params[token]??'')
const router = {id:1,provider:'openai_compatible',baseUrl:OPENROUTER,model:'vendor/model',hasKey:true,active:true,limit:10,spent:1.2}
const gemini = {id:2,provider:'gemini',baseUrl:'',model:'gem',hasKey:true,active:false,limit:null,spent:0}
const use = (connection:typeof router|typeof gemini,change={}) => ({connection:connection.id,custom:false,provider:connection.provider,baseUrl:connection.baseUrl,model:connection.model,hasKey:true,enabled:true,limit:null,spent:0,limited:false,price:null,state:'ready',...change})
let wrapper:VueWrapper, config:any, posts:any[], refusal:string
beforeEach(()=>{
  posts = []; refusal = ''
  config = {csrf:'token',provider:router.provider,baseUrl:OPENROUTER,model:router.model,hasKey:true,providers:[{id:'gemini',name:'Google Gemini'}],connections:[router,gemini],planner:{research:true,region:''},
    features:{chat:use(router,{spent:0.5}),mail:use(gemini,{custom:true}),finance:use(router,{enabled:false,state:'off'}),planner:use(router,{enabled:false,limit:5,limited:true,state:'off'})}}
  Object.assign(window,{lifeOsI18n:{locale:()=>'en-CA'}})
  vi.stubGlobal('fetch',vi.fn(async(_url:string,options:RequestInit={})=>{
    if (options.method!=='POST') return Response.json(config)
    const body = JSON.parse(String(options.body))
    posts.push(body)
    if (refusal) return Response.json({error:{code:'x',message:refusal}},{status:422})
    if (body.action==='feature') config = {...config,features:{...config.features,[body.feature]:{...config.features[body.feature],...body,...(body.enabled && {state:'ready'})}}}
    if (body.action==='planner') config = {...config,planner:{research:body.research,region:body.region,...(body.stores && {stores:body.stores})}}
    return Response.json(config)
  }))
})
afterEach(()=>{ wrapper?.unmount(); updateAi(undefined); vi.unstubAllGlobals() })
const show = async(component:unknown=AiFeatures) => { wrapper = mount(component as typeof AiFeatures,{props:{t},attachTo:document.body}); await flushPromises() }
const row = (feature:string) => wrapper.get(`[data-feature=${feature}]`)
const field = (id:string) => wrapper.get(id).element as HTMLInputElement

describe('AI features',()=>{
  it('switches one feature on without touching the others',async()=>{
    await show()
    expect(['chat','mail','finance','planner'].map(id=>(row(id).get('[role=switch]').element as HTMLInputElement).checked)).toEqual([true,true,false,false])
    expect(featureOn('chat')).toBe(true); expect(featureOn('finance')).toBe(false)
    expect(row('finance').find('details').exists()).toBe(false)
    expect(row('chat').text()).toContain('$0.50 used this month.')
    expect(row('mail').text()).toContain('Costs are not counted')
    await row('finance').get('[role=switch]').setValue(true); await flushPromises()
    expect(posts).toEqual([{action:'feature',feature:'finance',enabled:true}])
    expect(row('finance').find('details').exists()).toBe(true); expect(featureOn('finance')).toBe(true)
  })
  it('puts a switch and an amount back when saving is refused',async()=>{
    await show(); refusal = 'Saved data changed elsewhere.'
    await row('chat').get('[role=switch]').setValue(false); await flushPromises()
    expect((row('chat').get('[role=switch]').element as HTMLInputElement).checked).toBe(true)
    await wrapper.get('#aiLimit-chat').setValue('3'); await flushPromises()
    expect(field('#aiLimit-chat').value).toBe('')
    expect(wrapper.text()).toContain('Saved data changed elsewhere.')
  })
  it('keeps records from the planner when asked, also after another change, and warns before a free model',async()=>{
    config.features.planner = use(router,{limit:5,limited:true,model:'maker/model:free'}); config.planner.records = true; await show()
    expect(wrapper.find('#plannerFreeModel').exists()).toBe(true)
    await wrapper.get('#plannerRecords').setValue(false); await flushPromises()
    config.planner.records = false; updateAi(config); await flushPromises()
    expect(wrapper.find('#plannerFreeModel').exists()).toBe(false)
    await wrapper.get('#plannerRegion').setValue('Ontario'); await flushPromises()
    expect(posts.map(({records})=>records)).toEqual([false,false])
  })
  it('saves a limit and removes it again, except for the planner',async()=>{
    config.features.planner = use(router,{limit:5,limited:true}); await show()
    await wrapper.get('#aiLimit-chat').setValue('2.5'); await flushPromises()
    await wrapper.get('#aiLimit-chat').setValue(''); await flushPromises()
    await wrapper.get('#aiLimit-chat').setValue('-1'); await flushPromises()
    await wrapper.get('#aiLimit-planner').setValue(''); await flushPromises()
    expect(posts).toEqual([{action:'feature',feature:'chat',limit:2.5},{action:'feature',feature:'chat',limit:null}])
    expect(field('#aiLimit-planner').value).toBe('5')
  })
  it('asks for prices only where a limit needs them, and sends them together',async()=>{
    config.features.mail = use(gemini,{limit:1,limited:true,state:'needs_price'}); await show()
    expect(wrapper.find('#aiPriceInput-chat').exists()).toBe(false)
    expect(row('mail').text()).toContain('Paused: enter the prices of this model.')
    await wrapper.get('#aiPriceInput-mail').setValue('1'); await flushPromises()
    expect(posts).toEqual([])
    await wrapper.get('#aiPriceOutput-mail').setValue('2.5'); await flushPromises()
    expect(posts).toEqual([{action:'price',id:2,model:'gem',input:1,output:2.5}])
  })
  it('says whether the planner is at work, and explains the setup only where it is needed',async()=>{
    config.features.planner = use(router,{limit:5,limited:true})
    for (const [presence,text] of [['running','is running'],['stopped','docker compose up -d']]) {
      config.plannerPresence = presence; await show()
      expect(wrapper.get('#plannerPresence').text()).toContain(text)
      expect(row('planner').text()).not.toContain('Start the planner')
      wrapper.unmount()
    }
    config.plannerPresence = 'manual'; await show()
    expect(wrapper.find('#plannerPresence').exists()).toBe(false)
    expect(row('planner').text()).toContain('Start the planner')
  })
  it('saves the stores to compare prices at, however they are separated',async()=>{
    config.features.planner = use(router,{limit:5,limited:true}); await show()
    await wrapper.get('#plannerStores').setValue('sportchek.ca, costco.ca  ikea.com/ca'); await flushPromises()
    expect(posts.at(-1)).toMatchObject({action:'planner',research:true,stores:['sportchek.ca','costco.ca','ikea.com/ca']})
    expect((wrapper.get('#plannerStores').element as HTMLInputElement).value).toBe('sportchek.ca, costco.ca, ikea.com/ca')
  })
  it('offers web research only with OpenRouter',async()=>{
    config.features.planner = use(router,{limit:5,limited:true}); await show()
    await wrapper.get('#plannerRegion').setValue(' Ontario '); await flushPromises()
    await wrapper.get('#plannerResearch').setValue(false); await flushPromises()
    expect(posts).toEqual([{action:'planner',research:true,region:'Ontario'},{action:'planner',research:false,region:'Ontario'}])
    expect(wrapper.find('#plannerRegion').exists()).toBe(false)
    wrapper.unmount(); config.features.planner = use(gemini,{limit:5,limited:true}); await show()
    expect(wrapper.find('#plannerResearch').exists()).toBe(false)
  })
  it('shows a feature whose provider was removed as paused, without a silent replacement',async()=>{
    config.features.mail = {...use(gemini,{custom:true,state:'no_provider'}),connection:null,provider:'',model:'',hasKey:false}; await show()
    expect(row('mail').text()).toContain('Paused: choose a provider and model.')
    expect((row('mail').get('select').element as HTMLSelectElement).value).toBe('missing')
    expect(featureOn('mail')).toBe(false)
  })
  it('limits a provider as a whole',async()=>{
    await show(AiSettings)
    expect(wrapper.text()).toContain('$1.20 used this month.')
    expect(field('#aiProviderLimit-1').value).toBe('10')
    await wrapper.get('#aiProviderLimit-2').setValue('4'); await flushPromises()
    expect(posts).toEqual([{action:'provider_limit',id:2,limit:4}])
  })
})
