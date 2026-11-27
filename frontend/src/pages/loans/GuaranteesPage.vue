<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { ArrowRightIcon, UserGroupIcon } from '@heroicons/vue/24/outline'
import { api, ApiError } from '@/api'
import type { LoanStatus } from '@/types'
import { formatDate, formatMoney } from '@/money'
import { loanStatus } from '@/loans'
import PageHeader from '@/components/PageHeader.vue'
import StatusBadge from '@/components/StatusBadge.vue'
import SkeletonRows from '@/components/SkeletonRows.vue'

/**
 * Who I guarantee and for how much, and who guarantees me: the names behind the "held" figure on
 * the dashboard, so a member never has to ask the office why part of their savings is held.
 */
interface Mine {
  id: number
  amount: string
  requested_amount: string | null
  status: 'pending' | 'accepted' | 'declined'
  created_at: string
  responded_at: string | null
  loan_id: number
  loan_no: string
  loan_amount: string
  months: number
  loan_status: LoanStatus
  closed_on: string | null
  borrower_name: string
  held: string
  repaid_percent: number
}
interface Theirs {
  id: number
  amount: string
  requested_amount: string | null
  status: 'pending' | 'accepted' | 'declined'
  responded_at: string | null
  loan_id: number
  loan_no: string
  loan_amount: string
  loan_status: LoanStatus
  closed_on: string | null
  guarantor_name: string
  guarantor_account: string | null
  held: string
}

const mine = ref<Mine[] | null>(null)
const theirs = ref<Theirs[]>([])
const savings = ref('0')
const pledged = ref('0')
const ownHeld = ref('0')
const free = ref('0')
const error = ref('')

const OPEN: LoanStatus[] = ['pending_guarantors', 'pending_approval', 'approved', 'active']

onMounted(async () => {
  try {
    const res = await api.get<{ guarantees: Mine[]; my_guarantors: Theirs[]; savings: string; pledged: string; own_held: string; free_savings: string }>('/me/guarantees')
    mine.value = res.guarantees
    theirs.value = res.my_guarantors ?? []
    savings.value = res.savings
    pledged.value = res.pledged
    ownHeld.value = res.own_held ?? '0'
    free.value = res.free_savings
  } catch (e) {
    error.value = e instanceof ApiError ? e.message : 'Couldn\'t load your guarantees.'
  }
})

const asking = computed(() => (mine.value ?? []).filter((g) => g.status === 'pending' && g.loan_status === 'pending_guarantors'))
const current = computed(() => (mine.value ?? []).filter((g) => g.status === 'accepted' && OPEN.includes(g.loan_status)))
const earlier = computed(() => (mine.value ?? []).filter((g) => !asking.value.includes(g) && !current.value.includes(g)))
const pledgedTotal = computed(() => current.value.reduce((s, g) => s + Number(g.amount), 0))

// My loans that have guarantors, newest first, each with the people behind it
const myLoans = computed(() => {
  const byLoan = new Map<number, { loan_id: number; loan_no: string; loan_amount: string; loan_status: LoanStatus; closed_on: string | null; people: Theirs[] }>()
  for (const g of theirs.value) {
    if (!byLoan.has(g.loan_id)) byLoan.set(g.loan_id, { loan_id: g.loan_id, loan_no: g.loan_no, loan_amount: g.loan_amount, loan_status: g.loan_status, closed_on: g.closed_on, people: [] })
    byLoan.get(g.loan_id)!.people.push(g)
  }
  return [...byLoan.values()]
})
const agreedTotal = (people: Theirs[]) => people.filter((p) => p.status === 'accepted').reduce((s, p) => s + Number(p.amount), 0)

function earlierLabel(g: Mine) {
  if (g.status === 'declined') return { label: 'You declined', style: 'bg-gray-100 text-gray-600' }
  if (g.loan_status === 'closed') return { label: 'Cleared', style: 'bg-emerald-50 text-emerald-700' }
  return { label: loanStatus[g.loan_status].label, style: loanStatus[g.loan_status].style }
}
function answerLabel(p: Theirs) {
  if (p.status === 'accepted') return { label: 'Agreed', style: 'bg-emerald-50 text-emerald-700' }
  if (p.status === 'declined') return { label: 'Declined', style: 'bg-gray-100 text-gray-600' }
  return { label: 'Not answered yet', style: 'bg-amber-50 text-amber-800' }
}
</script>

