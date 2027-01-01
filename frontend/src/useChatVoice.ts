import { onBeforeUnmount, ref } from 'vue'

interface Recognizer {
  lang: string
  continuous: boolean
  interimResults: boolean
  onresult: (event: {resultIndex?: number; results: ArrayLike<ArrayLike<{transcript:string}> & {isFinal?: boolean}>}) => void
  onerror: (event?: {error?: string}) => void
  onend: () => void
  start(): void
  stop?(): void
  abort(): void
}

/** Speech becomes editable text; nothing is sent until the user sends it. */
export function useChatVoice(dictate: (text:string) => void, error: (message:string) => void) {
  const browser = window as Window & {
    SpeechRecognition?: new() => Recognizer
    webkitSpeechRecognition?: new() => Recognizer
  }
  const Recognition = browser.SpeechRecognition ?? browser.webkitSpeechRecognition
  const listening = ref(false)
  let current: Recognizer | undefined

  function clearSession() {
    const session = current
    current = undefined
    listening.value = false
    return session
  }

  function stop() {
    try { clearSession()?.abort() } catch { /* Already stopped. */ }
  }

  function toggle() {
    if (listening.value) {
      // A deliberate stop keeps finalized speech. Closing/unmounting aborts.
      if (current?.stop) try { current.stop() } catch { stop() }
      else stop()
      return
    }
    if (!Recognition) return error('Voice input is unavailable in this browser.')
    let session: Recognizer
    try { session = new Recognition() } catch { error('Check microphone access and try again.'); return }
    current = session
    listening.value = true
    session.lang = document.documentElement.lang === 'fr' ? 'fr-FR' : 'en-US'
    session.continuous = true
    session.interimResults = false
    let received = false
    session.onend = () => {
      if (current !== session) return
      clearSession()
      if (!received) error('No speech detected. Try again.')
    }
    session.onerror = event => {
      if (current !== session) return
      clearSession()
      if (event?.error === 'aborted') return
      if (event?.error === 'no-speech') return error('No speech detected. Try again.')
      if (event?.error === 'network') return error('Voice recognition could not connect. Try again or type your message.')
      error('Check microphone access and try again.')
    }
    session.onresult = event => {
      if (current !== session) return
      const parts: string[] = []
      for (let i = event.resultIndex ?? 0; i < event.results.length; i++) {
        const result = event.results[i]
        if (result?.isFinal !== false && result?.[0]?.transcript.trim()) parts.push(result[0].transcript.trim())
      }
      if (!parts.length) return
      received = true
      dictate(parts.join(' '))
    }
    try { session.start() } catch { session.onerror() }
  }

  onBeforeUnmount(stop)
  return { listening, toggle, stop }
}
