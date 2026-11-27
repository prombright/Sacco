<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { MagnifyingGlassIcon, PrinterIcon } from '@heroicons/vue/24/outline'
import { api, ApiError } from '@/api'
import { ask } from '@/confirm'
import { toast } from '@/toast'
import { formatDate } from '@/money'
import { useAuth } from '@/stores/auth'
import { downloadLoginList, downloadSignInSlips, type SignInSlip } from '@/documents'
import PageHeader from '@/components/PageHeader.vue'
import EmptyState from '@/components/EmptyState.vue'

/**
 * Members who have never signed in, and slips to hand them: each slip carries where to go, what to
 * sign in with and a fresh temporary password. Making slips replaces the temporary passwords of
 * those chosen (they have never used them), so print and hand out the newest slips only.
 */
interface Row { id: number; full_name: string; account_no: string | null; employee_no: string | null; email: string | null; department: string | null; position: string | null; phone: string | null; created_at: string }

const auth = useAuth()
const rows = ref<Row[] | null>(null)
const total = ref(0)
const signedIn = ref(0)
const q = ref('')
const department = ref('')
const picked = ref<Set<number>>(new Set())
const error = ref('')
const busy = ref(false)
// Slips to cut out and hand over, one list for the office's file, or both (same passwords)
const printAs = ref<'slips' | 'list' | 'both'>('both')

async function load() {
  error.value = ''
  try {
    const res = await api.get<{ members: Row[]; total: number; signed_in: number }>('/members/not-signed-in')
    rows.value = res.members
    total.value = res.total
    signedIn.value = res.signed_in
    picked.value = new Set([...picked.value].filter((id) => res.members.some((m) => m.id === id)))
  } catch (e) {
    error.value = e instanceof ApiError ? e.message : 'Couldn\'t load the members.'
  }
}
onMounted(load)

const departments = computed(() => [...new Set((rows.value ?? []).map((r) => r.department).filter((d): d is string => !!d))].sort())
const shown = computed(() => {
  const term = q.value.trim().toLowerCase()
  return (rows.value ?? []).filter((m) =>
    (!department.value || m.department === department.value) &&
    (!term || m.full_name.toLowerCase().includes(term) || (m.account_no ?? '').toLowerCase().includes(term) || (m.employee_no ?? '').toLowerCase().includes(term)))
})
const allShownPicked = computed(() => shown.value.length > 0 && shown.value.every((m) => picked.value.has(m.id)))
function toggleAll() {
  const next = new Set(picked.value)
  if (allShownPicked.value) shown.value.forEach((m) => next.delete(m.id))
  else shown.value.forEach((m) => next.add(m.id))
  picked.value = next
}
function toggle(id: number) {
  const next = new Set(picked.value)
  if (next.has(id)) next.delete(id)
  else next.add(id)
  picked.value = next
}
const percent = computed(() => (total.value ? Math.round((signedIn.value / total.value) * 100) : 0))

