<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue'
import { CheckCircleIcon, ExclamationTriangleIcon, XMarkIcon } from '@heroicons/vue/24/outline'
import PageHeader from '@/components/PageHeader.vue'
import AmountField from '@/components/AmountField.vue'
import MemberPicker from '@/components/MemberPicker.vue'
import MoneyAccountSelect from '@/components/MoneyAccountSelect.vue'
import { api, ApiError } from '@/api'
import { formatDate, formatMoney } from '@/money'
import { toast } from '@/toast'
import { coins } from '@/motion'
import { useAuth } from '@/stores/auth'
import type { Balances, PickedMember } from '@/types'

/**
 * One sum a member paid in (cash, or a bank deposit the office confirmed), split into savings,
 * shares and a loan repayment. Tick where the money goes and type each amount: the running total
 * beside each line and the difference at the foot show whether the parts match what came in, and
 * it can only be saved when they do.
 */
interface MemberLoan { id: number; loan_no: string; amount: string; status: string; total_left?: string; overdue?: string; next_due_date?: string | null }

const auth = useAuth()
const today = new Date().toLocaleDateString('en-CA')
const member = ref<PickedMember | null>(null)
const balances = ref<Balances | null>(null)
const loans = ref<MemberLoan[]>([])
const form = reactive({ total: '', value_date: today, reference: '', narration: '', money_account_id: '', loan_id: '' as string | number })
const lines = reactive({
  savings: { on: false, amount: '' },
  shares: { on: false, amount: '' },
  loan_principal: { on: false, amount: '' },
  loan_interest: { on: false, amount: '' },
})
type Key = keyof typeof lines
const LABELS: Record<Key, { label: string; hint: string }> = {
  savings: { label: 'Savings', hint: 'Into the member\'s savings' },
  shares: { label: 'Shares', hint: 'Into share capital' },
  loan_principal: { label: 'Loan repayment', hint: 'Off what is owed on the loan' },
  loan_interest: { label: 'Loan interest', hint: 'The loan\'s interest' },
}
const error = ref('')
const done = ref('')
const busy = ref(false)

watch(member, async (m) => {
  balances.value = null
  loans.value = []
  form.loan_id = ''
  if (!m) return
  const res = await api.get<{ balances: Balances; loans: MemberLoan[] }>(`/members/${m.id}`)
  balances.value = res.balances
  loans.value = (res.loans ?? []).filter((l) => l.status === 'active')
  if (loans.value.length === 1) form.loan_id = loans.value[0].id
})

const num = (v: string) => {
  const n = Number(String(v).replace(/[,\s]/g, ''))
  return Number.isFinite(n) && n > 0 ? n : 0
}
const keys = Object.keys(lines) as Key[]
// What each ticked line adds, and the running total after it
const running = computed(() => {
  let sum = 0
  return keys.map((k) => {
    const amount = lines[k].on ? num(lines[k].amount) : 0
    sum += amount
    return { key: k, amount, subtotal: sum }
  })
})
const sum = computed(() => running.value[running.value.length - 1].subtotal)
const total = computed(() => num(form.total))
const diff = computed(() => total.value - sum.value)
const toLoan = computed(() => (lines.loan_principal.on ? num(lines.loan_principal.amount) : 0) + (lines.loan_interest.on ? num(lines.loan_interest.amount) : 0))
const loan = computed(() => loans.value.find((l) => l.id === Number(form.loan_id)) ?? null)
const loanTooMuch = computed(() => !!loan.value?.total_left && toLoan.value > Number(loan.value.total_left))
const ready = computed(() => !!member.value && total.value > 0 && sum.value > 0 && diff.value === 0 && (!toLoan.value || !!loan.value) && !loanTooMuch.value)

function toggle(k: Key) {
  lines[k].on = !lines[k].on
  // The first line ticked takes what is left of the amount received
  if (lines[k].on && !lines[k].amount && diff.value > 0) lines[k].amount = String(diff.value)
}

async function save() {
  error.value = ''
  done.value = ''
  busy.value = true
  try {
    const body: Record<string, unknown> = { ...form, total: total.value }
    for (const k of keys) body[k] = lines[k].on ? num(lines[k].amount) : 0
    if (!toLoan.value) delete body.loan_id
    const res = await api.post<{ balances: Balances; pending_approval?: unknown }>(`/members/${member.value!.id}/payment`, body)
    if (res.pending_approval) {
      reset(true)
      return
    }
    coins()
    done.value = `${formatMoney(String(total.value))} from ${member.value!.full_name} recorded. They have been told.`
    toast(`Payment recorded: ${formatMoney(String(total.value))}`)
    balances.value = res.balances
    reset(false)
    // Refresh what the loan still owes
    const fresh = await api.get<{ loans: MemberLoan[] }>(`/members/${member.value!.id}`)
    loans.value = (fresh.loans ?? []).filter((l) => l.status === 'active')
  } catch (e) {
    error.value = e instanceof ApiError ? e.message : 'The payment couldn\'t be recorded.'
  } finally {
    busy.value = false
  }
}
function reset(all: boolean) {
  Object.assign(form, { total: '', reference: '', narration: '' })
  for (const k of keys) Object.assign(lines[k], { on: false, amount: '' })
  if (all) member.value = null
}
</script>