<template>
  <div>
    <PageHeader eyebrow="My account" title="Guarantees">
      Whose loans you guarantee and for how much, and who guarantees yours. Nothing is taken from your savings: the part you
      guarantee is only held until the loan is repaid, and it gets smaller with every repayment.
    </PageHeader>

    <div v-if="error" class="mt-4 rounded-lg bg-red-50 px-3 py-2 text-sm text-red-700" role="alert">{{ error }}</div>

    <template v-if="mine">
      <!-- Where the held part of my savings goes -->
      <dl class="card mt-5 grid grid-cols-2 divide-line text-sm lg:grid-cols-4 lg:divide-x">
        <div class="p-4">
          <dt class="text-gray-600">My savings</dt>
          <dd class="mt-0.5 text-lg font-semibold tabular-nums">{{ formatMoney(savings) }}</dd>
        </div>
        <div class="p-4">
          <dt class="text-gray-600">Held for people I guarantee</dt>
          <dd class="mt-0.5 text-lg font-semibold tabular-nums" :class="Number(pledged) > 0 ? 'text-red-700' : ''">{{ Number(pledged) > 0 ? '−' : '' }}{{ formatMoney(pledged) }}</dd>
        </div>
        <div class="p-4">
          <dt class="text-gray-600">Held for my own loans</dt>
          <dd class="mt-0.5 text-lg font-semibold tabular-nums" :class="Number(ownHeld) > 0 ? 'text-red-700' : ''">{{ Number(ownHeld) > 0 ? '−' : '' }}{{ formatMoney(ownHeld) }}</dd>
        </div>
        <div class="p-4">
          <dt class="text-gray-600">Free to guarantee</dt>
          <dd class="mt-0.5 text-lg font-semibold tabular-nums">{{ formatMoney(free) }}</dd>
        </div>
      </dl>

      <RouterLink v-if="asking.length" :to="{ name: 'loans' }" class="card-link mt-4 flex items-center justify-between gap-3 border-amber-200 bg-amber-50/50 p-4 text-sm">
        <span><strong class="font-semibold">{{ asking.length }} {{ asking.length === 1 ? 'person has' : 'people have' }}</strong> asked you to guarantee a loan: {{ asking.map((g) => g.borrower_name).join(', ') }}.</span>
        <span class="inline-flex shrink-0 items-center gap-1 font-semibold text-brand">Answer<ArrowRightIcon class="h-4 w-4" aria-hidden="true" /></span>
      </RouterLink>

      <!-- People I guarantee -->
      <h2 class="mt-8 font-semibold">People I guarantee</h2>
      <p class="mt-1 text-sm text-gray-600">
        <template v-if="current.length">You are guaranteeing {{ current.length }} loan{{ current.length === 1 ? '' : 's' }}, {{ formatMoney(String(pledgedTotal)) }} in all when you agreed; {{ formatMoney(pledged) }} of it is still held.</template>
        <template v-else>You aren't guaranteeing anyone's loan right now.</template>
      </p>
      <div v-if="current.length" class="card mt-3 overflow-x-auto">
        <table class="w-full text-sm">
          <thead class="bg-gray-50 text-left text-xs font-medium uppercase tracking-wide text-gray-500">
            <tr>
              <th class="px-3 py-2.5 sm:px-4">Member</th>
              <th class="whitespace-nowrap px-4 py-2.5 text-right">Guaranteed</th>
              <th class="whitespace-nowrap px-4 py-2.5 text-right">Held now</th>
              <th class="px-4 py-2.5 phone-hide">Their loan</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-gray-100">
            <tr v-for="g in current" :key="g.id">
              <td class="px-4 py-3">
                <p class="font-medium">{{ g.borrower_name }}</p>
                <p class="text-xs text-gray-500">{{ g.loan_no }}<template v-if="g.responded_at"> · agreed {{ formatDate(g.responded_at.slice(0, 10)) }}</template></p>
              </td>
              <td class="whitespace-nowrap px-4 py-3 text-right font-semibold tabular-nums">{{ formatMoney(g.amount) }}</td>
              <td class="whitespace-nowrap px-4 py-3 text-right tabular-nums text-red-700">−{{ formatMoney(g.held) }}</td>
              <td class="px-4 py-3 phone-hide">
                <p class="tabular-nums">{{ formatMoney(g.loan_amount) }} over {{ g.months }} month{{ g.months === 1 ? '' : 's' }}</p>
                <template v-if="g.loan_status === 'active'">
                  <div class="mt-1.5 h-1.5 w-32 overflow-hidden rounded-full bg-gray-100" role="img" :aria-label="`${g.repaid_percent}% repaid`">
                    <div class="h-full rounded-full bg-brand" :style="{ width: g.repaid_percent + '%' }" />
                  </div>
                  <p class="mt-0.5 text-xs text-gray-500">{{ g.repaid_percent }}% repaid</p>
                </template>
                <StatusBadge v-else class="mt-1" :label="loanStatus[g.loan_status].label" :style-class="loanStatus[g.loan_status].style" />
              </td>
            </tr>
          </tbody>
        </table>
      </div>

      <details v-if="earlier.length" class="card mt-3 text-sm">
        <summary class="cursor-pointer px-4 py-3 font-medium text-gray-700">Earlier ({{ earlier.length }}): loans repaid, and requests you declined</summary>
        <ul class="divide-y divide-line border-t border-line">
          <li v-for="g in earlier" :key="g.id" class="flex flex-wrap items-center justify-between gap-2 px-4 py-3">
            <div>
              <p class="font-medium">{{ g.borrower_name }}</p>
              <p class="text-xs text-gray-500">
                {{ g.loan_no }} ·
                <template v-if="g.status === 'declined'">asked for {{ formatMoney(g.requested_amount ?? g.amount) }}</template>
                <template v-else>you guaranteed {{ formatMoney(g.amount) }}<template v-if="g.closed_on">, repaid {{ formatDate(g.closed_on) }}</template></template>
              </p>
            </div>
            <StatusBadge :label="earlierLabel(g).label" :style-class="earlierLabel(g).style" />
          </li>
        </ul>
      </details>

      <!-- People who guarantee me -->
      <h2 class="mt-8 font-semibold">People who guarantee my loans</h2>
      <p v-if="!myLoans.length" class="mt-1 text-sm text-gray-600">None of your loans has needed a guarantor.</p>
      <div v-for="l in myLoans" :key="l.loan_id" class="card mt-3">
        <RouterLink :to="{ name: 'loan', params: { id: l.loan_id } }" class="flex flex-wrap items-center justify-between gap-2 border-b border-line px-4 py-3 hover:bg-gray-50">
          <span>
            <span class="font-semibold">{{ l.loan_no }}</span>
            <span class="text-sm text-gray-600"> · {{ formatMoney(l.loan_amount) }} loan · {{ formatMoney(String(agreedTotal(l.people))) }} guaranteed</span>
          </span>
          <StatusBadge :label="loanStatus[l.loan_status].label" :style-class="loanStatus[l.loan_status].style" />
        </RouterLink>
        <ul class="divide-y divide-line text-sm">
          <li v-for="p in l.people" :key="p.id" class="flex flex-wrap items-center justify-between gap-3 px-4 py-3">
            <div class="flex min-w-0 items-center gap-3">
              <span class="inline-flex h-8 w-8 shrink-0 items-center justify-center rounded-full bg-brand/10 text-brand"><UserGroupIcon class="h-4 w-4" aria-hidden="true" /></span>
              <div class="min-w-0">
                <p class="font-medium">{{ p.guarantor_name }}</p>
                <p class="text-xs text-gray-500">
                  <template v-if="p.status === 'accepted'">guarantees {{ formatMoney(p.amount) }}<template v-if="Number(p.held) > 0 && p.held !== p.amount">, {{ formatMoney(p.held) }} of it still held</template></template>
                  <template v-else>asked for {{ formatMoney(p.requested_amount ?? p.amount) }}</template>
                </p>
              </div>
            </div>
            <StatusBadge :label="answerLabel(p).label" :style-class="answerLabel(p).style" />
          </li>
        </ul>
      </div>
    </template>
    <div v-else-if="!error" class="card mt-5"><SkeletonRows :rows="3" /></div>
  </div>
</template>