async function make() {
  const n = picked.value.size
  if (!n) return
  const ok = await ask(`Make sign-in details for ${n} member${n === 1 ? '' : 's'}? Each gets a new temporary password, so any slip printed for them before stops working. Hand out these new slips.`)
  if (!ok) return
  busy.value = true
  error.value = ''
  try {
    const res = await api.post<{ slips: SignInSlip[]; url: string }>('/members/sign-in-slips', { ids: [...picked.value] })
    const url = res.url && !/localhost|127\.0\.0\.1/.test(res.url) ? res.url : window.location.origin + import.meta.env.BASE_URL.replace(/\/$/, '')
    const who = { sacco: auth.sacco, user: auth.user?.full_name ?? null }
    if (printAs.value !== 'list') await downloadSignInSlips(res.slips, url, who)
    if (printAs.value !== 'slips') await downloadLoginList(res.slips, url, who)
    toast(`Sign-in details made for ${res.slips.length} member${res.slips.length === 1 ? '' : 's'}. Print them and hand them out.`)
    picked.value = new Set()
  } catch (e) {
    error.value = e instanceof ApiError ? e.message : 'The slips couldn\'t be made.'
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <div>
    <PageHeader title="Sign-in slips">
      Members who have never signed in. Tick them (the box at the top ticks everyone), then print their sign-in details as slips to cut out, as one list for the office's file, or both. Each has where to go, what to sign in with, and a temporary password they replace with their own the first time.
    </PageHeader>

    <section v-if="rows" class="card mt-5 p-5">
      <div class="flex flex-wrap items-baseline justify-between gap-2">
        <p class="text-sm text-gray-600"><span class="text-2xl font-semibold tabular-nums text-ink">{{ signedIn }}</span> of {{ total }} members have signed in</p>
        <p class="text-sm font-semibold tabular-nums text-brand">{{ percent }}%</p>
      </div>
      <div class="mt-2 h-2.5 overflow-hidden rounded-full bg-gray-100" role="progressbar" :aria-valuenow="percent" aria-valuemin="0" aria-valuemax="100" aria-label="Members who have signed in">
        <div class="h-full rounded-full bg-brand transition-all" :style="{ width: percent + '%' }" />
      </div>
    </section>

    <div class="mt-5 flex flex-wrap items-end gap-3">
      <div class="relative min-w-[14rem] flex-1 sm:max-w-sm">
        <label for="slip-q" class="label">Find</label>
        <MagnifyingGlassIcon class="pointer-events-none absolute bottom-2.5 left-3 h-4 w-4 text-gray-400" aria-hidden="true" />
        <input id="slip-q" v-model="q" type="search" class="input pl-9" placeholder="Name, account or employee number" />
      </div>
      <div v-if="departments.length" class="w-48">
        <label for="slip-dept" class="label">Department</label>
        <select id="slip-dept" v-model="department" class="input">
          <option value="">All</option>
          <option v-for="d in departments" :key="d" :value="d">{{ d }}</option>
        </select>
      </div>
      <div v-can="'members'" class="w-44 sm:ml-auto">
        <label for="slip-as" class="label">Print as</label>
        <select id="slip-as" v-model="printAs" class="input">
          <option value="both">Slips and a list</option>
          <option value="slips">Slips to cut out</option>
          <option value="list">One list (PDF)</option>
        </select>
      </div>
      <button v-can="'members'" type="button" class="btn-primary" :disabled="busy || !picked.size" @click="make">
        <PrinterIcon class="h-4 w-4" aria-hidden="true" />{{ busy ? 'Making them…' : picked.size ? `Make for ${picked.size} member${picked.size === 1 ? '' : 's'}` : 'Make sign-in details' }}
      </button>
    </div>

    <div v-if="error" class="mt-4 rounded-lg bg-red-50 px-3 py-2 text-sm text-red-700" role="alert">{{ error }}</div>

    <div v-if="rows && shown.length" class="card mt-4 overflow-x-auto">
      <table class="w-full text-sm">
        <thead class="bg-gray-50 text-left text-xs font-medium uppercase tracking-wide text-gray-500">
          <tr>
            <th class="w-10 px-4 py-2.5"><input type="checkbox" class="h-4 w-4 rounded border-gray-300" :checked="allShownPicked" aria-label="Choose everyone shown" @change="toggleAll" /></th>
            <th class="px-4 py-2.5">Member</th>
            <th class="px-4 py-2.5">Signs in with</th>
            <th class="px-4 py-2.5 phone-hide">Department</th>
            <th class="px-4 py-2.5 phone-hide">Added</th>
          </tr>
        </thead>
        <tbody class="divide-y divide-gray-100">
          <tr v-for="m in shown" :key="m.id" class="cursor-pointer" :class="picked.has(m.id) ? 'bg-brand/5' : ''" @click="toggle(m.id)">
            <td class="px-4 py-3"><input type="checkbox" class="h-4 w-4 rounded border-gray-300" :checked="picked.has(m.id)" :aria-label="`Choose ${m.full_name}`" @click.stop @change="toggle(m.id)" /></td>
            <td class="px-4 py-3">
              <p class="font-medium">{{ m.full_name }}</p>
              <p class="font-mono text-xs text-gray-500">{{ m.account_no }}</p>
            </td>
            <td class="px-4 py-3 font-mono text-xs">{{ m.employee_no || m.email || '—' }}</td>
            <td class="px-4 py-3 phone-hide">{{ m.department ?? '—' }}</td>
            <td class="px-4 py-3 phone-hide">{{ formatDate(m.created_at.slice(0, 10)) }}</td>
          </tr>
        </tbody>
      </table>
    </div>
    <div v-else-if="rows" class="card mt-4">
      <EmptyState :title="rows.length ? 'Nobody matches' : 'Everyone has signed in'" :text="rows.length ? 'Try another name or department.' : 'Every active member has signed in at least once.'" />
    </div>
    <div v-else-if="!error" class="card mt-4 h-48 animate-pulse" aria-hidden="true" />
  </div>
</template>
