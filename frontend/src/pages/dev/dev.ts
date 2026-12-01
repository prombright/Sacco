import type { Sacco } from '@/types'

/** What the developer portal shows about each SACCO */
export interface DevSacco extends Sacco {
  id: number
  domain: string | null
  about: string | null
  status: 'active' | 'paused'
  created_at: string
}

export interface Waiting {
  loans_to_approve: number
  loans_to_pay_out: number
  loans_waiting_guarantors: number
  withdrawals_to_approve: number
  withdrawals_to_pay: number
  members_not_signed_in: number
}

export interface SaccoStats {
  online: number
  members: number
  office_accounts: number
  savings: string
  shares: string
  loans_outstanding: string
  active_loans: number
  arrears: string
  loans_in_arrears: number
  waiting: Waiting
  waiting_total: number
  signed_in_30_days: number
  last_activity: string | null
  funds: { month: string; value: string }[]
}

/** Only on the all-SACCOs live view: which SACCO the person belongs to */
export interface SaccoTag {
  sacco?: string
  sacco_id?: number
  brand_color?: string
}

/** Someone active in the last few minutes */
export interface OnlinePerson extends SaccoTag {
  id: number
  full_name: string
  role: string
  role_label: string
  account_no: string | null
  last_seen_at: string
}

/** A successful sign-in: who, when, from where */
export interface SignIn extends SaccoTag {
  full_name: string
  role: string
  ip: string | null
  user_agent: string | null
  created_at: string
}

/** One thing someone did, in plain words */
export interface DevActivity extends SaccoTag {
  actor: string
  actor_role: string | null
  text: string
  ip: string | null
  at: string
}

/** Short role name for a user role string */
export function roleName(role: string): string {
  return role === 'super_admin' ? 'Super admin' : role === 'admin' ? 'Admin' : role === 'staff' ? 'Staff' : 'Member'
}

/** Initials for an avatar */
export function initials(name: string): string {
  return name.split(' ').map((w) => w[0]).slice(0, 2).join('').toUpperCase()
}

export interface PortalLogRow {
  developer: string
  sacco: string | null
  action: string
  text: string
  details: string
  ip: string | null
  at: string
}

/** Active within the last 5 minutes counts as online now (matches the server's window) */
export function isOnline(at: string | null) {
  if (!at) return false
  return Date.now() - new Date(at.replace(' ', 'T')).getTime() < 5 * 60000
}

export function ago(at: string | null) {
  if (!at) return 'never'
  const mins = Math.round((Date.now() - new Date(at.replace(' ', 'T')).getTime()) / 60000)
  if (mins < 1) return 'just now'
  if (mins < 60) return `${mins} min ago`
  const h = Math.round(mins / 60)
  if (h < 24) return `${h} h ago`
  const d = Math.round(h / 24)
  if (d === 1) return 'yesterday'
  if (d < 45) return `${d} days ago`
  return new Date(at.replace(' ', 'T')).toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric' })
}
