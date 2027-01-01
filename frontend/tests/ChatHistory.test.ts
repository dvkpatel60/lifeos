import { afterEach, beforeEach, expect, it, vi } from 'vitest'
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import AssistantChat from '../src/AssistantChat.vue'

let wrapper: VueWrapper
const calls: [string, string][] = []
let handoff: unknown = {state: 'ready', purpose: 'plan', stalled: false}
const saved = {id: 'c1', title: 'Plan my week', updated_at: 1767300000000, messages: [
  {role: 'user', content: 'Plan my week', partial: false, handoffs: []},
  {role: 'assistant', content: 'Queued.', partial: true, handoffs: [{id: 'a/b', title: 'Tax'}]},
]}
beforeEach(() => {
  calls.length = 0
  vi.stubGlobal('matchMedia', () => ({matches: false}))
  vi.stubGlobal('confirm', () => true)
  vi.stubGlobal('appStorage', {csrfToken: async () => 'token'})
  vi.stubGlobal('fetch', vi.fn(async (url: string, options: RequestInit = {}) => {
    calls.push([options.method ?? 'GET', url])
    const data = url.startsWith('/todo-handoffs.php') ? {handoff, activity: []}
      : options.method === 'DELETE' ? null : url.includes('?id=') ? saved : [saved]
    return new Response(JSON.stringify({data}))
  }))
  Object.defineProperties(HTMLDialogElement.prototype, {
    showModal: {configurable: true, value() { this.open = true }},
    close: {configurable: true, value() { this.open = false; this.dispatchEvent(new Event('close')) }},
  })
})
afterEach(() => { wrapper?.unmount(); document.body.replaceChildren(); vi.unstubAllGlobals() })

const t = (text: string, params: Record<string, string> = {}) => text.replace(/\{(\w+)\}/g, (_, key) => params[key])
async function open(message = vi.fn(async () => ({reply: 'Ok', proposal: null, conversation: 'c1'}))) {
  wrapper = mount(AssistantChat, {props: {chat: {message, decide: vi.fn()}, t}, attachTo: document.body})
  await wrapper.get('.ac-launch').trigger('click')
  await flushPromises()
  return message
}
const button = (name: string) => wrapper.get(`button[aria-label="${name}"]`)
async function send(text: string) {
  await wrapper.get('.ac-input').setValue(text)
  await wrapper.get('form').trigger('submit')
  await flushPromises()
}

it('continues one conversation until a new one is started', async () => {
  const message = await open()
  await send('One'); await send('Two')
  await button('New conversation').trigger('click')
  await flushPromises()
  expect(wrapper.findAll('.ac-message')).toHaveLength(0)
  await send('Three')
  expect(message.mock.calls.map(call => (call as unknown[])[2])).toEqual([undefined, 'c1', undefined])
})

it('opens a saved conversation with the live state of its handoffs', async () => {
  const message = await open()
  await button('Saved conversations').trigger('click'); await flushPromises()
  await wrapper.get('.ac-history-open').trigger('click'); await flushPromises()
  expect(wrapper.find('.ac-history').exists()).toBe(false)
  expect(wrapper.findAll('.ac-bubble').map(item => item.text())).toEqual(['Plan my week', 'Queued.'])
  expect(wrapper.get('.ac-handoffs a').attributes('href')).toBe('#todo?task=a%2Fb')
  expect(wrapper.get('.ac-handoffs').text()).toContain('Waiting for an agent')
  handoff = {state: 'needs_input', purpose: 'plan', stalled: false}
  window.dispatchEvent(new Event('lifeos-handoffs-change')); await flushPromises()
  expect(wrapper.get('.ac-handoffs').text()).toContain('Has a question for you')
  await send('And then?')
  expect((message.mock.calls[0] as unknown[])[2]).toBe('c1')
})

it('deletes a conversation after asking, and forgets it when it is open', async () => {
  const message = await open()
  await send('One')
  await button('Saved conversations').trigger('click'); await flushPromises()
  vi.stubGlobal('confirm', () => false)
  await button('Delete “Plan my week”').trigger('click'); await flushPromises()
  expect(calls.some(([method]) => method === 'DELETE')).toBe(false)
  vi.stubGlobal('confirm', () => true)
  await button('Delete “Plan my week”').trigger('click'); await flushPromises()
  expect(calls.at(-1)).toEqual(['DELETE', '/assistant-chats.php?id=c1'])
  expect(wrapper.get('.ac-history').text()).toContain('Nothing here yet')
  await send('Two')
  expect((message.mock.calls[1] as unknown[])[2]).toBeUndefined()
})
