import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, expect, it, vi } from 'vitest'
import PlannerNotes from '../src/spa/PlannerNotes.vue'

const t = (key:string, params:Record<string,string> = {}) => key.replace(/\{(\w+)\}/g,(_,name) => params[name])
afterEach(() => vi.unstubAllGlobals())

async function opened(reply:(body?:{discipline:string;note:string}) => unknown) {
  const sent:{discipline:string;note:string}[] = []
  vi.stubGlobal('fetch',vi.fn(async(_url:string, init:RequestInit) => {
    const body = init.body ? JSON.parse(String(init.body)) : undefined
    if (body) sent.push(body)
    const data = reply(body)
    return {ok:!!data,json:async()=>({data})}
  }))
  Object.assign(window,{appStorage:{csrfToken:async()=>'token'}})
  const view = mount(PlannerNotes,{props:{t}})
  const details = view.get('details')
  ;(details.element as HTMLDetailsElement).open = true
  await details.trigger('toggle'); await flushPromises()
  return {view,sent}
}

it('shows only kinds with a note, and saves a changed one', async() => {
  const {view,sent} = await opened(body => [{discipline:'shopping',note:body?.note ?? 'Ask for the size'},{discipline:'tax',note:''}])
  expect(view.findAll('.name').map(item=>item.text())).toEqual(['shopping'])
  await view.get('.name').trigger('click')
  await view.get('textarea').setValue(' Ask for the budget ')
  await view.get('li form').trigger('submit'); await flushPromises()
  expect(sent).toEqual([{discipline:'shopping',note:'Ask for the budget'}])
  expect(view.find('textarea').exists()).toBe(false)
})

it('adds a new kind, and keeps the text when saving fails', async() => {
  const {view} = await opened(body => body ? null : [])
  await view.get('#plannerNoteName').setValue('Home repair')
  await view.get('.add').trigger('submit')
  await view.get('textarea').setValue('Get two quotes')
  await view.get('li form').trigger('submit'); await flushPromises()
  expect(view.get('[role=alert]').text()).toContain('That did not work')
  expect(view.get('textarea').element.value).toBe('Get two quotes')
})
