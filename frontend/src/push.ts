import { ref } from 'vue'
import { api } from '@/api'

/**
 * Push alerts on a phone, even when the app is closed. The browser gives a "subscription" (an
 * address plus keys); we hand it to the server, which sends encrypted alerts to it. Each device
 * turns this on for itself.
 */

export type PushState = 'unsupported' | 'off' | 'on' | 'denied' | 'busy'
export const pushState = ref<PushState>('unsupported')
export const pushError = ref('')

export const pushSupported =
  typeof window !== 'undefined' &&
  'serviceWorker' in navigator &&
  'PushManager' in window &&
  'Notification' in window

function urlBase64ToUint8Array(base64: string): Uint8Array {
  const padding = '='.repeat((4 - (base64.length % 4)) % 4)
  const raw = atob((base64 + padding).replace(/-/g, '+').replace(/_/g, '/'))
  const out = new Uint8Array(raw.length)
  for (let i = 0; i < raw.length; i++) out[i] = raw.charCodeAt(i)
  return out
}

/** Work out the current state for this device (called when the profile opens). */
export async function refreshPushState(): Promise<void> {
  if (!pushSupported) {
    pushState.value = 'unsupported'
    return
  }
  if (Notification.permission === 'denied') {
    pushState.value = 'denied'
    return
  }
  try {
    const reg = await navigator.serviceWorker.ready
    const sub = await reg.pushManager.getSubscription()
    pushState.value = sub ? 'on' : 'off'
  } catch {
    pushState.value = 'off'
  }
}

/** Turn alerts on for this device: ask permission, subscribe, tell the server. */
export async function enablePush(): Promise<void> {
  pushError.value = ''
  if (!pushSupported) return
  pushState.value = 'busy'
  try {
    const permission = await Notification.requestPermission()
    if (permission !== 'granted') {
      pushState.value = permission === 'denied' ? 'denied' : 'off'
      if (permission === 'denied') pushError.value = 'Alerts are blocked for this site. Turn them on in your browser settings.'
      return
    }
    const { key, enabled } = await api.get<{ key: string; enabled: boolean }>('/me/push/key')
    if (!enabled || !key) {
      pushState.value = 'off'
      pushError.value = 'Push alerts are not set up on this SACCO yet.'
      return
    }
    const reg = await navigator.serviceWorker.ready
    const sub =
      (await reg.pushManager.getSubscription()) ||
      (await reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: urlBase64ToUint8Array(key) }))
    const json = sub.toJSON()
    await api.post('/me/push/subscribe', { endpoint: json.endpoint, keys: json.keys })
    pushState.value = 'on'
  } catch (e) {
    pushState.value = 'off'
    pushError.value = e instanceof Error ? e.message : 'Could not turn on alerts. Please try again.'
  }
}

/** Turn alerts off for this device. */
export async function disablePush(): Promise<void> {
  pushError.value = ''
  if (!pushSupported) return
  pushState.value = 'busy'
  try {
    const reg = await navigator.serviceWorker.ready
    const sub = await reg.pushManager.getSubscription()
    if (sub) {
      await api.post('/me/push/unsubscribe', { endpoint: sub.endpoint }).catch(() => {})
      await sub.unsubscribe().catch(() => {})
    }
    pushState.value = 'off'
  } catch {
    pushState.value = 'off'
  }
}
