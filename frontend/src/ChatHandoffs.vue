<script setup lang="ts">
import { onBeforeUnmount, onMounted, ref } from 'vue'
import type { Translate } from './chat-api'
import type { HandoffLink } from './chat-history'
import { HANDOFFS_CHANGED, loadHandoff, type Handoff } from './spa/handoffs'

/** Todos handed to an agent from this message, with what the agent is doing now. */
const props = defineProps<{ links: HandoffLink[]; t: Translate }>()
const emit = defineEmits<{ leave: [] }>()
const POLL = 30000
const states = ref<Record<string, string>>({})
let timer: ReturnType<typeof setInterval> | undefined

function describe(handoff: Handoff | null): string {
  const t = props.t
  if (!handoff) return t('Not with an agent anymore')
  if (handoff.stalled) return t('The agent stopped responding')
  if (handoff.state === 'ready') return t('Waiting for an agent')
  if (handoff.state === 'working') return t('An agent is working on it')
  if (handoff.state === 'needs_input') return t('Has a question for you')
  return handoff.purpose === 'plan' ? t('The plan is ready') : t('The agent says it is finished')
}
async function refresh() {
  if (document.hidden) return
  await Promise.all(props.links.map(async link => {
    // A deleted todo, or a lost connection, keeps the last known state.
    try { states.value[link.id] = describe((await loadHandoff(link.id)).handoff) } catch { /* Try again at the next refresh. */ }
  }))
}
onMounted(() => {
  void refresh()
  window.addEventListener(HANDOFFS_CHANGED, refresh)
  timer = setInterval(refresh, POLL)
})
onBeforeUnmount(() => { window.removeEventListener(HANDOFFS_CHANGED, refresh); clearInterval(timer) })
</script>

<template>
  <ul class="ac-handoffs">
    <li v-for="link in links" :key="link.id">
      <a :href="'#todo?task=' + encodeURIComponent(link.id)" @click="emit('leave')"><bdi>{{ link.title }}</bdi></a>
      <small v-if="states[link.id]">{{ states[link.id] }}</small>
    </li>
  </ul>
</template>
