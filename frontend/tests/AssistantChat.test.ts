import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import AssistantChat from '../src/AssistantChat.vue'
import { ChatResponseError, type Chat, type Proposal } from '../src/chat-api'

type Decision = Awaited<ReturnType<Chat['decide']>>
let wrapper: VueWrapper
const proposal: Proposal = { id: '1', keys: ['edi_todos_v1'], changes: ['<b>Call Zoë</b>'] }
beforeEach(() => {
  vi.stubGlobal('matchMedia', () => ({ matches: false }))
  Object.defineProperties(HTMLDialogElement.prototype, {
    showModal: { configurable: true, value() { this.open = true } },
    close: { configurable: true, value() { this.open = false; this.dispatchEvent(new Event('close')) } },
  })
})
afterEach(() => {
  wrapper?.unmount()
  document.body.replaceChildren()
  vi.unstubAllGlobals()
})

function setup(chat: Chat, t = (text: string) => text) {
  wrapper = mount(AssistantChat, {props: { chat, t }, attachTo: document.body})
  return wrapper
}
async function send(w: VueWrapper, text = 'Add task: Call Alex') {
  await w.get('.ac-input').setValue(text)
  await w.get('form').trigger('submit')
  await flushPromises()
}

describe('assistant component', () => {
  it('says what is on screen and marks a partial answer', async () => {
    const message = vi.fn(async () => ({reply: 'Half of it', proposal: null, partial: true}))
    const w = setup({message, decide: vi.fn()})
    await w.setProps({page: 'todo', recordId: 'one'})
    await send(w, 'Explain this')
    expect(message).toHaveBeenCalledExactlyOnceWith('Explain this', {page: 'todo', id: 'one'}, undefined)
    expect(w.get('.ac-partial').text()).toContain('Partial answer')
  })
  it('puts focus back on the launcher and restores the original scroll lock', async () => {
    const w = setup({message: vi.fn(), decide: vi.fn()})
    document.documentElement.style.overflow = 'auto'
    const launcher = w.get<HTMLButtonElement>('.ac-launch')
    launcher.element.focus()
    await launcher.trigger('click')
    await flushPromises()
    expect(launcher.attributes('aria-expanded')).toBe('true')
    expect(document.activeElement).toBe(w.get('.ac-input').element)
    expect(document.documentElement.style.overflow).toBe('hidden')
    await w.get('[aria-label="Close LifeOS chat"]').trigger('click')
    expect(launcher.attributes('aria-expanded')).toBe('false')
    expect(document.activeElement).toBe(launcher.element)
    expect(document.documentElement.style.overflow).toBe('auto')
  })

  it('does not apply before confirmation, renders proposal text safely and locks double-submit', async () => {
    let finish!: (value: Decision) => void
    const decide = vi.fn(() => new Promise<Decision>(resolve => { finish = resolve }))
    const w = setup({message: vi.fn(async () => ({reply: 'Review', proposal})), decide})
    await send(w)
    expect(decide).not.toHaveBeenCalled()
    expect(w.get('.ac-proposal').text()).toContain(proposal.changes[0])
    expect(w.find('.ac-proposal b').exists()).toBe(false)
    expect(w.get('.ac-input').attributes('disabled')).toBeDefined()
    await w.get('.ac-confirm').trigger('click')
    await w.get('.ac-confirm').trigger('click')
    expect(decide).toHaveBeenCalledExactlyOnceWith(true, proposal)
    finish({reply: 'Task saved', handoffs: []})
    await flushPromises()
    expect(w.find('.ac-confirm').exists()).toBe(false)
    expect(w.get('.ac-transcript').text()).toContain('Task saved')
  })

  it('lists several changes under one decision', async () => {
    const several = {...proposal, changes: ['Add to Todo inbox: “Tax”', 'Ask an agent to plan “Tax”']}
    const decide = vi.fn(async () => ({reply: 'Saved', handoffs: []}))
    const w = setup({message: vi.fn(async () => ({reply: 'Review', proposal: several})), decide})
    await send(w)
    expect(w.findAll('.ac-changes li').map(item => item.text())).toEqual(several.changes)
    expect(w.get('.ac-confirm').text()).toBe('Confirm all')
    await w.get('.ac-confirm').trigger('click')
    expect(decide).toHaveBeenCalledExactlyOnceWith(true, several)
  })

  it('cancels the proposal and exposes localized controls', async () => {
    const decide = vi.fn(async () => ({reply: 'Cancelled', handoffs: []}))
    const w = setup({message: vi.fn(async () => ({reply: 'Confirm?', proposal})), decide},
      text => text === 'Open LifeOS chat' ? 'Ouvrir la discussion' : text)
    expect(w.get('.ac-launch').attributes('aria-label')).toBe('Ouvrir la discussion')
    await send(w,'Add task: Call Zoë')
    expect(w.get('.ac-input').attributes('dir')).toBe('auto')
    await w.get('.ac-cancel').trigger('click')
    await flushPromises()
    expect(decide).toHaveBeenCalledExactlyOnceWith(false, proposal)
    expect(w.get('.ac-transcript').text()).toContain('Cancelled')
  })

  it.each([new Error('lost response'), new ChatResponseError('Already changed',409)])(
    'does not offer mutation retry after %s', async error => {
      const decide = vi.fn(async () => { throw error })
      const w = setup({message: vi.fn(async () => ({reply: 'Review', proposal})), decide})
      await send(w)
      await w.get('.ac-confirm').trigger('click')
      await flushPromises()
      expect(w.find('.ac-retry').exists()).toBe(false)
      expect(w.find('.ac-confirm').exists()).toBe(false)
      expect(w.get('.ac-status').text()).toMatch(/Check the workspace|Already changed/)
      expect(decide).toHaveBeenCalledOnce()
    },
  )

  it('does not submit IME composition or Shift+Enter', async () => {
    const message = vi.fn(async () => ({reply: 'Ok', proposal: null}))
    const w = setup({message, decide: vi.fn()})
    const input = w.get('.ac-input')
    await input.setValue('My tasks')
    await input.trigger('keydown', {key: 'Enter', isComposing:true})
    await input.trigger('keydown', {key: 'Enter', shiftKey:true})
    expect(message).not.toHaveBeenCalled()
    await input.trigger('keydown', {key: 'Enter'})
    await flushPromises()
    expect(message).toHaveBeenCalledExactlyOnceWith('My tasks', undefined, undefined)
  })
})

