import axios, { AxiosError } from 'axios'
import { netDone, netStart } from '@/motion'

/**
 * The API client. Every reply is { success, data } or { success: false, message, errors };
 * call sites get `data` back, or an ApiError carrying the message to show.
 */

export const http = axios.create({
  baseURL: import.meta.env.BASE_URL + 'api',
  withCredentials: true,
  headers: { 'Content-Type': 'application/json' },
})

let csrfToken: string | null = null
export function setCsrfToken(token: string | null) {
  csrfToken = token
}
// The developer portal logs in separately (its own session), so it has its own token
let devCsrfToken: string | null = null
export function setDevCsrfToken(token: string | null) {
  devCsrfToken = token
}
const isDev = (url?: string) => !!url && url.startsWith('/dev/')

http.interceptors.request.use((config) => {
  const token = isDev(config.url) ? devCsrfToken : csrfToken
  if (token && config.method && config.method.toLowerCase() !== 'get') {
    config.headers['X-CSRF-Token'] = token
  }
  return config
})

export class ApiError extends Error {
  constructor(
    message: string,
    public status: number,
    public errors: Record<string, string> = {},
  ) {
    super(message)
  }
}

/** Called when the API says the session is gone, or the password must be changed first */
let onAuthProblem: (status: number, code?: string) => void = () => {}
export function handleAuthProblems(handler: typeof onAuthProblem) {
  onAuthProblem = handler
}

// Background checks (the bell, the menu counts) don't move the progress bar
const isBackground = (url: string) => /^\/(me\/notifications|office\/counts)/.test(url)

async function request<T>(method: string, url: string, body?: unknown, params?: Record<string, unknown>): Promise<T> {
  const tracked = !isBackground(url)
  if (tracked) netStart()
  try {
    const res = await http.request({ method, url, data: body, params })
    // Big money: kept for a second office person (Waiting for approval), not done yet
    if (res.status === 202 && res.data?.data?.pending_approval) {
      const { toast } = await import('@/toast')
      toast(`Sent for a second approval: ${res.data.data.pending_approval.summary}`)
    }
    return res.data.data as T
  } catch (e) {
    const err = e as AxiosError<{ message?: string; errors?: Record<string, string> }>
    const status = err.response?.status ?? 0
    const payload = err.response?.data
    // The developer portal deals with its own login
    if (!isDev(url) && (status === 401 || payload?.errors?.code === 'session_expired' || payload?.errors?.code === 'must_change_password' || payload?.errors?.code === 'two_step_required')) {
      onAuthProblem(payload?.errors?.code === 'session_expired' ? 419 : status, payload?.errors?.code)
    }
    throw new ApiError(
      payload?.message ?? (status === 0 ? 'Can\'t reach the server. Check your connection.' : 'Something went wrong.'),
      status,
      payload?.errors ?? {},
    )
  } finally {
    if (tracked) netDone()
  }
}

export const api = {
  get: <T>(url: string, params?: Record<string, unknown>) => request<T>('get', url, undefined, params),
  post: <T>(url: string, body?: unknown) => request<T>('post', url, body),
  patch: <T>(url: string, body?: unknown) => request<T>('patch', url, body),
  delete: <T>(url: string, body?: unknown) => request<T>('delete', url, body),
}
