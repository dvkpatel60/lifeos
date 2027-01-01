import { afterEach, expect, it, vi } from 'vitest'
import { createApp, h } from 'vue'
import WorkspaceDue from '../src/spa/WorkspaceDue.vue'

let unmount:(()=>void)|undefined
afterEach(()=>{unmount?.();document.body.replaceChildren();localStorage.clear();vi.unstubAllGlobals();vi.restoreAllMocks()})
function setup(todos:unknown[]=[],answers:Record<string,unknown>={}){
  document.body.innerHTML='<div id="test"></div><div id="vue-due-nav"></div><div id="vue-due-banner"></div>'
  const day='2026-12-20'
  vi.stubGlobal('lifeOsDates',{day:()=>day,wallTime:(date:string,time:string)=>Date.parse(date+'T'+time+':00Z')})
  vi.stubGlobal('lifeOsI18n',{t:(text:string,args:Record<string,string>={})=>text.replace(/\{([^}]*)\}/g,(token,key)=>args[key]??token),number:String,locale:()=> 'en-GB',digits:(value:string)=>value})
  const board={id:'board-1',name:'Customer work',columns:[{id:'todo-1',name:'To do',cards:[{id:'card-1',title:'<img> Due fixture card',dueDate:day,dueTime:'09:00'}]}]}
  const docs=new Map([['kanban_boards_v1',JSON.stringify({boards:[board]})]])
  docs.set('edi_todos_v1',JSON.stringify({tasks:todos}))
  const navigate=vi.fn()
  vi.stubGlobal('lifeOsSpa',{navigate})
  vi.stubGlobal('appStorage',{getItem:(key:string)=>docs.get(key)??null})
  vi.stubGlobal('appStorageReady',Promise.resolve())
  vi.spyOn(Date,'now').mockReturnValue(Date.parse(day+'T10:00:00Z'))
  vi.stubGlobal('fetch',vi.fn(async(url:string)=>new Response(JSON.stringify({data:answers[url]??{occurrences:[]}}))))
  const notifications=vi.fn()
  const permission=vi.fn(async()=>{FixtureNotification.permission='granted';return 'granted'})
  class FixtureNotification{
    static permission='default'
    static requestPermission=permission
    onclick: (()=>void)|null=null
    constructor(title:string,options:NotificationOptions){notifications(title,options)}
    close(){}
  }
  vi.stubGlobal('Notification',FixtureNotification)
  const app=createApp({render:()=>h(WorkspaceDue)})
  app.mount('#test');unmount=()=>app.unmount()
  return {navigate,notifications,permission}
}
const bell=()=>document.querySelector<HTMLButtonElement>('#dueBell')!
const panel=()=>document.querySelector<HTMLElement>('#duePanel')!
it('teleports grouped alerts, handles Escape/focus, escapes titles and navigates typed record links',async()=>{
  const {navigate}=setup()
  await vi.waitFor(()=>expect(bell().getAttribute('aria-label')).toContain('1 overdue'))
  expect(document.querySelector('#vue-due-banner .due-banner')).not.toBeNull()
  bell().click()
  await vi.waitFor(()=>expect(document.activeElement).toBe(panel().querySelector('.due-close')))
  expect(panel().querySelector('.due-item-text strong')?.textContent).toBe('<img> Due fixture card')
  expect(panel().querySelector('img')).toBeNull()
  document.dispatchEvent(new KeyboardEvent('keydown',{key:'Escape'}))
  await vi.waitFor(()=>expect(panel().hidden).toBe(true))
  expect(document.activeElement).toBe(bell())
  bell().click()
  await vi.waitFor(()=>expect(panel().hidden).toBe(false))
  panel().querySelector<HTMLButtonElement>('.due-item')!.click()
  expect(navigate).toHaveBeenCalledWith('kanban',{board:'board-1',card:'card-1'})
})
it('asks permission only after the Vue button and deduplicates same-device reminders',async()=>{
  const {notifications,permission}=setup()
  await vi.waitFor(()=>expect(bell().getAttribute('aria-label')).toContain('1 overdue'))
  expect(notifications).not.toHaveBeenCalled()
  expect(permission).not.toHaveBeenCalled()
  bell().click()
  await vi.waitFor(()=>expect(panel().hidden).toBe(false))
  panel().querySelector<HTMLButtonElement>('[data-due-notify="on"]')!.click()
  await vi.waitFor(()=>expect(notifications).toHaveBeenCalledTimes(1))
  expect(permission).toHaveBeenCalledTimes(1)
  expect(JSON.parse(localStorage.getItem('lifeos-due-notifications')!)).toBe(true)
  window.dispatchEvent(new Event('lifeos-due-preference'))
  expect(notifications).toHaveBeenCalledTimes(1)
  panel().querySelector<HTMLButtonElement>('[data-due-notify="off"]')!.click()
  expect(JSON.parse(localStorage.getItem('lifeos-due-notifications')!)).toBe(false)
})
it('lists questions and todos at risk, and opens the todo',async()=>{
  const {navigate}=setup([{id:'ask',title:'Choose a supplier',due:''},{id:'big',title:'File taxes',due:'2026-12-30'}],{
    '/todo-handoffs.php':[{todo_id:'ask',state:'needs_input',question:'Is delivery included?',updated_at:1},{todo_id:'big',state:'done',question:null,updated_at:1}],
    '/todo-plans.php':{tasks:[{id:'big',title:'File taxes',band:'at_risk',reason:{code:'at_risk',values:{need:30,left:10}}}]},
  })
  await vi.waitFor(()=>expect(bell().getAttribute('aria-label')).toContain('1 waiting for you · 1 overdue · 1 at risk'))
  bell().click()
  await vi.waitFor(()=>expect(panel().hidden).toBe(false))
  expect(panel().querySelector('.due-group-waiting')?.textContent).toContain('Is delivery included?')
  expect(panel().querySelector('.due-group-risk')?.textContent).toContain('At risk: needs 30 days, 10 left')
  panel().querySelector<HTMLButtonElement>('.due-group-waiting .due-item')!.click()
  expect(navigate).toHaveBeenCalledWith('todo',{task:'ask'})
})
