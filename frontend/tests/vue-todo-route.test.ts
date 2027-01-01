import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import TodoRoute from '../src/spa/TodoRoute.vue'
import { hasReloadDraft } from '../src/spa/reload-guard'
import { inView, normalize, nextDue, splitNow, type Ranked, type Todo } from '../src/spa/todo-model'
import { reasonText } from '../src/spa/useTodoRanking'

// Visual parity is exercised by Chromium against the production CSS.
vi.mock('../../public_html/todo/static/style.css?raw', () => ({default:''}))

const key = 'edi_todos_v1'
const now = new Date(2026,2,20,12)
let raw:string
let revision:string
let wrapper:VueWrapper
const write = vi.fn(async (given:string, next:string, expected:string|null) => {
  if (given!==key || revision!==expected) throw Object.assign(new Error('Stale'),{stateConflict:true})
  raw=next; revision+='x'
  window.dispatchEvent(new Event('app-storage-change'))
  return revision
})
const data = ():Todo => JSON.parse(raw)
const seed = (title='Original') => ({id:'one',title,notes:'',due:'',priority:'none',listId:null,done:false,createdAt:1,updatedAt:1,completedAt:null,subtasks:[]})
beforeEach(()=>{
  raw=JSON.stringify({tasks:[seed()],lists:[],view:'inbox',sort:'smart'}); revision='rev'; write.mockClear()
  localStorage.clear()
  vi.stubGlobal('appStorageReady',Promise.resolve())
  vi.stubGlobal('appStorage',{getItem:()=>raw,getRevision:()=>revision,writeChecked:write})
  vi.stubGlobal('lifeOsI18n',{t:(message:string,params:Record<string,unknown>={})=>message.replace(/\{(\w+)\}/g,(_,token:string)=>String(params[token]??'')),number:String,locale:()=> 'en-US'})
  vi.stubGlobal('lifeOsDates',{localDate:()=>new Date(now)})
  vi.stubGlobal('lifeOsRecordUuid',()=>crypto.randomUUID())
  vi.stubGlobal('matchMedia',()=>({matches:false,addEventListener:vi.fn()}))
  vi.stubGlobal('confirm',()=>true)
})
afterEach(()=>{wrapper?.unmount();document.body.replaceChildren();vi.unstubAllGlobals()})
async function open(taskId?:string) {
  wrapper=mount(TodoRoute,{props:{active:true,taskId},attachTo:document.body})
  await flushPromises()
}
describe('Vue Todo route',()=>{
  it('uses the existing habit log for a walking target without creating tasks',async()=>{
    raw=JSON.stringify({...data(),view:'today',habitOptions:{2:{target:'Walk for 20 minutes'},1:{skipFriday:true}}})
    Object.assign((window as any).appStorage,{csrfToken:async()=> 'test'})
    const api=vi.fn(async (url:string,opts:RequestInit)=>{
      const body=opts.body ? JSON.parse(String(opts.body)) : null
      return {ok:true,json:async()=>body || (url.includes('logs')?{logs:{}}:{habits:[{id:2,name:'Exercise'},{id:1,name:'Deep work'}]})}
    })
    vi.stubGlobal('fetch',api)
    await open()
    expect(wrapper.text()).toContain('Walk for 20 minutes')
    expect(wrapper.text()).not.toContain('Deep work')
    const box=wrapper.get('.todo-habits input')
    for (const done of [true,false]){
      await box.setValue(done)
      await flushPromises()
      expect(JSON.parse(String(api.mock.calls.at(-1)?.[1].body))).toEqual({habit_id:2,date:'2026-03-20',done})
      expect((box.element as HTMLInputElement).checked).toBe(done)
    }
    expect(data().tasks).toHaveLength(1)
  })
  it('keeps Friday free even for overdue work and returns to the first next month',async()=>{
    expect(nextDue('2026-12-24','Daily','2026-12-24',undefined,true)).toBe('2026-12-26')
    expect(nextDue('2026-12-01','Monthly','2026-12-31',1,true)).toBe('2027-01-02')
    expect(nextDue('2027-01-02','Monthly','2027-01-02',1,true)).toBe('2027-02-01')
    await open('one')
    await wrapper.get('#detailRepeat').setValue('Daily')
    await flushPromises()
    await wrapper.get('#skipFriday').setValue(true)
    await flushPromises()
    const task=normalize(data()).tasks[0]
    expect(task.due).toBe('2026-03-21')
    expect(inView(task,'today','2026-03-27')).toBe(false)
    expect(inView(task,'today','2026-03-28')).toBe(true)
  })
  it('skips missed dates and preserves month-end anchors',()=>{
    expect(nextDue('2026-03-01','Daily','2026-03-20')).toBe('2026-03-21')
    expect(nextDue('2026-03-01','Weekly','2026-03-20')).toBe('2026-03-22')
    expect(nextDue('2028-01-31','Monthly','2028-01-31')).toBe('2028-02-29')
    expect(nextDue('2028-02-29','Monthly','2028-02-29',31)).toBe('2028-03-31')
  })
  it('saves a repeat rule, creates one successor and supports undo',async()=>{
    await open('one')
    await wrapper.get('#detailRepeat').setValue('Weekly')
    await flushPromises()
    expect(data().tasks[0].due).toBe('2026-03-20')
    await wrapper.get('#detailDone').setValue(true)
    await flushPromises()
    expect(data().tasks[1]).toMatchObject({repeat:'Weekly',due:'2026-03-27',done:false})
    await wrapper.get('#toast button').trigger('click')
    await flushPromises()
    expect(data().tasks).toEqual([expect.objectContaining({done:false,repeat:'Weekly'})])
  })
  it('moves a task into Completed and restores the same record', async () => {
    await open()
    const toggle = '[data-id="one"] [data-toggle]'
    await wrapper.get(toggle).setValue(true)
    await flushPromises()
    expect(data().tasks[0]).toMatchObject({id: 'one', done: true})
    expect(data().tasks[0].completedAt).toEqual(expect.any(Number))
    await wrapper.get('#doneSection ' + toggle).setValue(false)
    await flushPromises()
    expect(data().tasks).toEqual([expect.objectContaining({id: 'one', done: false, completedAt: null})])
    expect(write).toHaveBeenCalledTimes(2)
  })

  it('creates a list and task, sorts, opens details, safely renders authored text and edits subtasks',async()=>{
    await open()
    await wrapper.get('#newListBtn').trigger('click')
    await wrapper.get('#newListName').setValue('Planning')
    await wrapper.get('#newListForm').trigger('submit')
    await flushPromises()
    const list=data().lists[0]
    expect(list.name).toBe('Planning')
    const title='<img src=x> read'
    await wrapper.get('#quickTitle').setValue(title)
    await wrapper.get('#quickPriority').setValue('high')
    await wrapper.get('#quickAdd').trigger('submit')
    await flushPromises()
    const task=data().tasks.find(item=>item.title===title)!
    expect(task).toMatchObject({listId:list.id,priority:'high'})
    expect(wrapper.get('.task-title').text()).toBe(title)
    expect(wrapper.find('img').exists()).toBe(false)
    await wrapper.get('.task').trigger('click')
    await wrapper.get('#subtaskTitle').setValue('Step one')
    await wrapper.get('#subtaskAdd').trigger('submit')
    await flushPromises()
    await wrapper.get('#subtaskList input[type=checkbox]').setValue(true)
    await flushPromises()
    expect(data().tasks.find(item=>item.id===task.id)?.subtasks[0]).toMatchObject({title:'Step one',done:true})
    await wrapper.get('#sortSelect').setValue('title')
    await flushPromises()
    expect(data().sort).toBe('title')
  })

  it('retains drafts across routes and never retries an edit pinned to a stale revision',async()=>{
    await open('one')
    expect((wrapper.get('#detailTitle').element as HTMLTextAreaElement).value).toBe('Original')
    await wrapper.get('#quickTitle').setValue('Park me')
    await wrapper.setProps({active:false})
    expect(hasReloadDraft(document)).toBe(true)
    await wrapper.setProps({active:true})
    expect((wrapper.get('#quickTitle').element as HTMLInputElement).value).toBe('Park me')
    raw=JSON.stringify({...data(),tasks:[seed('Server copy')]});revision='other'
    await wrapper.get('#detailNotes').setValue('Preserve this text')
    await wrapper.get('#detailNotes').trigger('blur')
    await flushPromises()
    expect(wrapper.get('#saveStatus').attributes('data-state')).toBe('failed')
    expect(wrapper.get('#saveStatus').text()).toMatch(/Save conflict/)
    expect((wrapper.get('#detailNotes').element as HTMLTextAreaElement).value).toBe('Preserve this text')
    expect(data().tasks[0].title).toBe('Server copy')
    await wrapper.get('#saveStatus').trigger('click')
    expect(write).toHaveBeenCalledTimes(1)
  })

  it('adopts newer clean canonical updates without rewriting storage and follows linked tasks', async()=>{
    await open('one')
    raw=JSON.stringify({...data(),tasks:[seed('Updated')]})
    revision='new'
    window.dispatchEvent(new Event('app-storage-change'))
    await flushPromises()
    expect((wrapper.get('#detailTitle').element as HTMLTextAreaElement).value).toBe('Updated')
    await wrapper.setProps({taskId:undefined})
    expect(wrapper.get('#taskDetail').attributes('hidden')).toBeDefined()
    expect(write).not.toHaveBeenCalled()
  })
})

