import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import AboutYou from '../src/spa/AboutYou.vue'
import TodoHandoff from '../src/spa/TodoHandoff.vue'
import { updateAi } from '../src/spa/workspace-ai'

vi.mock('../../public_html/assets/growth-model.js',()=>({dimensions:['health','finance'].map(id=>({id,name:id.toUpperCase(),color:'#fff'})),dimensionIcon:()=>'<svg viewBox="0 0 24 24"></svg>'}))
const t = (key:string,params:Record<string,unknown>={}) => key.replace(/\{(\w+)\}/g,(_,name:string)=>String(params[name] ?? ''))
let wrapper:VueWrapper, about:any, posts:any[], fail:boolean, ai:any, handoff:any
beforeEach(()=>{
  about = {health:{better:'',lines:[{text:'No family doctor yet',private:false}]},finance:{better:'',lines:[]}}
  posts = []; fail = false; ai = {csrf:'c',provider:'x',baseUrl:'',model:'big',hasKey:true,providers:[]}; handoff = null
  vi.stubGlobal('appStorage',{csrfToken:async()=>'token'})
  vi.stubGlobal('fetch',vi.fn(async(url:string,options:RequestInit={})=>{
    if (url.startsWith('/finance-analysis.php')) return Response.json(ai)
    if (url.startsWith('/todo-handoffs.php')) return Response.json({data:handoff})
    if (fail) return new Response('',{status:503})
    if (options.method==='POST') {
      const {action,dimension_id,...part} = JSON.parse(String(options.body)); posts.push({action,dimension_id,...part})
      if (action==='save') about = {...about,[dimension_id]:part}
    }
    return Response.json({data:about})
  }))
})
afterEach(()=>{ wrapper?.unmount(); updateAi(undefined); vi.unstubAllGlobals() })
const settle = async() => { await flushPromises(); await vi.dynamicImportSettled(); await flushPromises() }
const show = async() => { wrapper = mount(AboutYou,{props:{t,number:String}}); await settle() }

describe('About you',()=>{
  it('adds, marks private and removes lines',async()=>{
    await show()
    await wrapper.get('#aboutLine-health').setValue('  Free before 8  ')
    await wrapper.get('[data-about=health] form').trigger('submit'); await flushPromises()
    expect(about.health.lines).toEqual([{text:'No family doctor yet',private:false},{text:'Free before 8',private:false}])
    expect((wrapper.get('#aboutLine-health').element as HTMLInputElement).value).toBe('')
    await wrapper.findAll('[data-about=health] li input')[0].trigger('change'); await flushPromises()
    expect(about.health.lines[0].private).toBe(true)
    await wrapper.get('[aria-label="Remove No family doctor yet"]').trigger('click'); await flushPromises()
    expect(about.health.lines).toEqual([{text:'Free before 8',private:false}])
    await wrapper.get('#aboutBetter-finance').setValue('Lowest total cost'); await flushPromises()
    expect(posts.at(-1)).toEqual({action:'save',dimension_id:'finance',better:'Lowest total cost',lines:[]})
  })
  it('keeps the text when it cannot be saved',async()=>{
    await show()
    await wrapper.get('#aboutLine-health').setValue('New'); fail = true
    await wrapper.get('[data-about=health] form').trigger('submit'); await flushPromises()
    expect(wrapper.get('[role=alert]').text()).toContain('did not work')
    expect((wrapper.get('#aboutLine-health').element as HTMLInputElement).value).toBe('New')
  })
  it('warns only about a free model',async()=>{
    await show()
    expect(wrapper.find('#freeModelWarning').exists()).toBe(false)
    wrapper.unmount(); ai = {...ai,model:'vendor/model:free'}
    await show()
    expect(wrapper.find('#freeModelWarning').exists()).toBe(true)
  })
})

describe('An answer to the planner',()=>{
  const entry = (kind:string,content:string) => ({author:'user',agent_name:null,kind,content,created_at:1})
  const open = async(purpose:string,activity:any[]) => {
    handoff = {handoff:{todo_id:'one',state:'done',purpose,title:'x',why:null,question:null,suggested_answer:null,agent:'Planner',stalled:false,updated_at:1},activity}
    const task = {id:'one',title:'x',notes:'',due:'',done:false,subtasks:[]} as any
    wrapper = mount(TodoHandoff,{props:{task,stored:true,locale:'en',t,num:String,dateLabel:String}}); await settle()
  }
  it('can be remembered for other plans',async()=>{
    await open('plan',[entry('question','Do you have a doctor?'),entry('answer','No'),entry('report','Done')])
    await wrapper.get('.learned button').trigger('click'); await flushPromises()
    expect(posts).toEqual([{action:'remember',dimension_id:undefined,todo_id:'one',text:'Do you have a doctor? No'}])
    expect(wrapper.get('.learned').text()).toBe('Saved under About you.')
  })
  it('is not offered for other work, or without a question',async()=>{
    await open('work',[entry('question','q'),entry('answer','a')])
    expect(wrapper.find('.learned').exists()).toBe(false)
    wrapper.unmount()
    await open('plan',[entry('answer','Make it shorter')])
    expect(wrapper.find('.learned').exists()).toBe(false)
  })
})
