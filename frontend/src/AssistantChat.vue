<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref, shallowRef, watch } from 'vue'
import { ChatResponseError, type Chat, type Proposal, type Translate, type View } from './chat-api'

import { loadChat, type HandoffLink } from './chat-history'
import ChatHandoffs from './ChatHandoffs.vue'
import ChatHistory from './ChatHistory.vue'
import { useChatVoice } from './useChatVoice'
import AiSwitcher from './spa/AiSwitcher.vue'

const props = defineProps<{ chat: Chat; t: Translate; page?: string; recordId?: string }>()
const t = props.t
const chips = [
  ['What now?', 'What should I do in the next 30 minutes?'],
  ['Add expense', 'I spent 250000 on groceries at the supermarket.'],
  ['Add income', 'Record 5000000 income from freelance work.'],
  ['Budget category', 'Create a Books budget category with a limit of 500000.'],
  ['Add a task', 'I need to remember to call Alex. Put it on my list.'],
  ['Show my tasks', 'Show my tasks'],
  ['Show my goals', 'Show my goals'],
  ['Update a goal', 'I am 30% through my Reading goal. Can you update it?'],
] as const
const dialog = ref<HTMLDialogElement>()
const launcher = ref<HTMLButtonElement>()
const closeButton = ref<HTMLButtonElement>()
const editor = ref<HTMLTextAreaElement>()
const centre = ref<HTMLElement>()
const proposalNode = ref<HTMLElement>()
const input = ref('')
const busy = ref(false)
const opened = ref(false)
const inNotes = ref(false)
const inEditor = ref(false)
const status = ref('')
const retry = shallowRef<(() => Promise<void>) | null>(null)
const proposal = shallowRef<Proposal | null>(null)
const messages = ref<{id: number; kind: 'user' | 'assistant'; text: string; partial?: boolean; handoffs?: HandoffLink[]}[]>([])
/** The saved conversation that the next message continues. */
const conversation = ref<string>()
const browsing = ref(false)
const { listening, toggle: toggleVoice, stop: stopVoice } = useChatVoice(text => {
  const combined = [input.value.trim(), text].filter(Boolean).join(' ')
  if (combined.length > 2000) { show(t('Try a shorter voice message.')); return }
  input.value = combined
}, message => show(t(message)))
const blocked = computed(() => listening.value || busy.value || !!proposal.value)
const voiceLabel = computed(() => t(listening.value ? 'Stop listening' : 'Dictate text'))
let nextId = 0
let previousFocus: HTMLElement | null = null
let previousOverflow = ''
let active = true

