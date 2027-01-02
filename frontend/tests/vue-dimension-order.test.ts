import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import DimensionOrder from '../src/spa/DimensionOrder.vue'

const ids = ['health','finance','rest']
vi.mock('../../public_html/assets/growth-model.js',()=>({dimensions:['health','finance','rest'].map(id=>({id,name:id.toUpperCase(),color:'#fff'})),dimensionIcon:()=>'<svg viewBox="0 0 24 24"></svg>'}))
const t = (key:string,params:Record<string,string>={}) => key.replace(/\{(\w+)\}/g,(_,name:string)=>params[name] ?? '')
const item = (id:string) => ({id,title:'Title '+id})
let wrapper:VueWrapper, order:string[], pairs:any[], posts:any[], check:any, fail:boolean
beforeEach(()=>{
  order = ['health','finance','rest']; pairs = [[item('a'),item('b')],[item('c'),item('d')]]; posts = []; fail = false
  check = {agreed:1,total:2,order:null,better:null}
  vi.stubGlobal('appStorage',{csrfToken:async()=>'token'})
  vi.stubGlobal('fetch',vi.fn(async(_url:string,options:RequestInit={})=>{
    if (fail) return new Response('',{status:503})
    if (options.method!=='POST') return Response.json({data:{order,pairs}})
    const body = JSON.parse(String(options.body)); posts.push(body)
    if (body.action==='preview') return Response.json({data:{before:[item('a'),item('b')],after:[item('b'),item('a')]}})
    if (body.action==='check') return Response.json({data:check})
    order = body.order ?? []
    return Response.json({data:{order,pairs}})
  }))
})
afterEach(()=>{ wrapper?.unmount(); vi.unstubAllGlobals() })
const show = async() => { wrapper = mount(DimensionOrder,{props:{t,number:String},attachTo:document.body}); await flushPromises(); await vi.dynamicImportSettled(); await flushPromises() }
const shown = () => wrapper.findAll('.order li').map(row=>row.attributes('data-dimension'))
const press = async(text:string) => { await wrapper.findAll('button').find(button=>button.text()===text)!.trigger('click'); await flushPromises() }

describe('What matters most',()=>{
  it('previews a new order before it is saved',async()=>{
    await show()
    expect(wrapper.find('#saveOrder').exists()).toBe(false)
    await wrapper.get('[aria-label="Move FINANCE up"]').trigger('click'); await flushPromises()
    expect(shown()).toEqual(['finance','health','rest'])
    expect(posts).toEqual([{action:'preview',order:['finance','health','rest']}])
    expect(wrapper.get('#orderPreview').text()).toContain('Title b')
    expect((document.activeElement as HTMLElement).getAttribute('aria-label')).toBe('Move FINANCE down')
    await press('Save order')
    expect(posts.at(-1)).toEqual({action:'save',order:['finance','health','rest']})
    expect(wrapper.find('#orderPreview').exists()).toBe(false)
  })
  it('moves by dragging, and cancelling brings the saved order back',async()=>{
    await show()
    const rows = wrapper.findAll('.order li')
    await rows[2].trigger('dragstart'); await rows[0].trigger('drop'); await flushPromises()
    expect(shown()).toEqual(['rest','health','finance'])
    await press('Cancel')
    expect(shown()).toEqual(ids)
    expect(posts.some(post=>post.action==='save')).toBe(false)
  })
  it('asks which comes first and offers a better order without saving it',async()=>{
    check = {agreed:0,total:1,order:['rest','finance','health'],better:1}
    await show()
    await wrapper.get('#checkOrder').trigger('click')
    await wrapper.findAll('.choice')[1].trigger('click')
    await press('Can’t say')
    expect(posts).toEqual([{action:'check',choices:[{first:'b',second:'a'}]}])
    expect(wrapper.get('#orderResult').text()).toContain('agreed with you 0 out of 1 times')
    await press('Try this order')
    expect(shown()).toEqual(['rest','finance','health'])
    expect(posts.some(post=>post.action==='save')).toBe(false)
  })
  it('hides the test without enough todos, and can treat every part of life the same',async()=>{
    pairs = []; await show()
    expect(wrapper.find('#checkOrder').exists()).toBe(false)
    await press('Treat all the same')
    expect(posts).toEqual([{action:'save',order:null}])
    expect(wrapper.find('#saveOrder').exists()).toBe(true)
  })
  it('says when it cannot load, and tries again',async()=>{
    fail = true; await show()
    expect(wrapper.get('[role=alert]').text()).toContain('That did not work')
    fail = false; await press('Retry')
    expect(shown()).toEqual(ids)
  })
})
