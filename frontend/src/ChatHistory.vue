<script setup lang="ts">
import { nextTick, onMounted, ref, shallowRef } from 'vue'
import type { Translate } from './chat-api'
import { deleteChat, listChats, type SavedChat } from './chat-history'

const props = defineProps<{ t: Translate; current?: string; disabled?: boolean }>()
const emit = defineEmits<{ open: [id: string]; deleted: [id: string] }>()
const chats = shallowRef<SavedChat[]>([])
const loaded = ref(false)
const busy = ref(false)
const failed = ref('')
const heading = ref<HTMLElement>()
const day = new Intl.DateTimeFormat(document.documentElement.lang || undefined, {month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit'})

async function load() {
  failed.value = ''
  try { chats.value = await listChats(); loaded.value = true }
  catch { failed.value = props.t('Could not load your conversations.') }
}
async function remove(chat: SavedChat) {
  if (busy.value || !confirm(props.t('Delete “{title}”? This cannot be undone.', {title: chat.title}))) return
  busy.value = true
  failed.value = ''
  try {
    await deleteChat(chat.id)
    chats.value = chats.value.filter(other => other.id !== chat.id)
    emit('deleted', chat.id)
    await nextTick()
    heading.value?.focus()
  } catch { failed.value = props.t('Could not delete the conversation. Try again.') }
  finally { busy.value = false }
}
onMounted(async () => { await load(); heading.value?.focus() })
</script>

<template>
  <section class="ac-history" aria-labelledby="ac-history-title">
    <h3 id="ac-history-title" ref="heading" tabindex="-1">{{ t('Saved conversations') }}</h3>
    <ul v-if="chats.length">
      <li v-for="chat in chats" :key="chat.id" :class="{'ac-current': chat.id === current}">
        <button type="button" class="ac-history-open" :disabled="busy || disabled" :aria-current="chat.id === current || undefined" @click="emit('open', chat.id)">
          <bdi>{{ chat.title }}</bdi><small>{{ day.format(chat.updated_at) }}</small>
        </button>
        <button type="button" class="ac-icon-button" :disabled="busy || disabled" :aria-label="t('Delete “{title}”', {title: chat.title})" :title="t('Delete')" @click="remove(chat)">
          <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
            <path d="M4 7h16M10 11v6m4-6v6M6 7l1 13h10l1-13M9 7V4h6v3"/></svg>
        </button>
      </li>
    </ul>
    <p v-else-if="loaded">{{ t('Nothing here yet. Each chat is saved when you send its first message.') }}</p>
    <p v-if="failed" role="alert">{{ failed }} <button v-if="!loaded" type="button" class="ac-retry" @click="load">{{ t('Retry') }}</button></p>
  </section>
</template>
