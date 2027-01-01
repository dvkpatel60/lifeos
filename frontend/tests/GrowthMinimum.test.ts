import { afterEach, expect, it, vi } from 'vitest'
import { createApp, h, nextTick, reactive } from 'vue'
import GrowthMinimum from '../src/spa/GrowthMinimum.vue'

let unmount:(()=>void)|undefined
afterEach(()=>{unmount?.();document.body.replaceChildren();vi.unstubAllGlobals()})
const t=(text:string,args:Record<string,string|number>={})=>text.replace(/\{([^}]*)\}/g,(token,key)=>String(args[key]??token))
const health={id:'health',name:'Health',hint:'',color:'#000'}, rest={id:'rest',name:'Rest',hint:'',color:'#000'}

it('shows progress, saves once per change and removes an empty minimum',async()=>{
  const fetch=vi.fn(async(..._request:unknown[])=>new Response('{}',{status:200})), saved=vi.fn()
  vi.stubGlobal('fetch',fetch); vi.stubGlobal('appStorage',{csrfToken:async()=>'token'})
  const state=reactive({dimension:health,minimums:{health:{minimum:4,done:3}} as Record<string,{minimum:number;done:number}>})
  document.body.innerHTML='<div id="test"></div>'
  const app=createApp({render:()=>h(GrowthMinimum,{...state,ready:true,t,number:String,onSaved:saved})})
  app.mount('#test');unmount=()=>app.unmount()
  const input=document.querySelector<HTMLInputElement>('input')!
  const enter=async(value:string)=>{input.value=value;input.dispatchEvent(new Event('input'));input.dispatchEvent(new Event('change'));await nextTick()}
  expect(input.value).toBe('4')
  expect(document.body.textContent).toContain('3 of 4 in the last 7 days.')
  await enter('4')
  expect(fetch).not.toHaveBeenCalled()
  await enter('')
  await vi.waitFor(()=>expect(saved).toHaveBeenCalledTimes(1))
  expect(JSON.parse((fetch.mock.calls[0][1] as RequestInit).body as string)).toEqual({dimension_id:'health',weekly_minimum:null})
  state.dimension=rest;await nextTick()
  expect(input.value).toBe('')
  fetch.mockResolvedValueOnce(new Response('{}',{status:503}))
  await enter('2')
  await vi.waitFor(()=>expect(document.querySelector('[role=alert]')).not.toBeNull())
  expect(input.value).toBe('2')
})
