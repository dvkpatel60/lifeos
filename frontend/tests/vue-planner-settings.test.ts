import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import PlannerSettings from '../src/spa/PlannerSettings.vue'
import { OPENROUTER, updateAi } from '../src/spa/workspace-ai'

const t = (key:string,params:Record<string,string>={}) => key.replace(/\{(\w+)\}/g,(_,token:string)=>params[token]??'')
const router = {id:1,provider:'openai_compatible',baseUrl:OPENROUTER,model:'chat-model',hasKey:true,active:true}
const gemini = {id:2,provider:'gemini',baseUrl:'',model:'gem',hasKey:true,active:false}
const fresh = {enabled:false,connection:null,model:'',limit:null,price_input:null,price_output:null,research:true,region:'',state:'off',spent:0}
const connect = (connections:object[]) => updateAi({csrf:'c',provider:'x',baseUrl:'',model:'m',hasKey:true,providers:[{id:'gemini',name:'Google Gemini'}],connections} as never)
let wrapper:VueWrapper, planner:Record<string,unknown>, posts:any[], refusal:string
beforeEach(()=>{
  planner = {...fresh}; posts = []; refusal = ''
  Object.assign(window,{appStorage:{csrfToken:async()=>'token'},lifeOsI18n:{locale:()=>'en-CA'}})
  vi.stubGlobal('fetch',vi.fn(async(url:string,options:RequestInit={})=>{
    if (options.method!=='POST') return Response.json({data:planner})
    const body = JSON.parse(String(options.body))
    posts.push({url,token:(options.headers as Record<string,string>)['X-CSRF-Token'],body})
    if (refusal) return Response.json({error:{code:'invalid_model',message:refusal}},{status:422})
    planner = {...planner,...body,state:body.enabled?'ready':'off'}
    return Response.json({data:planner})
  }))
})
afterEach(()=>{ wrapper?.unmount(); updateAi(undefined); vi.unstubAllGlobals() })
const show = async () => { wrapper = mount(PlannerSettings,{props:{t},attachTo:document.body}); await flushPromises() }
const button = (text:string) => wrapper.findAll('button').find(item=>item.text()===text)!

describe('Planner settings',()=>{
  it('starts from the provider in use and needs no key or price for OpenRouter',async()=>{
    connect([router,gemini]); await show()
    expect(wrapper.text()).toContain('Planning is off.')
    expect(wrapper.find('input[type=password]').exists()).toBe(false)
    await wrapper.get('#plannerLimit').setValue('2.5'); await wrapper.get('#plannerRegion').setValue(' Ontario ')
    expect(button('Turn on')).toBeTruthy()
    await wrapper.get('form').trigger('submit'); await flushPromises()
    expect(posts[0]).toEqual({url:'/planner-settings.php',token:'token',body:{enabled:true,connection:1,model:'chat-model',limit:2.5,research:true,region:'Ontario'}})
    expect(wrapper.text()).toContain('Planning is on.')
    expect(wrapper.text()).toContain('US$0.00 of US$2.50 used this month.')
    await button('Turn off').trigger('click'); await flushPromises()
    expect(posts[1].body).toEqual({enabled:false})
  })
  it('asks for prices when the provider does not tell them',async()=>{
    connect([router,gemini]); await show()
    await wrapper.get('#plannerProvider').setValue(2)
    expect((wrapper.get('#plannerModel').element as HTMLInputElement).value).toBe('gem')
    expect(wrapper.find('#plannerResearch').exists()).toBe(false)
    expect(button('Turn on').attributes('disabled')).toBeDefined()
    await wrapper.get('#plannerPriceInput').setValue('0'); await wrapper.get('#plannerPriceOutput').setValue('1.5')
    await wrapper.get('form').trigger('submit'); await flushPromises()
    expect(posts[0].body).toMatchObject({connection:2,model:'gem',price_input:0,price_output:1.5})
  })
  it('explains a refusal and keeps what was typed',async()=>{
    connect([router]); await show(); refusal = 'OpenRouter does not list this model. Choose one from the list.'
    await wrapper.get('#plannerModel').setValue('typo'); await wrapper.get('form').trigger('submit'); await flushPromises()
    expect(wrapper.get('[role=status]').text()).toBe(refusal)
    expect((wrapper.get('#plannerModel').element as HTMLInputElement).value).toBe('typo')
  })
  it('says what is missing',async()=>{
    connect([]); await show()
    expect(wrapper.text()).toContain('Connect an AI provider under AI settings first.')
    planner = {...fresh,enabled:true,connection:9,model:'old',limit:5,state:'no_provider'}
    wrapper.unmount(); connect([router]); await show()
    expect(wrapper.text()).toContain('The chosen AI provider was removed.')
  })
})
