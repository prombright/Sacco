import { defineStore } from 'pinia'
import { ref } from 'vue'
import { api } from '@/api'

/** The number on the app icon (installed app only). Best-effort: unsupported browsers just ignore it. */
function syncBadge(n: number) {
  const nav = navigator as Navigator & { setAppBadge?: (n?: number) => Promise<void>; clearAppBadge?: () => Promise<void> }
  try {
    if (n > 0) nav.setAppBadge?.(n)
    else nav.clearAppBadge?.()
  } catch {
    /* the badge is a nicety; ignore if the browser refuses */
  }
}

export interface Message {
  id: number
  title: string
  body: string
  link: string | null
  kind: string
  read_at: string | null
  created_at: string
  email_status: 'none' | 'queued' | 'sending' | 'sent' | 'failed'
  emailed_at: string | null
}

/**
 * The member's messages from the SACCO, shared by the bell, the Messages page and the
 * text-message banner: checked every 10 seconds, and a new one pops up like an SMS on a phone.
 */
export const useMessages = defineStore('messages', () => {
  const items = ref<Message[]>([])
  const unread = ref(0)
  /** The one showing as a banner */
  const banner = ref<Message | null>(null)
  // The newest message already seen; 0 until the first check
  let seen = 0
  let timer: ReturnType<typeof setInterval> | undefined

  async function load() {
    try {
      const res = await api.get<{ notifications: Message[]; unread: number }>('/me/notifications?limit=30')
      items.value = res.notifications
      unread.value = res.unread
      syncBadge(res.unread) // keep the app-icon count in step with the bell (and clear it when read)
      const newest = res.notifications[0]
      if (newest) {
        // New since the last check, or (on logging in) one that arrived in the last ten minutes
        const fresh = seen
          ? res.notifications.find((m) => m.id > seen && !m.read_at)
          : !newest.read_at && Date.now() - new Date(newest.created_at.replace(' ', 'T')).getTime() < 10 * 60_000 ? newest : undefined
        if (fresh) banner.value = fresh
        seen = Math.max(seen, newest.id)
      } else if (!seen) {
        seen = -1
      }
    } catch {
      // Messages are extra; pages work without them
    }
  }

  /**
   * Near real time: every 10 seconds while the app is on screen, a tiny "anything new?" check
   * (the newest message and the unread count); the messages load only when that changed, and in
   * full once a minute anyway (that also sends the day's reminders and queued emails). Coming back
   * to the app checks at once; a hidden tab doesn't check at all.
   */
  let newest = 0
  let ticks = 0
  async function check() {
    if (document.hidden) return
    ticks++
    try {
      const r = await api.get<{ newest: number; unread: number }>('/me/notifications/latest')
      if (r.newest !== newest || r.unread !== unread.value || ticks % 6 === 0) {
        newest = r.newest
        await load()
      }
    } catch {
      // Messages are extra; pages work without them
    }
  }
  const onShow = () => { if (!document.hidden) check() }

  function start() {
    if (timer) return
    load().then(() => (newest = items.value[0]?.id ?? 0))
    timer = setInterval(check, 10_000)
    document.addEventListener('visibilitychange', onShow)
    window.addEventListener('focus', onShow)
  }

  function stop() {
    clearInterval(timer)
    timer = undefined
    document.removeEventListener('visibilitychange', onShow)
    window.removeEventListener('focus', onShow)
    newest = 0
    ticks = 0
    seen = 0
    items.value = []
    unread.value = 0
    banner.value = null
    syncBadge(0) // clear the app-icon count on logout
  }

  async function markRead(ids?: number[]) {
    await api.post('/me/notifications/read', ids ? { ids } : {})
    await load()
  }

  return { items, unread, banner, load, start, stop, markRead }
})

/** Which group a message belongs to, for the filters */
export function messageGroup(kind: string): 'money' | 'loans' | 'guarantees' | 'office' {
  if (kind.startsWith('guarantee') || kind.startsWith('guarantor')) return 'guarantees'
  if (kind.startsWith('loan') || kind === 'slow_payer' || kind === 'credit_up') return 'loans'
  if (kind === 'accountability') return 'office'
  return 'money'
}
