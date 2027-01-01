/** Conversations saved in LifeOS. */
export type HandoffLink = { id: string; title: string }
export type SavedChat = { id: string; title: string; updated_at: number }
export type SavedMessage = { role: 'user' | 'assistant'; content: string; partial: boolean; handoffs: HandoffLink[] }

const URL_PATH = '/assistant-chats.php'
const appStorage = () => (window as unknown as {appStorage: {csrfToken(): Promise<string>}}).appStorage

async function request<T>(url: string, options: RequestInit = {}): Promise<T> {
  const response = await fetch(url, {cache: 'no-store', ...options, headers: {Accept: 'application/json', ...options.headers}})
  const body = response.ok ? await response.json() : null
  if (!body || !('data' in body)) throw new Error('Conversations unavailable')
  return body.data
}
const one = (id: string) => URL_PATH + '?id=' + encodeURIComponent(id)
export const listChats = () => request<SavedChat[]>(URL_PATH)
export const loadChat = (id: string) => request<SavedChat & {messages: SavedMessage[]}>(one(id))
export const deleteChat = async (id: string) =>
  request<null>(one(id), {method: 'DELETE', headers: {'X-CSRF-Token': await appStorage().csrfToken()}})