describe('Now view',()=>{
  const task=(id:string,fields={})=>({...seed('Task '+id),id,...fields})
  const row=(id:string,fields:Partial<Ranked>={}):Ranked=>({id,band:'open',reason:{code:'open',values:{}},blockedBy:[],dimensionId:null,route:null,estimateMinutes:null,...fields})
  const answer=(tasks:Ranked[])=>({ok:true,json:async()=>({data:{tasks}})})
  const titles=(selector:string)=>wrapper.findAll(selector+' .task-title').map(item=>item.text())
  const use=(tasks:object[],extra={})=>{raw=JSON.stringify({tasks,lists:[],view:'now',sort:'smart',...extra})}

  it('is where new users start, and keeps saved views',()=>{
    expect(normalize(null).view).toBe('now')
    expect(normalize({tasks:[]}).view).toBe('now')
    expect(normalize({view:'today'}).view).toBe('today')
    expect(normalize({view:'deleted-list'}).view).toBe('inbox')
  })
  it('follows the server order and explains each task',async()=>{
    use([task('a',{due:'2026-03-20'}),task('b'),task('c'),task('d')])
    const fetcher=vi.fn(async(..._:unknown[])=>answer([
      row('c',{band:'start_now',estimateMinutes:240,reason:{code:'start_now',values:{need:42,left:42}}}),
      row('a',{band:'at_risk',reason:{code:'due_today',values:{}}}),
      row('d',{band:'dormant',reason:{code:'dormant',values:{left:90}}}),
      row('b',{band:'start_now',blockedBy:['c'],reason:{code:'blocked',values:{title:'Task c'}}}),
    ]))
    vi.stubGlobal('fetch',fetcher)
    await open()
    expect(fetcher.mock.calls[0][0]).toBe('/todo-plans.php')
    expect(titles('#nowList')).toEqual(['Task c','Task a'])
    expect(wrapper.get('#nowList .task-reason').text()).toBe('Start now: needs 42 days, 42 left')
    expect(wrapper.get('#nowList .task').text()).toContain('240 min')
    expect(titles('#restSection')).toEqual(['Task d','Task b'])
    expect(wrapper.get('#restSection summary').text()).toBe('2 things can wait')
    expect(wrapper.get('#restSection').attributes('open')).toBeUndefined()
    expect(wrapper.find('.rank-note').exists()).toBe(false)
  })
  it('falls back to the smart order and can retry',async()=>{
    use([task('late',{due:'2026-04-02'}),task('soon',{due:'2026-03-21'})])
    const fetcher=vi.fn().mockRejectedValueOnce(new Error('offline')).mockResolvedValue(answer([row('late'),row('soon')]))
    vi.stubGlobal('fetch',fetcher)
    await open()
    expect(titles('#nowList')).toEqual(['Task soon','Task late'])
    expect(wrapper.find('.task-reason').exists()).toBe(false)
    await wrapper.get('.rank-note button').trigger('click'); await flushPromises()
    expect(titles('#nowList')).toEqual(['Task late','Task soon'])
    expect(wrapper.find('.rank-note').exists()).toBe(false)
  })
  it('ranks again after adding and completing a task, only in this view',async()=>{
    use([task('a')])
    const fetcher=vi.fn(async()=>answer([row('a')]))
    vi.stubGlobal('fetch',fetcher)
    await open()
    expect(fetcher).toHaveBeenCalledTimes(1)
    await wrapper.get('#quickTitle').setValue('New one')
    await wrapper.get('#quickAdd').trigger('submit'); await flushPromises()
    expect(fetcher).toHaveBeenCalledTimes(2)
    expect(titles('#nowList')).toEqual(['Task a','New one'])
    expect(wrapper.get('#toast').text()).toBe('Task added')
    await wrapper.get('#nowList [data-toggle]').setValue(true); await flushPromises()
    expect(fetcher).toHaveBeenCalledTimes(3)
    expect(titles('#nowList')).toEqual(['New one'])
    await wrapper.get('[data-view="inbox"]').trigger('click'); await flushPromises()
    const before=fetcher.mock.calls.length
    await wrapper.get('#taskList [data-toggle]').setValue(true); await flushPromises()
    expect(fetcher).toHaveBeenCalledTimes(before)
  })
  it('suggests one thing from a neglected part of life, only after time is freed',async()=>{
    use([task('a'),task('b')])
    vi.stubGlobal('fetch',vi.fn(async()=>({ok:true,json:async()=>({data:{tasks:[row('a'),row('b')],minimums:{health:{minimum:3,done:1}},suggestion:{dimensionId:'health',kind:'todo',id:'b',title:'Task b'}}})})))
    await open()
    expect(wrapper.find('.freed-note').exists()).toBe(false)
    await wrapper.get('#nowList [data-toggle]').setValue(true); await flushPromises()
    await vi.waitFor(()=>expect(wrapper.get('.freed-note').text()).toContain('is below its weekly minimum: Task b'))
    await wrapper.get('.freed-link').trigger('click')
    expect(wrapper.find('.freed-note').exists()).toBe(false)
    expect((wrapper.get('#detailTitle').element as HTMLTextAreaElement).value).toBe('Task b')
  })
  it('ignores an older answer that arrives late',async()=>{
    use([task('a'),task('b')])
    let finish=(_:unknown)=>{}
    const fetcher=vi.fn().mockImplementationOnce(()=>new Promise(resolve=>{finish=resolve})).mockResolvedValue(answer([row('b'),row('a')]))
    vi.stubGlobal('fetch',fetcher)
    await open()
    expect(wrapper.get('.rank-note').text()).toBe('Ranking your tasks…')
    await wrapper.get('#quickTitle').setValue('New one')
    await wrapper.get('#quickAdd').trigger('submit'); await flushPromises()
    finish(answer([row('a'),row('b')])); await flushPromises()
    expect(titles('#nowList').slice(0,2)).toEqual(['Task b','Task a'])
  })
  it('ranks again when the account day changes',async()=>{
    vi.useFakeTimers({toFake:['setInterval','clearInterval']})
    try {
      use([task('a')])
      const fetcher=vi.fn(async()=>answer([row('a')]))
      vi.stubGlobal('fetch',fetcher)
      await open()
      vi.advanceTimersByTime(60000); await flushPromises()
      expect(fetcher).toHaveBeenCalledTimes(1)
      vi.stubGlobal('lifeOsDates',{localDate:()=>new Date(2026,2,21,0,1)})
      vi.advanceTimersByTime(60000); await flushPromises()
      expect(fetcher).toHaveBeenCalledTimes(2)
    } finally { vi.useRealTimers() }
  })
  it('shows at most five tasks and never calls an urgent one able to wait',()=>{
    const many=normalize({tasks:['1','2','3','4','5','6'].map(id=>task(id))}).tasks
    const urgent=splitNow(many,many.map(item=>row(item.id,{band:'overdue'})),'2026-03-19')
    expect([urgent.focus.length,urgent.rest.length,urgent.canWait]).toEqual([5,1,false])
    expect(splitNow(many,many.map(item=>row(item.id)),'2026-03-19').canWait).toBe(true)
    expect(splitNow(many,null,'2026-03-19').canWait).toBe(false)
    const friday=normalize({tasks:[task('1',{repeat:'Daily',skipFriday:true,due:'2026-03-19'})]}).tasks
    expect(splitNow(friday,null,'2026-03-20').focus).toEqual([])
  })
  it('says so when everything can wait',async()=>{
    use([task('a',{due:'2027-03-20'})])
    vi.stubGlobal('fetch',vi.fn(async()=>answer([row('a',{band:'dormant',reason:{code:'dormant',values:{left:365}}})])))
    await open()
    expect(wrapper.get('#emptyState').attributes('hidden')).toBeUndefined()
    expect(wrapper.get('#emptyTitle').text()).toBe('Nothing needs you now')
    expect(wrapper.get('#restSection summary').text()).toBe('1 thing can wait')
  })
  it('words every reason the server can send',()=>{
    const t=(key:string,params:Record<string,unknown>={})=>key.replace(/\{(\w+)\}/g,(_,token:string)=>String(params[token]))
    const say=(code:string,values={})=>reasonText(row('a',{reason:{code,values}}),[{id:'health',name:'Health',color:''}],t,String)
    expect(say('overdue',{days:1})).toBe('Overdue by 1 day')
    expect(say('due_soon',{left:1})).toBe('Due tomorrow')
    expect(say('due_soon',{left:2})).toBe('Due in 2 days')
    expect(say('at_risk',{need:42,left:3})).toBe('At risk: needs 42 days, 3 left')
    expect(say('window',{left:0})).toBe('This opportunity ends today')
    expect(say('window',{left:2})).toBe('This opportunity ends in 2 days')
    expect(say('below_minimum',{dimension:'health'})).toBe('Below your weekly minimum for Health')
    expect(say('unblocks',{title:'File taxes'})).toBe('Do this first. It unblocks: File taxes')
    expect(say('approaching',{left:6})).toBe('Coming up: 6 days left')
    expect(say('open')).toBe('No due date')
  })
})