function positionDock() {
  const route = (props.page ?? location.hash.replace(/^#\/?/, '').split(/[?&]/)[0]).toLowerCase()
  inNotes.value = route === 'notes'
  inEditor.value = route === 'notepad'
}
watch(() => props.page, positionDock)
onMounted(() => {
  positionDock()
  window.addEventListener('hashchange', positionDock)
})
onBeforeUnmount(() => {
  active = false
  window.removeEventListener('hashchange', positionDock)
  if (opened.value) {
    dialog.value?.close()
    restoreFocus()
  }
})
function bottom() { if (opened.value && centre.value) centre.value.scrollTop = centre.value.scrollHeight }
function append(kind: 'user' | 'assistant', text: string, partial = false, handoffs: HandoffLink[] = []) {
  messages.value = [...messages.value.slice(-19), {id: ++nextId, kind, text, partial, handoffs}]
  void nextTick(bottom)
}
function show(value = '', action: (() => Promise<void>) | null = null) {
  status.value = value
  retry.value = action
}
async function refocus() {
  await nextTick()
  if (!opened.value || !active) return
  if (proposal.value) proposalNode.value?.focus()
  else if (!window.matchMedia('(pointer:coarse)').matches) editor.value?.focus()
  else closeButton.value?.focus()
  bottom()
}
function restoreFocus() {
  if (!opened.value) return
  stopVoice()
  opened.value = false
  document.documentElement.style.overflow = previousOverflow
  if (previousFocus?.isConnected && previousFocus !== document.body) previousFocus.focus()
  else launcher.value?.focus()
}
async function open() {
  if (!dialog.value || opened.value) return
  previousFocus = document.activeElement instanceof HTMLElement ? document.activeElement : null
  previousOverflow = document.documentElement.style.overflow
  dialog.value.showModal()
  opened.value = true
  document.documentElement.style.overflow = 'hidden'
  await nextTick()
  if (!opened.value) return
  if (window.matchMedia('(pointer:coarse)').matches || blocked.value) closeButton.value?.focus()
  else editor.value?.focus()
  bottom()
}
async function startNew() {
  if (blocked.value) return
  messages.value = []
  conversation.value = undefined
  browsing.value = false
  show()
  await refocus()
}
async function openSaved(id: string) {
  if (blocked.value) return
  busy.value = true
  show(t('Loading…'))
  try {
    const saved = await loadChat(id)
    if (!active) return
    messages.value = saved.messages.map(message => ({id: ++nextId, kind: message.role, text: message.content, partial: message.partial, handoffs: message.handoffs}))
    conversation.value = id
    browsing.value = false
    show()
  } catch {
    if (active) show(t('Could not open this conversation. Try again.'))
  } finally {
    busy.value = false
    await refocus()
  }
}
function forget(id: string) {
  if (conversation.value !== id) return
  conversation.value = undefined
  messages.value = []
}
async function fill(prompt: string) {
  if (blocked.value) return
  input.value = t(prompt)
  await nextTick()
  editor.value?.focus()
  editor.value?.setSelectionRange(input.value.length, input.value.length)
}
function enter(event: KeyboardEvent) {
  if (event.key !== 'Enter' || event.shiftKey || event.isComposing || event.keyCode === 229) return
  event.preventDefault()
  void submit(input.value.trim())
}
async function submit(message: string, repeat = false): Promise<void> {
  if (blocked.value || !message) return
  busy.value = true
  input.value = ''
  browsing.value = false
  if (!repeat) append('user', message)
  show(t('Sending…'))
  try {
    const view: View | undefined = props.page ? { page: props.page, ...(props.recordId && { id: props.recordId }) } : undefined
    const result = await props.chat.message(message, view, conversation.value)
    if (!active) return
    append('assistant', result.reply, result.partial)
    conversation.value = result.conversation
    proposal.value = result.proposal
    show()
  } catch (error) {
    if (!active) return
    stopVoice()
    const response = error instanceof ChatResponseError ? error : null
    const canRetry = !response || response.status >= 500 || response.status === 429
    // Preserve the text for non-retriable errors; the user can edit it.
    if (!canRetry) input.value = message
    // Deleted in another tab: sending again starts a new conversation.
    if (response?.status === 404) conversation.value = undefined
    show(response?.message ?? t('Could not reach LifeOS. Try again.'), canRetry ? () => submit(message, true) : null)
  } finally {
    busy.value = false
    await refocus()
  }
}
async function decide(apply: boolean) {
  const item = proposal.value
  if (busy.value || !item) return
  stopVoice()
  busy.value = true
  show(t(apply ? 'Applying change…' : 'Cancelling…'))
  try {
    const reply = await props.chat.decide(apply, item)
    if (!active) return
    proposal.value = null
    show()
    append('assistant', reply.reply, false, reply.handoffs)
  } catch (error) {
    if (!active) return
    // Never replay an apply after a lost response. The server may have
    // consumed the proposal and committed the change before the link failed.
    proposal.value = null
    show(error instanceof ChatResponseError && error.status < 500
      ? error.message
      : t(apply
        ? 'LifeOS could not verify the saved change. Check the workspace before trying again.'
        : 'No confirmation received. Check the workspace before retrying.'))
  } finally {
    busy.value = false
    await refocus()
  }
}
</script>

<template>
  <div class="ac-dock" :class="{'ac-notes': inNotes, 'ac-editor': inEditor}">
    <button ref="launcher" type="button" class="ac-launch" aria-haspopup="dialog"
      :aria-expanded="opened" aria-controls="workspace-assistant"
      :aria-label="t('Open LifeOS chat')" :title="t('Open LifeOS chat')" @click="open">
      <svg width="23" height="23" viewBox="0 0 24 24" fill="none" stroke="currentColor"
        stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
        <path d="M20 11.5a7.5 7.5 0 0 1-7.5 7.5H5l1.5-3A7.5 7.5 0 1 1 20 11.5Z"/><path d="M9 10h6m-6 3h4"/>
      </svg>
    </button>
  </div>
  <dialog ref="dialog" id="workspace-assistant" class="ac-dialog" :class="{'ac-engaged': messages.length || browsing}"
    aria-labelledby="ac-title" aria-describedby="ac-description" @close="restoreFocus">
    <header class="ac-header">
      <span class="ac-badge">
        <svg width="23" height="23" viewBox="0 0 24 24" fill="none" stroke="currentColor"
          stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
          <path d="M20 11.5a7.5 7.5 0 0 1-7.5 7.5H5l1.5-3A7.5 7.5 0 1 1 20 11.5Z"/><path d="M9 10h6m-6 3h4"/>
        </svg>
      </span>
      <div class="ac-header-text">
        <h2 id="ac-title">{{ t('LifeOS chat') }}</h2>
        <p id="ac-description">{{ t('Your workspace assistant') }}</p>
      </div>
      <button v-if="messages.length" type="button" class="ac-icon-button" :disabled="blocked" :aria-label="t('New conversation')" :title="t('New conversation')" @click="startNew">
        <svg width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
          <path d="M12 5H6a2 2 0 0 0-2 2v11a2 2 0 0 0 2 2h11a2 2 0 0 0 2-2v-6M10 14l.8-3.2L18.5 3l2.5 2.5-7.8 7.7Z"/></svg>
      </button>
      <button type="button" class="ac-icon-button" :disabled="blocked" :aria-pressed="browsing" :aria-label="t('Saved conversations')" :title="t('Saved conversations')" @click="browsing = !browsing">
        <svg width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
          <path d="M4 12a8 8 0 1 0 2.5-5.8L4 8.5M4 4v4.5h4.5M12 8v4.5l3 1.8"/></svg>
      </button>
      <button ref="closeButton" type="button" class="ac-icon-button"
        :aria-label="t('Close LifeOS chat')" :title="t('Close LifeOS chat')" @click="dialog?.close()">
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor"
          stroke-width="1.8" stroke-linecap="round" aria-hidden="true"><path d="m6 6 12 12M18 6 6 18"/></svg>
      </button>
    </header>
    <AiSwitcher class="ac-model" feature="chat" :t="t" :disabled="busy || !!proposal" @changed="show()"/>
    <div ref="centre" class="ac-centre">
      <ChatHistory v-if="browsing" :t="t" :current="conversation" :disabled="blocked" @open="openSaved" @deleted="forget"/>
      <section v-if="!browsing && !messages.length" class="ac-intro">
        <p class="ac-intro-copy">{{ t('Describe what you need. Your message goes to your AI provider. Changes require confirmation.') }}</p>
        <div class="ac-chips">
          <button v-for="[label, prompt] in chips" :key="label" type="button" class="ac-chip"
            :disabled="blocked" @click="fill(prompt)">{{ t(label) }}</button>
        </div>
      </section>
      <div v-show="!browsing" class="ac-transcript" role="log" aria-live="polite" :aria-label="t('Conversation')">
        <article v-for="message in messages" :key="message.id" class="ac-message" :class="'ac-' + message.kind">
          <span class="ac-speaker">{{ message.kind === 'user' ? t('You') : 'LifeOS' }}</span>
          <p class="ac-bubble" dir="auto">{{ message.text }}</p>
          <small v-if="message.partial" class="ac-partial">{{ t('Partial answer: this question reached its limit.') }}</small>
          <ChatHandoffs v-if="message.handoffs?.length" :links="message.handoffs" :t="t" @leave="dialog?.close()"/>
        </article>
      </div>
      <section v-if="proposal" ref="proposalNode" class="ac-proposal" tabindex="-1">
        <strong>{{ proposal.changes.length === 1 ? t('Proposed change') : t('{count} proposed changes', {count: String(proposal.changes.length)}) }}</strong>
        <p v-if="proposal.changes.length === 1" dir="auto">{{ proposal.changes[0] }}</p>
        <ol v-else class="ac-changes"><li v-for="(change, index) in proposal.changes" :key="index" dir="auto">{{ change }}</li></ol>
        <div class="ac-proposal-actions">
          <button type="button" class="ac-confirm" :disabled="busy" @click="decide(true)">{{ proposal.changes.length === 1 ? t('Confirm change') : t('Confirm all') }}</button>
          <button type="button" class="ac-cancel" :disabled="busy" @click="decide(false)">{{ t('Cancel') }}</button>
        </div>
      </section>
    </div>
    <footer class="ac-footer">
      <small class="ac-privacy">{{ t('Relevant workspace data may be sent to your configured AI provider. Secret notes and credentials are excluded.') }}</small>
      <form class="ac-form" :aria-busy="busy" @submit.prevent="submit(input.trim())">
        <textarea ref="editor" v-model="input" class="ac-input" :disabled="blocked"
          :aria-label="t('Message LifeOS…')" :placeholder="t('Message LifeOS…')"
          dir="auto" rows="1" maxlength="2000" @keydown="enter"/>
        <button type="button" class="ac-icon-button ac-voice" :aria-label="voiceLabel" :title="voiceLabel"
          :aria-pressed="listening" :disabled="busy || !!proposal" @click="show(); toggleVoice()">
          <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" aria-hidden="true">
            <rect v-if="listening" x="6" y="6" width="12" height="12" rx="3" fill="currentColor"/>
            <g v-else><rect x="9" y="3" width="6" height="12" rx="3"/><path d="M5 11a7 7 0 0 0 14 0M12 18v3m-3 0h6"/></g>
          </svg>
        </button>
        <button type="submit" class="ac-send" :disabled="blocked || !input.trim()"
          :aria-label="t('Send message')" :title="t('Send message')">
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor"
            stroke-width="1.8" stroke-linecap="round" aria-hidden="true"><path d="M12 19V5m-6 6 6-6 6 6"/></svg>
        </button>
      </form>
      <div class="ac-status-row">
        <p class="ac-status" role="status">{{ listening ? t('Listening…') : status }}</p>
        <button v-if="retry" type="button" class="ac-retry" :disabled="busy" @click="retry?.()">{{ t('Retry') }}</button>
      </div>
    </footer>
  </dialog>
</template>

<style scoped>
.ac-model { flex:none; padding:4px 15px; border-bottom:1px solid var(--border); }
/* Choosing a model takes the conversation's place until it is settled. */
.ac-model[open] { flex:1; min-height:0; overflow-y:auto; overscroll-behavior:contain; }
.ac-model[open] + .ac-centre { display:none; }
.ac-dialog:has(.ac-model[open]) { height:min(600px, calc(100dvh - 44px)); }
.ac-voice { background:var(--surface-2); color:var(--text); height:43px; }
.ac-voice[aria-pressed="true"] { background:var(--accent); color:var(--bg); }
.ac-voice:disabled { opacity:.45; }
.ac-privacy { display:block; margin:.4rem 0; font-size:.75rem; line-height:1.5; color:var(--text-secondary); }
</style>
