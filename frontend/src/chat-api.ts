import type { HandoffLink } from './chat-history'
import { announceHandoffs } from './spa/handoffs'

const KEYS = ['edi_todos_v1', 'edi_goals_v1', 'daramd_periods_v1', 'edi_notes_v1', 'edi_notepad_v1'] as const
type ChatKey = typeof KEYS[number]
/** One line per change; keys are the saved documents they touch. All of them are applied together. */
export type Proposal = { id: string; keys: ChatKey[]; changes: string[] }
type Change = { value: string; revision: string }
type Mutation = {
  csrf: string
  revisions: Partial<Record<ChatKey, string | null>>
}
export interface BrowserStore {
  flush?(): Promise<unknown>
  csrfToken(): Promise<string>
  mutateItems(keys: ChatKey[], operation: (mutation: Mutation) => Promise<{
    updates: Partial<Record<ChatKey, Change>>
  }>): Promise<unknown>
  sync(): Promise<unknown>
}
export type Translate = (message: string, params?: Record<string, string>) => string
/** What is on screen. The server checks it and reads the record itself. */
export type View = { page: string; id?: string }
export interface Chat {
  message(text: string, view?: View, conversation?: string): Promise<{ reply: string; proposal: Proposal | null; partial?: boolean; conversation?: string }>
  decide(apply: boolean, proposal: Proposal): Promise<{ reply: string; handoffs: HandoffLink[] }>
}
export class ChatResponseError extends Error {
  constructor(message: string, readonly status: number) { super(message) }
}
function object(value: unknown): Record<string, unknown> | null {
  return value && typeof value === 'object' && !Array.isArray(value)
    ? value as Record<string, unknown> : null
}
function proposalFrom(value: unknown): Proposal | null {
  const item = object(value)
  if (!item || typeof item.id !== 'string' || !Array.isArray(item.keys) || !Array.isArray(item.changes) || !item.changes.length ||
      item.keys.some(key => !KEYS.includes(key)) || item.changes.some(change => typeof change !== 'string')) return null
  return { id: item.id, keys: item.keys, changes: item.changes }
}

export function createChat(
  store: BrowserStore, t: Translate, request: typeof fetch,
  refreshGoals: () => void,
): Chat {
  const unreachable = () => t('Could not reach LifeOS. Try again.')
  async function post(
    action: 'message' | 'apply' | 'cancel', body: Record<string, unknown>, csrf?: string,
  ): Promise<{ reply: string; updates?: unknown; proposal?: unknown; habitsChanged?: unknown; handoffs?: unknown; partial?: unknown; conversation?: unknown }> {
    const token = csrf ?? await store.csrfToken()
    const controller = new AbortController()
    const timeout = setTimeout(() => controller.abort(), action==='message'?315000:15000)
    try {
      const response = await request('/assistant-chat.php/' + action, {
        method: 'POST', credentials: 'same-origin', cache: 'no-store', redirect: 'error',
        headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-Token': token },
        body: JSON.stringify(body), signal: controller.signal,
      })
      const data = object(await response.json().catch(() => null))
      if (!response.ok) {
        throw new ChatResponseError(typeof data?.error === 'string' ? data.error : unreachable(), response.status)
      }
      if (!data || typeof data.reply !== 'string') throw new Error(unreachable())
      return { ...data, reply: data.reply }
    } finally { clearTimeout(timeout) }
  }
  return {
    async message(text, view, conversation) {
      await store.flush?.()
      const data = await post('message', { message: text, ...(view && { view }), ...(conversation && { conversation }) })
      const proposal = proposalFrom(data.proposal)
      if (data.proposal != null && !proposal) throw new Error(t('This change could not be prepared. Send the request again.'))
      return { reply: data.reply, proposal, partial: data.partial === true, ...(typeof data.conversation === 'string' && { conversation: data.conversation }) }
    },
    async decide(apply, proposal) {
      if (!apply) return { reply: (await post('cancel', { id: proposal.id })).reply, handoffs: [] }

      // Changes outside the saved documents are announced, so open pages read them again.
      const announce = (result: Awaited<ReturnType<typeof post>>) => {
        if (result.habitsChanged === true) window.dispatchEvent(new Event('lifeos-habits-change'))
        const handoffs = Array.isArray(result.handoffs) ? result.handoffs as HandoffLink[] : []
        if (handoffs.length) announceHandoffs()
        return { reply: result.reply, handoffs }
      }
      if (!proposal.keys.length) return announce(await post('apply', { id: proposal.id, revisions: {} }))
      let confirmed: Awaited<ReturnType<typeof post>> | undefined
      let applyRequested = false
      try {
        // A Todo/Goals iframe may have saved since this shell read its copy.
        // Pull the committed revision *before* entering the mutation queue:
        // sync protects pending/conflicted local edits, and inside the queue
        // it would skip this very document. The server still checks the
        // original revision captured on the proposal, so a change made after
        // the proposal was prepared cannot be silently rebased or overwritten.
        await store.sync()
        await store.mutateItems(proposal.keys, async ({csrf, revisions}) => {
          applyRequested = true
          const seen = Object.fromEntries(proposal.keys.map(key => [key, revisions[key] ?? null]))
          const result = await post('apply', { id: proposal.id, revisions: seen }, csrf)
          const changed = object(result.updates)
          const updates = Object.fromEntries(proposal.keys.map(key => {
            const item = object(changed?.[key])
            if (typeof item?.value !== 'string' || typeof item.revision !== 'string' || !/^[a-f0-9]{64}$/.test(item.revision)) throw new Error(unreachable())
            return [key, { value: item.value, revision: item.revision }]
          }))
          confirmed = result
          return { updates }
        })
      } catch (error) {
        // Keep the existing appStorage queue and conflict protection. If the
        // reply was lost, sync before the user considers submitting again.
        if (applyRequested && (!(error instanceof ChatResponseError) || ![401, 403, 422].includes(error.status))) {
          void Promise.resolve().then(() => store.sync()).catch(() => {})
        }
        throw error
      }
      if (!confirmed) throw new Error(unreachable())
      if (proposal.keys.includes('edi_goals_v1')) refreshGoals()
      return announce(confirmed)
    },
  }
}