<template>
  <div>
    <PageHeader eyebrow="Savings &amp; shares" title="Record a payment">
      A member paid in one sum, in cash or by bank deposit you have confirmed. Tick where the money goes and type each amount:
      the running total shows whether it all adds up to what came in, and it saves only when it does.
    </PageHeader>

    <form v-can="'money'" class="mt-5 grid gap-5 lg:grid-cols-[minmax(0,1fr)_20rem]" novalidate @submit.prevent="save">
      <div class="space-y-5">
        <!-- Who, and how much came in -->
        <section class="card space-y-4 p-5">
          <div class="space-y-2">
            <p class="label">Member</p>
            <div v-if="member" class="flex items-center justify-between rounded-xl border border-line p-3">
              <div>
                <p class="font-semibold">{{ member.full_name }} <span class="font-mono text-xs text-gray-500">{{ member.account_no }}</span></p>
                <p v-if="balances" class="text-xs text-gray-600">
                  Savings {{ formatMoney(balances.savings) }} · Shares {{ formatMoney(balances.shares) }}<template v-for="l in loans" :key="l.id"> · {{ l.loan_no }} owes {{ formatMoney(l.total_left ?? '0') }}</template>
                </p>
              </div>
              <button type="button" class="rounded-lg p-1 text-gray-500 hover:bg-gray-100" aria-label="Change member" @click="member = null"><XMarkIcon class="h-5 w-5" /></button>
            </div>
            <MemberPicker v-else placeholder="Search by name or account number" @pick="(m) => (member = m)" />
          </div>
          <AmountField id="rp-total" v-model="form.total" label="Amount received (the total on the slip, or in cash)" :quick="[]" />
        </section>

        <!-- Where it goes -->
        <section class="card p-5">
          <h2 class="font-semibold">Where the money goes</h2>
          <p class="mt-1 text-sm text-gray-600">Tick each part and type its amount. The figure on the right is the total so far.</p>
          <ul class="mt-4 divide-y divide-line">
            <li v-for="r in running" :key="r.key" class="py-3">
              <div class="grid grid-cols-[auto_minmax(0,1fr)] items-center gap-x-3 gap-y-2 sm:grid-cols-[auto_minmax(0,11rem)_minmax(0,1fr)_7.5rem]">
                <input
                  :id="`rp-on-${r.key}`"
                  type="checkbox"
                  class="h-5 w-5 rounded border-gray-300 accent-brand"
                  :checked="lines[r.key].on"
                  :disabled="(r.key === 'loan_principal' || r.key === 'loan_interest') && member !== null && !loans.length"
                  @change="toggle(r.key)"
                />
                <label :for="`rp-on-${r.key}`" class="cursor-pointer">
                  <span class="block text-sm font-semibold">{{ LABELS[r.key].label }}</span>
                  <span class="block text-xs text-gray-500">
                    <template v-if="(r.key === 'loan_principal' || r.key === 'loan_interest') && member && !loans.length">No running loan</template>
                    <template v-else>{{ LABELS[r.key].hint }}</template>
                  </span>
                </label>
                <div class="relative col-span-2 sm:col-span-1">
                  <span class="pointer-events-none absolute inset-y-0 left-3 flex items-center text-xs font-semibold text-gray-500">UGX</span>
                  <input
                    v-model="lines[r.key].amount"
                    class="input pl-12 tabular-nums"
                    inputmode="numeric"
                    autocomplete="off"
                    placeholder="0"
                    :disabled="!lines[r.key].on"
                    :aria-label="`${LABELS[r.key].label} amount`"
                  />
                </div>
                <p class="col-span-2 text-right text-sm tabular-nums sm:col-span-1" :class="r.amount ? 'font-semibold text-ink' : 'text-gray-400'">
                  <span class="text-xs font-normal text-gray-500 sm:hidden">Total so far </span>{{ formatMoney(String(r.subtotal)) }}
                </p>
              </div>
              <!-- Which loan, once a loan line is ticked -->
              <div v-if="r.key === 'loan_interest' && toLoan > 0" class="mt-3 rounded-xl bg-gray-50 p-3 text-sm">
                <label for="rp-loan" class="label">Which loan</label>
                <select id="rp-loan" v-model="form.loan_id" class="input">
                  <option value="" disabled>Choose the loan</option>
                  <option v-for="l in loans" :key="l.id" :value="l.id">{{ l.loan_no }} · {{ formatMoney(l.amount) }} loan · still owes {{ formatMoney(l.total_left ?? '0') }}</option>
                </select>
                <p class="mt-2 text-xs text-gray-600">
                  Repayment and interest go to the loan together as one payment of <strong class="tabular-nums">{{ formatMoney(String(toLoan)) }}</strong>.
                  The loan takes any penalty first, then the interest due, then the rest off what is owed.
                  <template v-if="loan?.next_due_date"> Next due {{ formatDate(loan.next_due_date) }}.</template>
                </p>
                <p v-if="loanTooMuch" class="mt-2 text-xs font-semibold text-red-700">That is more than the {{ formatMoney(loan!.total_left!) }} still owed on {{ loan!.loan_no }}.</p>
              </div>
            </li>
          </ul>
        </section>

        <!-- The details -->
        <section class="card grid gap-4 p-5 sm:grid-cols-2">
          <div><label for="rp-date" class="label">Date received</label><input id="rp-date" v-model="form.value_date" type="date" :max="today" class="input" /></div>
          <MoneyAccountSelect id="rp-money" v-model="form.money_account_id" label="Received into" />
          <div><label for="rp-ref" class="label">Bank slip or receipt no.</label><input id="rp-ref" v-model="form.reference" class="input" maxlength="80" /></div>
          <div><label for="rp-note" class="label">Note <span class="font-normal text-gray-500">(optional)</span></label><input id="rp-note" v-model="form.narration" class="input" maxlength="255" /></div>
        </section>
      </div>

      <!-- The check: stays in view while typing -->
      <aside class="lg:sticky lg:top-20 lg:self-start">
        <section class="card p-5">
          <h2 class="font-semibold">Does it add up?</h2>
          <dl class="mt-3 space-y-2 text-sm">
            <div v-for="r in running.filter((x) => x.amount)" :key="r.key" class="flex justify-between gap-3">
              <dt class="text-gray-600">{{ LABELS[r.key].label }}</dt>
              <dd class="tabular-nums">{{ formatMoney(String(r.amount)) }}</dd>
            </div>
            <div class="flex justify-between gap-3 border-t border-line pt-2 font-semibold">
              <dt>Total of the parts</dt>
              <dd class="tabular-nums">{{ formatMoney(String(sum)) }}</dd>
            </div>
            <div class="flex justify-between gap-3">
              <dt class="text-gray-600">Amount received</dt>
              <dd class="tabular-nums">{{ formatMoney(String(total)) }}</dd>
            </div>
          </dl>
          <p v-if="total > 0 && sum > 0 && diff === 0" class="mt-4 flex items-center gap-2 rounded-lg bg-emerald-50 px-3 py-2 text-sm font-semibold text-emerald-800" role="status">
            <CheckCircleIcon class="h-5 w-5 shrink-0" aria-hidden="true" />It matches
          </p>
          <p v-else-if="total > 0 || sum > 0" class="mt-4 flex items-start gap-2 rounded-lg bg-amber-50 px-3 py-2 text-sm text-amber-900" role="status">
            <ExclamationTriangleIcon class="mt-0.5 h-5 w-5 shrink-0" aria-hidden="true" />
            <span v-if="!total">Enter the amount received.</span>
            <span v-else-if="diff > 0"><strong class="tabular-nums">{{ formatMoney(String(diff)) }}</strong> still to put somewhere.</span>
            <span v-else><strong class="tabular-nums">{{ formatMoney(String(-diff)) }}</strong> more than was received.</span>
          </p>
          <div v-if="error" class="mt-4 rounded-lg bg-red-50 px-3 py-2 text-sm text-red-700" role="alert">{{ error }}</div>
          <p v-if="done" class="mt-4 rounded-lg bg-emerald-50 px-3 py-2 text-sm text-emerald-800">{{ done }}</p>
          <button type="submit" class="btn-primary mt-4 w-full" :disabled="busy || !ready">{{ busy ? 'Saving…' : 'Record the payment' }}</button>
          <p class="mt-2 text-center text-xs text-gray-500">Recorded by {{ auth.user?.full_name }}. The member is told.</p>
        </section>
      </aside>
    </form>
  </div>
</template>