it('dictates finalized segments into an editable existing draft and sends only when asked', async () => {
  let session: any
  vi.stubGlobal('webkitSpeechRecognition', class {
    lang = ''
    continuous = false
    onresult: any
    onend: any
    start() { session = this }
    stop() { this.onend() }
    abort() {}
  })
  const message = vi.fn().mockResolvedValue({reply:'OK',proposal:null})
  const w = setup({message,decide:vi.fn()})
  await w.get('.ac-launch').trigger('click')
  expect(w.find('.ac-footer select').exists()).toBe(false)
  expect(w.findAll('.ac-form button')).toHaveLength(2)
  await w.get('.ac-input').setValue('Existing draft')
  await w.get('.ac-voice').trigger('click')
  expect(session.lang).toBe('en-US')
  expect(session.continuous).toBe(true)
  session.onresult({resultIndex:0,results:[{0:{transcript:'ignore interim'},isFinal:false},{0:{transcript:'first part'},isFinal:true}]})
  session.onresult({resultIndex:2,results:[{}, {}, {0:{transcript:'second part'},isFinal:true}]})
  await w.get('.ac-voice').trigger('click')
  await flushPromises()
  expect(w.get<HTMLTextAreaElement>('.ac-input').element.value).toBe('Existing draft first part second part')
  expect(message).not.toHaveBeenCalled()
  await w.get('.ac-input').setValue('Edited draft')
  await w.get('form').trigger('submit')
  await flushPromises()
  expect(message).toHaveBeenCalledExactlyOnceWith('Edited draft', undefined, undefined)
})

it('recovers from voice network errors and ignores stale callbacks', async () => {
  const sessions: any[] = []
  vi.stubGlobal('SpeechRecognition', class {
    onresult: any
    onerror: any
    start() { sessions.push(this) }
    abort() {}
  })
  const message = vi.fn().mockResolvedValue({reply:'OK',proposal:null})
  const w = setup({message,decide:vi.fn()})
  await w.get('.ac-launch').trigger('click')
  await w.get('.ac-voice').trigger('click')
  sessions[0].onerror({error:'network'})
  await flushPromises()
  expect(w.get('.ac-status').text()).toContain('could not connect')
  expect(w.get('.ac-input').attributes('disabled')).toBeUndefined()
  await w.get('.ac-voice').trigger('click')
  sessions[0].onresult({results:[[{transcript:'stale'}]]})
  sessions[1].onresult({results:[[{transcript:'new message'}]]})
  await flushPromises()
  expect(w.get<HTMLTextAreaElement>('.ac-input').element.value).toBe('new message')
  expect(message).not.toHaveBeenCalled()
})


it('recognizes French when the interface is French', async () => {
  const previous = document.documentElement.lang
  const sessions: any[] = []
  vi.stubGlobal('SpeechRecognition', class {
    lang = ''
    onresult: any
    onend: any
    start() { sessions.push(this) }
    abort() {}
    stop() { this.onend() }
  })
  try {
    document.documentElement.lang = 'fr'
    const w = setup({message:vi.fn(),decide:vi.fn()})
    await w.get('.ac-launch').trigger('click')
    await w.get('.ac-voice').trigger('click')
    expect(sessions[0].lang).toBe('fr-FR')
  } finally { document.documentElement.lang = previous }
})
