<script setup lang="ts">
import Crumbs from '@/components/Crumbs.vue'
import SkeletonRows from '@/components/SkeletonRows.vue'
import { toast } from '@/toast'
import AmountWords from '@/components/AmountWords.vue'
import CreditBadge from '@/components/CreditBadge.vue'
import { downloadGuaranteeForm, downloadLoanForm, downloadLoanLetter, type GuaranteeFormData, type LoanForm } from '@/documents'
import MoneyAccountSelect from '@/components/MoneyAccountSelect.vue'
import { ask } from '@/confirm'
import { computed, reactive, ref, watch } from 'vue'
import { CheckCircleIcon, DocumentTextIcon, ExclamationTriangleIcon, ChevronDownIcon, ShieldCheckIcon, TrashIcon, XCircleIcon } from '@heroicons/vue/24/outline'
import { useRoute, useRouter } from 'vue-router'
import { api, ApiError } from '@/api'
import { useAuth } from '@/stores/auth'
import type { Installment, Loan, LoanCharge, LoanPayment, LoanSecurity, PaymentReceipt, PickedMember, LoanGuarantor } from '@/types'
import { formatDate, formatMoney } from '@/money'
import { guarantorStatus, loanStatus, creditSummary, loanFigures } from '@/loans'
import StatusBadge from '@/components/StatusBadge.vue'
import Modal from '@/components/Modal.vue'
import MemberPicker from '@/components/MemberPicker.vue'
import Money from '@/components/Money.vue'
import SecurityFields from '@/components/SecurityFields.vue'

/** One loan. The borrower can cancel it or ask another guarantor; admins move it along. */
const route = useRoute()
const auth = useAuth()
const id = Number(route.params.id)

const loan = ref<Loan | null>(null)
const error = ref('')

const isOwner = computed(() => loan.value?.user_id === auth.user?.id)
// Admins handle other people's loans, never their own
// Office staff never act on their own loan, from either of their accounts
const canAdmin = computed(() => auth.isAdmin && !isOwner.value && loan.value?.user_id !== auth.user?.linked_member_id)
const today = new Date().toLocaleDateString('en-CA')

async function load() {
  try {
    loan.value = (await api.get<{ loan: Loan }>(`/loans/${id}`)).loan
  } catch (e) {
    error.value = e instanceof ApiError ? e.message : 'Couldn\'t load this loan.'
  }
}
load()

// --- Actions: each opens a small form in a dialog --------------------------------------

type Dialog = 'reject' | 'disburse' | 'payment' | 'reverse' | 'deletePayment' | 'deleteLoan' | 'guarantor' | 'settle' | 'waive' | 'approve' | null | 'replace' | 'security' | 'paper' | 'months' | 'more'
const dialog = ref<Dialog>(null)
// Guarantors who have agreed (one is enough to apply when they cover the loan; the office may ask for more)
const agreedGuarantors = computed(() => (loan.value?.guarantors ?? []).filter((g) => g.status === 'accepted').length)
// The tick and cross list of whether the borrower qualifies: folded away until it is opened
const showChecks = ref(false)
const form = reactive({ note: '', date: today, reference: '', amount: '', reason: '', message: '', money_account_id: '' })
const newGuarantor = ref<(PickedMember & { amount: string }) | null>(null)
const reversing = ref<LoanPayment | null>(null)
const waiving = ref<LoanCharge | null>(null)
const formError = ref('')
const replacing = ref<LoanGuarantor | null>(null)
const busy = ref(false)

function open(d: Dialog, payment?: LoanPayment) {
  Object.assign(form, { note: '', date: today, reference: '', amount: '', reason: '' })
  newGuarantor.value = null
  reversing.value = payment ?? null
  formError.value = ''
  if (d === 'payment' && loan.value?.position) form.amount = loan.value.position.next_due_amount
  // Need more guarantors: suggest the loan type's usual number, and always more than have agreed
  if (d === 'more' && loan.value) form.amount = String(Math.max(loan.value.usual_guarantors, agreedGuarantors.value + 1))
  if (d === 'approve' && loan.value) {
    const fee = loan.value.fee_from_savings ? 0 : Number(loan.value.processing_fee || 0)
    form.message = `Your loan ${loan.value.loan_no} of ${formatMoney(loan.value.amount)} has been approved. `
      + `Please pick up your cheque${fee ? ` for ${formatMoney(String(Number(loan.value.amount) - fee))} (after the ${formatMoney(loan.value.processing_fee)} processing fee)` : ''} from the SACCO office.`
  }
  dialog.value = d
}

/** What the short note says after each action */
const DONE: Record<string, string> = {
  more: 'Sent back to the borrower to ask more guarantors; they have been told',
  approve: 'Loan approved; the member has been told',
  disburse: 'Payout recorded; the repayment schedule has started',
  payment: 'Repayment recorded',
  reverse: 'Repayment reversed',
  reject: 'Loan rejected; the member has been told',
  settle: 'Loan paid off',
  waive: 'Penalty waived',
  guarantor: 'Your colleague has been asked',
  replace: 'The new guarantor has been asked',
  paper: 'The signed guarantee is recorded',
  months: 'The loan\'s duration is changed; the borrower has been told',
  '': 'Done',
}

// --- How long the loan runs: the super admin sets it, with a preview first --------------

interface MonthsQuote {
  months: number
  before: number
  monthly: string
  monthly_before: string
  interest: string
  interest_before: string
  last_due: string | null
  paid_out: boolean
  over_type_max: number | null
  product_name: string | null
}
const newMonths = ref('')
const monthsQuote = ref<MonthsQuote | null>(null)
const monthsQuoteError = ref('')
let monthsTimer: ReturnType<typeof setTimeout> | undefined
function openMonths() {
  open('months')
  newMonths.value = String(loan.value?.months ?? '')
  monthsQuote.value = null
  monthsQuoteError.value = ''
}
watch(newMonths, (v) => {
  clearTimeout(monthsTimer)
  monthsQuote.value = null
  monthsQuoteError.value = ''
  const m = Number(v)
  if (dialog.value !== 'months' || !loan.value || !Number.isInteger(m) || m < 1 || m === loan.value.months) return
  monthsTimer = setTimeout(async () => {
    try {
      monthsQuote.value = (await api.post<{ quote: MonthsQuote }>(`/loans/${loan.value!.id}/months`, { months: m, preview: true })).quote
    } catch (e) {
      monthsQuoteError.value = e instanceof ApiError ? e.message : ''
    }
  }, 250)
})

// --- Guarantors on paper: the printed form, and recording it once signed ------------------

/** The guarantee form for members who can't guarantee online: for one guarantor asked, or with their part blank */
const makingForm = ref(false)
async function guaranteeForm(g?: LoanGuarantor) {
  if (!loan.value) return
  makingForm.value = true
  try {
    const data = await api.get<GuaranteeFormData>(`/loans/${loan.value.id}/guarantee-form`, g ? { guarantor: g.id } : {})
    await downloadGuaranteeForm(data, { sacco: auth.sacco, user: auth.user?.full_name ?? null })
  } catch (e) {
    error.value = e instanceof ApiError ? e.message : 'Couldn\'t make the form.'
  } finally {
    makingForm.value = false
  }
}
/** Record a signed form: for a guarantor already asked (their name and amount filled in), or someone new */
function openPaper(g?: LoanGuarantor) {
  open('paper')
  if (g) newGuarantor.value = { id: g.guarantor_id, full_name: g.full_name, account_no: g.account_no, amount: String(Math.round(Number(g.requested_amount ?? g.amount))) }
  else if (loan.value?.guarantee_shortfall) form.amount = String(Math.round(Number(loan.value.guarantee_shortfall.amount)))
}

// The super admin's delete: gone as if never made, the member isn't told (the audit log keeps it)
const router = useRouter()
const canDelete = computed(() => auth.isSuperAdmin && canAdmin.value)
async function remove(path: string) {
  formError.value = ''
  busy.value = true
  try {
    const res = await api.delete<{ loan?: Loan; pending_approval?: unknown } | null>(path, { reason: form.reason })
    const whole = dialog.value === 'deleteLoan'
    dialog.value = null
    if (res && 'pending_approval' in res && res.pending_approval) return
    if (whole) {
      toast('Loan deleted. The member was not told.')
      await router.replace(auth.isAdmin ? { name: 'admin-loans' } : { name: 'loans' })
      return
    }
    if (res && res.loan) loan.value = res.loan
    else await load()
    toast('Repayment deleted. The member was not told.')
  } catch (e) {
    formError.value = e instanceof ApiError ? e.message : 'Something went wrong. Please try again.'
  } finally {
    busy.value = false
  }
}

async function act(path: string, body: Record<string, unknown> = {}, confirmText?: string) {
  if (confirmText && !await ask(confirmText)) return
  formError.value = ''
  error.value = ''
  busy.value = true
  try {
    const res = await api.post<{ loan: Loan; receipt?: PaymentReceipt } | null>(path, body)
    if (res && 'loan' in res) loan.value = res.loan
    else await load()
    receipt.value = res && 'receipt' in res ? res.receipt ?? null : null
    toast(DONE[dialog.value ?? ''] ?? 'Done')
    dialog.value = null
  } catch (e) {
    const message = e instanceof ApiError ? e.message : 'Something went wrong. Please try again.'
    if (dialog.value) formError.value = message
    else error.value = message
  } finally {
    busy.value = false
  }
}

// --- Repayments: a live preview while typing, and a receipt after ----------------------

/** Exactly what the repayment being typed would do (worked out by the server, then undone) */
const preview = ref<PaymentReceipt | null>(null)
const previewError = ref('')
/** The last repayment recorded on this page */
const receipt = ref<PaymentReceipt | null>(null)
let previewTimer: ReturnType<typeof setTimeout> | undefined
watch(() => [dialog.value, form.amount, form.date], () => {
  clearTimeout(previewTimer)
  preview.value = null
  previewError.value = ''
  if (dialog.value !== 'payment' || !loan.value || !Number(form.amount.replace(/[,\s]/g, ''))) return
  previewTimer = setTimeout(async () => {
    try {
      preview.value = (await api.get<{ receipt: PaymentReceipt | null }>(`/loans/${loan.value!.id}/payment-preview`, { amount: form.amount, paid_on: form.date })).receipt
    } catch (e) {
      previewError.value = e instanceof ApiError ? e.message : ''
    }
  }, 300)
})

// --- Schedule ------------------------------------------------------------------------

const schedule = computed<Installment[]>(() => loan.value?.installments?.length ? loan.value.installments : (loan.value?.projected ?? []))
/** What a month asked for: worked out afresh each month on what is owed then */
const demandedOf = (i: Installment) => Number(i.demanded ?? Number(i.principal) + Number(i.interest))
/** What was paid in that month */
const paidIn = (i: Installment) => Number(i.paid_in_month ?? Number(i.principal_paid ?? 0) + Number(i.interest_paid ?? 0) - Number(i.capitalised ?? 0))
const isPaid = (i: Installment) => {
  if (!i.principal_paid && i.paid_in_month === undefined) return false
  if (i.month_over && Number(i.short ?? 0) === 0 && i.demanded !== undefined && i.demanded !== null) return true
  return demandedOf(i) > 0 && paidIn(i) >= demandedOf(i)
}
/** The first instalment not fully paid: the one to pay next */
/** Months already over are done with (paid, or settled into what is owed): the next one is still to come */
const isDone = (i: Installment) => !!i.month_over || isPaid(i)
const nextNumber = computed(() => (loan.value?.installments?.length ? schedule.value.find((i) => !isDone(i))?.number ?? null : null))
/** Long schedules show what's late and the next six; the rest on request */
const showAll = ref(false)
const shown = computed(() => {
  if (showAll.value || schedule.value.length <= 12 || !loan.value?.installments?.length) return schedule.value
  // Months still behind, then what comes next
  const behind = schedule.value.findIndex((i) => i.month_over && Number(i.short ?? 0) > 0 && !i.cleared_on)
  const from = Math.max(0, behind >= 0 ? behind : schedule.value.findIndex((i) => !isDone(i)))
  return schedule.value.slice(from, from + 6)
})
/** What was paid against each instalment, and the loan's balance once it is paid (principal left) */
const paidOn = (i: Installment) => paidIn(i)
const balanceAfter = computed(() => {
  let left = Number(loan.value?.amount ?? 0)
  const out: Record<number, number> = {}
  for (const i of schedule.value) {
    left -= Number(i.principal) - Number(i.capitalised ?? 0)
    out[i.number] = i.balance_after !== undefined && i.balance_after !== null ? Number(i.balance_after) : Math.max(0, left)
  }
  return out
})
/** This month: the first month not over yet */
const current = computed(() => (loan.value?.installments ?? []).find((i) => !i.month_over) ?? null)
/** Months whose unpaid interest was added to what is owed, newest first */
const added = computed(() => (loan.value?.installments ?? []).filter((i) => Number(i.capitalised ?? 0) > 0).reverse())
const monthName = (d: string) => new Date(d + 'T00:00:00').toLocaleDateString('en-GB', { month: 'long', year: 'numeric' })
const nextAfter = (i: Installment) => (loan.value?.installments ?? []).find((x) => x.number === i.number + 1) ?? null
function installmentState(i: Installment) {
  if (!i.principal_paid && i.paid_in_month === undefined) return null
  const due = demandedOf(i)
  const paid = paidIn(i)
  if (i.month_over && Number(i.short ?? 0) > 0) {
    return i.cleared_on
      ? { label: `Short by ${formatMoney(String(i.short))} · caught up`, style: 'text-gray-600' }
      : { label: `Short by ${formatMoney(String(i.short))} · behind`, style: 'text-red-700' }
  }
  if (paid >= due) return { label: 'Paid', style: 'text-green-700' }
  if (i.due_date < today) return { label: paid > 0 ? 'Part paid · overdue' : 'Overdue', style: 'text-red-700' }
  return paid > 0 ? { label: 'Part paid', style: 'text-gray-700' } : { label: '', style: '' }
}

// --- Loan security (collateral) ---------------------------------------------------------

const SECURITY_KINDS = ['Land title', 'Car logbook', 'Household items', 'Business equipment', 'Fixed deposit', 'Other']
const blankSecurity = () => ({ kind: '', description: '', value: '', reference: '', kept_at: '' })
const security = reactive(blankSecurity())
/** In the payout dialog: whether a security is being recorded with it */
const withSecurity = ref(false)
const figures = computed(() => (loan.value ? loanFigures(loan.value) : null))
const securityTotal = computed(() => (loan.value?.securities ?? []).filter((x) => !x.returned_on).reduce((sum, x) => sum + Number(x.value ?? 0), 0))

function openSecurity() {
  Object.assign(security, blankSecurity())
  formError.value = ''
  dialog.value = 'security'
}

/** Saves the security being typed; true when it worked (or nothing was typed) */
async function saveSecurity(): Promise<boolean> {
  if (!loan.value) return false
  try {
    const res = await api.post<{ securities: LoanSecurity[] }>(`/loans/${loan.value.id}/securities`, { ...security })
    loan.value.securities = res.securities
    Object.assign(security, blankSecurity())
    return true
  } catch (e) {
    formError.value = e instanceof ApiError ? e.message : 'Couldn\'t save the security.'
    return false
  }
}

async function addSecurity() {
  busy.value = true
  if (await saveSecurity()) dialog.value = null
  busy.value = false
}

/** Payout, with the security first when one was filled in */
async function disburse() {
  if (!loan.value) return
  formError.value = ''
  if (withSecurity.value) {
    busy.value = true
    const ok = await saveSecurity()
    busy.value = false
    if (!ok) return
    withSecurity.value = false
  }
  await act(`/loans/${loan.value.id}/disburse`, { disbursed_on: form.date, reference: form.reference, money_account_id: form.money_account_id })
}

async function securityAction(x: LoanSecurity, action: 'return' | 'remove') {
  if (!loan.value) return
  const text = action === 'return'
    ? `Mark "${x.kind}: ${x.description}" as handed back to ${loan.value.borrower_name}?`
    : `Remove "${x.kind}: ${x.description}"? Only do this if it was entered by mistake.`
  if (!await ask(text)) return
  error.value = ''
  try {
    const res = action === 'return'
      ? await api.post<{ securities: LoanSecurity[] }>(`/loans/${loan.value.id}/securities/${x.id}/return`, {})
      : await api.delete<{ securities: LoanSecurity[] }>(`/loans/${loan.value.id}/securities/${x.id}`)
    loan.value.securities = res.securities
  } catch (e) {
    error.value = e instanceof ApiError ? e.message : 'Something went wrong. Please try again.'
  }
}

const letter = () => downloadLoanLetter(loan.value!, { sacco: auth.sacco, user: auth.user?.full_name ?? null })

/** The loan form, made once the loan is paid out (not for loans brought in from the old records) */
const hasForm = computed(() => !!loan.value?.disbursed_on && loan.value.source !== 'old_records' && (isOwner.value || canAdmin.value))
const makingLoanForm = ref(false)
async function loanForm() {
  if (!loan.value) return
  makingLoanForm.value = true
  try {
    const { form } = await api.get<{ form: LoanForm }>(`/loans/${loan.value.id}/form`)
    await downloadLoanForm(form, { sacco: auth.sacco, user: auth.user?.full_name ?? null })
  } catch (e) {
    error.value = e instanceof ApiError ? e.message : 'The loan form couldn\'t be made.'
  } finally {
    makingLoanForm.value = false
  }
}
</script>

<template>
  <div>
    <!-- Office: Dashboard › Loans › Loan applications › the borrower › the loan. Members: My loans › the loan -->
    <Crumbs
      :trail="
        canAdmin
          ? loan ? [{ label: loan.borrower_name, to: { name: 'member', params: { id: loan.user_id } } }, { label: loan.loan_no }] : []
          : [{ label: 'My loans', to: { name: 'loans' } }, ...(loan ? [{ label: loan.loan_no }] : [])]
      "
    />

    <div v-if="error" class="mt-4 rounded-lg bg-red-50 px-3 py-2 text-sm text-red-700" role="alert">{{ error }}</div>

    <div v-if="!loan && !error" class="mt-4 space-y-4" aria-busy="true">
      <div class="h-8 w-64 animate-pulse rounded-lg bg-gray-100" />
      <div class="card h-40 animate-pulse" />
      <div class="card"><SkeletonRows :rows="6" /></div>
    </div>
    <template v-if="loan">
      <div class="mt-3 flex flex-wrap items-start justify-between gap-3">
        <div>
          <h1 class="text-2xl font-bold tabular-nums"><Money :value="loan.amount" /> <span class="font-normal text-gray-500">over {{ loan.months }} months</span></h1>
          <p class="mt-1 text-sm text-gray-600">
            {{ loan.loan_no }}<template v-if="loan.product_name"> · {{ loan.product_name }}</template><template v-if="!isOwner"> · {{ loan.borrower_name }} (<span class="font-mono">{{ loan.borrower_account_no }}</span>)</template>
            · {{ loan.purpose }} · {{ loan.interest_rate_monthly }}% a month, reducing balance
          </p>
        </div>
        <div class="flex flex-wrap items-center gap-2">
          <button v-if="loan.status === 'approved' && (isOwner || auth.isAdmin)" type="button" class="btn-secondary" @click="letter">
            <DocumentTextIcon class="h-4 w-4" aria-hidden="true" />Approval letter
          </button>
          <StatusBadge :label="loanStatus[loan.status].label" :style-class="loanStatus[loan.status].style" />
          <button v-if="canDelete" type="button" class="btn-ghost px-2 py-1 !text-red-700" @click="open('deleteLoan')"><TrashIcon class="h-4 w-4" aria-hidden="true" />Delete loan</button>
        </div>
      </div>

      <!-- The loan form: the SACCO's approved form, made when the loan was paid out -->
      <div
        v-if="hasForm"
        class="card mt-5 flex flex-wrap items-center gap-4 p-4"
        :class="route.query.form ? '!border-brand ring-2 ring-brand/15' : ''"
      >
        <span class="grid h-11 w-11 shrink-0 place-items-center rounded-xl bg-brand/10 text-brand"><DocumentTextIcon class="h-6 w-6" aria-hidden="true" /></span>
        <div class="min-w-0 flex-1 text-sm">
          <p class="font-semibold">{{ isOwner ? 'Your loan form' : 'Loan form' }}</p>
          <p class="text-gray-600">Approved by the SACCO: the loan, its terms, who approved and paid it out, and when each payment is due.</p>
        </div>
        <button type="button" class="btn-primary" :disabled="makingLoanForm" @click="loanForm">
          {{ makingLoanForm ? 'Making it…' : 'Download loan form' }}
        </button>
      </div>

      <!-- The repayment just recorded -->
      <div v-if="receipt" class="mt-5 flex gap-4 rounded-2xl border border-emerald-100 bg-emerald-50 p-4" role="status">
        <CheckCircleIcon class="h-6 w-6 shrink-0 text-emerald-700" aria-hidden="true" />
        <div class="min-w-0 flex-1 text-sm">
          <p class="font-semibold text-emerald-800">{{ formatMoney(receipt.amount) }} recorded{{ receipt.closed ? ' · the loan is fully repaid' : '' }}</p>
          <p class="mt-1 text-gray-700">
            Went to
            <template v-if="Number(receipt.penalties)">penalties {{ formatMoney(receipt.penalties) }}, </template>
            interest {{ formatMoney(receipt.interest) }} and principal {{ formatMoney(receipt.principal) }}.
            Owed went from {{ formatMoney(receipt.owed_before) }} to <strong class="font-semibold">{{ formatMoney(receipt.owed_after) }}</strong>.
            <template v-if="!receipt.closed && receipt.next_due_date"> Next due: {{ formatMoney(receipt.next_due_amount) }} on {{ formatDate(receipt.next_due_date) }}.</template>
          </p>
        </div>
        <button type="button" class="self-start text-xs font-semibold text-gray-500 hover:text-gray-800" @click="receipt = null">Dismiss</button>
      </div>


      <!-- Where it stands, and what can be done next -->
      <div class="card mt-5 p-5">
        <p v-if="loanStatus[loan.status].explain && (isOwner || loan.status === 'closed')" class="text-sm text-gray-700">{{ loanStatus[loan.status].explain }}</p>
        <p v-if="loan.status === 'rejected'" class="text-sm text-gray-700">Rejected: {{ loan.decision_note }}</p>
        <p v-if="loan.disbursed_on" class="text-sm text-gray-700">Paid out on {{ formatDate(loan.disbursed_on) }} · {{ loan.disbursement_ref }}</p>

        <!-- The money: borrowed, interest, total, paid, left -->
        <template v-if="figures?.known && !['rejected', 'cancelled'].includes(loan.status)">
          <dl class="mt-3 grid grid-cols-2 gap-x-4 gap-y-3 sm:grid-cols-3" :class="loan.position ? 'lg:grid-cols-5' : ''">
            <div><dt class="text-sm text-gray-600">Amount borrowed</dt><dd class="text-lg font-semibold"><Money :value="figures.borrowed" /></dd></div>
            <div><dt class="text-sm text-gray-600">Interest{{ loan.position ? '' : ' (expected)' }}</dt><dd class="text-lg font-semibold"><Money :value="figures.interest" /></dd></div>
            <div><dt class="text-sm text-gray-600">Total to repay</dt><dd class="text-lg font-semibold"><Money :value="figures.total" /></dd></div>
            <template v-if="loan.position">
              <div><dt class="text-sm text-gray-600">Amount paid</dt><dd class="text-lg font-semibold"><Money :value="figures.paid" /></dd></div>
              <div><dt class="text-sm text-gray-600">Still to pay</dt><dd class="text-lg font-semibold"><Money :value="figures.left" /></dd>
                <p v-if="figures.penalties > 0" class="text-xs text-amber-800">includes {{ formatMoney(String(figures.penalties)) }} penalties</p></div>
            </template>
          </dl>
          <div v-if="loan.position" class="mt-3">
            <div class="h-2 overflow-hidden rounded-full bg-gray-100" role="progressbar" :aria-valuenow="figures.percentPaid" aria-valuemin="0" aria-valuemax="100" aria-label="Share of the loan repaid">
              <div class="h-full rounded-full bg-brand transition-all" :style="{ width: figures.percentPaid + '%' }" />
            </div>
            <p class="mt-1 text-xs text-gray-600">{{ figures.percentPaid }}% repaid</p>
          </div>
          <div v-if="loan.position && loan.status === 'active'" class="mt-3 flex flex-wrap gap-x-8 gap-y-2 border-t border-line pt-3 text-sm">
            <p><span class="text-gray-600">Next payment</span> <span class="font-semibold tabular-nums">{{ formatMoney(loan.position.next_due_amount) }}</span> <span class="text-gray-600">on {{ formatDate(loan.position.next_due_date) }}</span></p>
            <p><span class="text-gray-600">Principal left</span> <span class="font-semibold tabular-nums">{{ formatMoney(loan.position.principal_left) }}</span> · <span class="text-gray-600">interest left</span> <span class="font-semibold tabular-nums">{{ formatMoney(loan.position.interest_left) }}</span></p>
            <p v-if="Number(loan.position.overdue) > 0" class="font-semibold text-red-700">Overdue <span class="tabular-nums">{{ formatMoney(loan.position.overdue) }}</span></p>
          </div>
        </template>

        <div v-if="canAdmin && loan.borrower_eligibility && ['pending_guarantors', 'pending_approval', 'approved'].includes(loan.status)" class="mt-3 rounded-lg bg-gray-50 p-3 text-sm text-gray-700">
          Borrower's savings today {{ formatMoney(loan.borrower_eligibility.savings) }}<template v-if="Number(loan.borrower_eligibility.owed) > 0">, owing {{ formatMoney(loan.borrower_eligibility.owed) }} on other loans</template>
          → limit {{ formatMoney(loan.borrower_eligibility.limit) }}.
          <span v-if="Number(loan.borrower_eligibility.limit) < Number(loan.amount)" class="font-medium text-amber-800">This loan is now above their limit.</span>
        </div>

        <p v-if="canAdmin && loan.decision" class="mt-3 text-sm" :class="loan.decision.can ? 'text-gray-600' : 'text-amber-800'">
          {{ loan.decision.why_needs }}: {{ loan.decision.needs === 'admin' ? 'an admin approves it' : 'a super admin approves it' }}.
          <template v-if="!loan.decision.can && loan.decision.why_not"> {{ loan.decision.why_not }}</template>
        </p>

        <div class="mt-4 flex flex-wrap gap-2">
          <template v-if="canAdmin">
            <button v-if="loan.status === 'pending_approval' && loan.decision?.can" type="button" class="btn-primary" :disabled="busy" @click="open('approve')">Approve…</button>
            <button v-can="'loans'" v-if="loan.status === 'approved'" type="button" class="btn-primary" @click="open('disburse')">Record the payout</button>
            <button v-can="'loans'" v-if="loan.status === 'active'" type="button" class="btn-primary" @click="open('payment')">Record a repayment</button>
            <button v-can="'loans'" v-if="loan.status === 'active' && loan.settlement" type="button" class="btn-secondary" @click="open('settle')">Pay off early</button>
            <button v-can="'loans'" v-if="['pending_guarantors', 'pending_approval', 'approved', 'active'].includes(loan.status)" type="button" class="btn-secondary" @click="openMonths">Change duration</button>
            <button v-if="['pending_guarantors', 'pending_approval'].includes(loan.status) && loan.decision?.can && (loan.guarantors?.length || loan.guarantee_shortfall)" type="button" class="btn-secondary" @click="open('more')">Need more guarantors</button>
            <button v-if="['pending_guarantors', 'pending_approval', 'approved'].includes(loan.status) && loan.decision?.can" type="button" class="btn-secondary" @click="open('reject')">Reject</button>
          </template>
          <template v-if="isOwner">
            <button v-if="loan.status === 'pending_guarantors'" type="button" class="btn-primary" @click="open('guarantor')">Ask another guarantor</button>
            <button v-if="['pending_guarantors', 'pending_approval', 'approved'].includes(loan.status)" type="button" class="btn-secondary" :disabled="busy" @click="act(`/loans/${loan.id}/cancel`, {}, 'Cancel this loan application?')">Cancel application</button>
          </template>
        </div>
      </div>

      <!-- Loan security (collateral) -->
      <section v-if="loan.securities && (loan.securities.length || (canAdmin && !['closed', 'rejected', 'cancelled'].includes(loan.status)))" class="mt-8">
        <div class="flex flex-wrap items-end justify-between gap-2">
          <div>
            <h2 class="font-semibold">Loan security</h2>
            <p class="text-sm text-gray-600">
              <template v-if="loan.securities.length">What {{ isOwner ? 'you' : loan.borrower_name }} left with the SACCO<template v-if="securityTotal"> · worth about {{ formatMoney(String(securityTotal)) }}</template>. Handed back once the loan is fully repaid.</template>
              <template v-else>None recorded. If the borrower leaves something as security (a land title, a logbook…), record it here.</template>
            </p>
          </div>
          <button v-can="'loans'" v-if="canAdmin && !['closed', 'rejected', 'cancelled'].includes(loan.status)" type="button" class="btn-secondary" @click="openSecurity">Add security</button>
        </div>
        <ul v-if="loan.securities.length" class="card mt-3 divide-y divide-line">
          <li v-for="x in loan.securities" :key="x.id" class="flex flex-wrap items-center justify-between gap-2 p-4 text-sm">
            <div class="min-w-0">
              <p class="font-medium">{{ x.kind }} · {{ x.description }}</p>
              <p class="text-gray-600">
                <template v-if="x.value">Worth about <span class="tabular-nums">{{ formatMoney(x.value) }}</span></template>
                <template v-if="x.reference"><template v-if="x.value"> · </template>No. {{ x.reference }}</template>
                <template v-if="x.kept_at"> · kept: {{ x.kept_at }}</template>
              </p>
              <p class="text-xs text-gray-500">Recorded {{ formatDate(x.created_at) }}<template v-if="x.created_by_name"> by {{ x.created_by_name }}</template></p>
            </div>
            <span class="flex shrink-0 items-center gap-2">
              <span v-if="x.returned_on" class="rounded-full bg-emerald-50 px-2 py-0.5 text-xs font-semibold text-emerald-800">Returned {{ formatDate(x.returned_on) }}</span>
              <span v-else class="rounded-full bg-navy-50 px-2 py-0.5 text-xs font-semibold text-navy-800">Held by the SACCO</span>
              <template v-if="canAdmin && !x.returned_on">
                <button v-can="'loans'" v-if="loan.status !== 'active'" type="button" class="btn-ghost px-2 py-1 text-xs" @click="securityAction(x, 'return')">Mark returned</button>
                <button v-can="'loans'" type="button" class="btn-ghost px-2 py-1 text-xs" @click="securityAction(x, 'remove')">Remove</button>
              </template>
            </span>
          </li>
        </ul>
      </section>

      <!-- Guarantors -->
      <section v-if="loan.guarantors?.length || (canAdmin && loan.status === 'pending_guarantors')" class="mt-8">
        <div class="flex flex-wrap items-center justify-between gap-2">
          <h2 class="font-semibold">Guarantors</h2>
          <!-- For members who can't guarantee online: print the form, then record it once signed -->
          <div v-if="canAdmin && ['pending_guarantors', 'pending_approval', 'approved'].includes(loan.status)" class="flex flex-wrap gap-2">
            <button type="button" class="btn-secondary" :disabled="makingForm" @click="guaranteeForm()">
              <DocumentTextIcon class="h-4 w-4" aria-hidden="true" />Guarantee form
            </button>
            <button v-can="'loans'" v-if="loan.status === 'pending_guarantors'" type="button" class="btn-secondary" @click="openPaper()">Record a signed form</button>
          </div>
        </div>
        <!-- The office asked for more guarantors: how many, what they said, and asking -->
        <div v-if="loan.status === 'pending_guarantors' && loan.guarantee_shortfall && loan.guarantee_shortfall.guarantors > 0 && Number(loan.guarantee_shortfall.amount) === 0" class="mt-3 flex flex-wrap items-center justify-between gap-3 rounded-xl border border-navy-200 bg-navy-50 p-4 text-sm">
          <div class="text-navy-900">
            <p class="font-semibold">The office asks for {{ loan.guarantors_required }} guarantors in all: {{ loan.guarantee_shortfall.guarantors }} more to go.</p>
            <p v-if="loan.guarantors_note" class="mt-0.5">"{{ loan.guarantors_note }}"</p>
            <p class="mt-0.5 text-gray-600">{{ isOwner ? 'Ask more members; once they agree, the loan goes back to the office by itself.' : 'The borrower is asking more members; it comes back here once they agree.' }}</p>
          </div>
          <button v-if="isOwner" type="button" class="btn-primary" @click="open('guarantor')">Ask another guarantor</button>
        </div>
        <!-- A guarantor agreed to less (or declined): what is left, and asking someone for it -->
        <div v-if="loan.guarantee_shortfall && Number(loan.guarantee_shortfall.unasked) > 0" class="mt-3 flex flex-wrap items-center justify-between gap-3 rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm">
          <p class="text-amber-900">
            <span class="font-semibold">{{ formatMoney(loan.guarantee_shortfall.unasked) }} still needs a guarantor.</span>
            {{ isOwner ? 'Ask another member to guarantee it.' : 'The borrower must ask another member.' }}
          </p>
          <button v-if="isOwner && loan.status === 'pending_guarantors'" type="button" class="btn-primary" @click="open('guarantor')">Ask another guarantor</button>
        </div>
        <p v-else-if="loan.guarantee_shortfall && Number(loan.guarantee_shortfall.amount) > 0" class="mt-1 text-sm text-gray-600">
          Waiting for the guarantors asked to answer: {{ formatMoney(loan.guarantee_shortfall.amount) }} still to be guaranteed.
        </p>
        <ul class="card mt-3 divide-y divide-gray-100">
          <li v-for="g in loan.guarantors" :key="g.id" class="flex flex-wrap items-center justify-between gap-2 p-4 text-sm">
            <div>
              <p class="font-medium">{{ g.full_name }}</p>
              <p v-if="g.status === 'accepted' && g.requested_amount && Number(g.amount) !== Number(g.requested_amount)" class="text-gray-600 tabular-nums">
                Agreed to {{ formatMoney(g.amount) }} <span class="text-amber-800">of the {{ formatMoney(g.requested_amount) }} asked</span>
              </p>
              <p v-else class="text-gray-600 tabular-nums">{{ g.status === 'accepted' ? 'Guarantees' : 'Asked for' }} {{ formatMoney(g.amount) }}</p>
            </div>
            <span class="flex shrink-0 items-center gap-2">
              <button
                v-if="g.status === 'accepted' && (isOwner || auth.can('loans')) && ['pending_approval', 'approved', 'active'].includes(loan.status) && !(loan.guarantors ?? []).some((x) => x.replaces_id === g.id && x.status === 'pending')"
                type="button"
                class="btn-ghost px-2 py-1 text-xs"
                @click="replacing = g; newGuarantor = null; open('replace')"
              >Replace</button>
              <template v-if="canAdmin && g.status === 'pending' && loan.status === 'pending_guarantors'">
                <button type="button" class="btn-ghost px-2 py-1 text-xs" :disabled="makingForm" title="The guarantee form, filled in for them" @click="guaranteeForm(g)">Form</button>
                <button v-can="'loans'" type="button" class="btn-ghost px-2 py-1 text-xs" @click="openPaper(g)">Signed on paper</button>
              </template>
              <StatusBadge :label="guarantorStatus[g.status].label" :style-class="guarantorStatus[g.status].style" />
            </span>
          </li>
        </ul>
      </section>

      <!-- This month: what is asked, what is paid, and why the amount is what it is -->
      <section v-if="current && loan.status === 'active'" class="card mt-8 p-5">
        <h2 class="font-semibold">This month's payment</h2>
        <p class="mt-1 text-sm text-gray-600">Due {{ formatDate(current.due_date) }}. Worked out on what you owe now: interest on the balance, and the rest spread over the months left.</p>
        <dl class="mt-4 grid grid-cols-2 gap-4 text-sm sm:grid-cols-4">
          <div><dt class="text-gray-600">Interest this month</dt><dd class="text-lg font-semibold tabular-nums">{{ formatMoney(current.interest) }}</dd></div>
          <div><dt class="text-gray-600">Principal this month</dt><dd class="text-lg font-semibold tabular-nums">{{ formatMoney(String(Math.max(0, demandedOf(current) - Number(current.interest)))) }}</dd></div>
          <div><dt class="text-gray-600">Total to pay</dt><dd class="text-lg font-semibold tabular-nums">{{ formatMoney(String(demandedOf(current))) }}</dd></div>
          <div><dt class="text-gray-600">Paid so far this month</dt><dd class="text-lg font-semibold tabular-nums" :class="paidIn(current) >= demandedOf(current) ? 'text-emerald-700' : ''">{{ formatMoney(String(paidIn(current))) }}</dd></div>
        </dl>
        <p v-if="paidIn(current) < demandedOf(current)" class="mt-3 text-sm">Still to pay this month: <span class="font-semibold tabular-nums">{{ formatMoney(String(demandedOf(current) - paidIn(current))) }}</span></p>
        <p class="mt-3 text-xs text-gray-500">
          Pay less than this and any interest left unpaid is added to what you owe when the month ends, so the following payments go up. Pay more and the extra cuts what you owe, so they go down.
        </p>
        <ul v-if="added.length" class="mt-4 space-y-2 border-t border-line pt-4 text-sm">
          <li v-for="i in added" :key="i.number" class="flex gap-2">
            <span class="mt-1.5 h-2 w-2 shrink-0 rounded-full bg-amber-500" aria-hidden="true" />
            <span>
              <strong>{{ monthName(i.due_date) }}:</strong> {{ formatMoney(i.demanded ?? '0') }} was asked, including {{ formatMoney(i.interest) }} interest, and {{ formatMoney(String(paidIn(i))) }} was paid.
              The {{ formatMoney(i.capitalised ?? '0') }} of interest left unpaid was added to the principal<template v-if="i.balance_after">, making what is owed {{ formatMoney(i.balance_after) }}</template><template v-if="nextAfter(i)">, and the next month's payment {{ formatMoney(nextAfter(i)!.demanded ?? '0') }}</template>.
            </span>
          </li>
        </ul>
      </section>

      <!-- Schedule -->
      <section v-if="schedule.length" class="mt-8">
        <h2 class="font-semibold">{{ loan.installments?.length ? 'Month by month' : 'Expected schedule' }}</h2>
        <p v-if="loan.installments?.length" class="mt-1 text-sm text-gray-600 phone-hide">Months still to come are worked out as if each is paid as asked; they change when a month is paid more or less.</p>
        <p v-if="!loan.installments?.length" class="mt-1 text-sm text-gray-600 phone-hide">If paid out today. The dates are fixed when the loan is paid out.</p>
        <div class="card mt-3 overflow-x-auto">
          <table class="w-full text-sm tabular-nums max-sm:hidden">
            <thead class="border-b border-gray-200 bg-gray-50 text-left text-xs font-medium uppercase tracking-wide text-gray-500">
              <tr>
                <th class="px-4 py-3">#</th>
                <th class="px-4 py-3">Due</th>
                <th class="px-4 py-3 text-right">Principal</th>
                <th class="px-4 py-3 text-right">Interest</th>
                <th class="px-4 py-3 text-right">Asked</th>
                <th v-if="loan.installments?.length" class="px-4 py-3 text-right">Paid</th>
                <th v-if="added.length" class="px-4 py-3 text-right">Interest added</th>
                <th class="px-4 py-3 text-right">Balance</th>
                <th v-if="loan.installments?.length" class="px-4 py-3">Status</th>
              </tr>
            </thead>
            <tbody class="divide-y divide-gray-100">
              <tr v-if="shown[0] && shown[0].number > 1 && !showAll" class="bg-gray-50/60">
                <td colspan="9" class="px-4 py-2 text-xs text-gray-600">{{ shown[0] ? shown[0].number - 1 : 0 }} month{{ shown[0] && shown[0].number === 2 ? '' : 's' }} before this already over</td>
              </tr>
              <tr
                v-for="i in shown"
                :key="i.number"
                :class="i.number === nextNumber ? 'bg-saffron-50/60' : isPaid(i) ? 'text-gray-400' : ''"
              >
                <td class="px-4 py-2">{{ i.number }}</td>
                <td class="whitespace-nowrap px-4 py-2">
                  {{ formatDate(i.due_date) }}
                  <span v-if="i.number === nextNumber" class="ml-2 rounded-full bg-saffron-100 px-2 py-0.5 text-[11px] font-semibold text-saffron-700">Next</span>
                </td>
                <td class="whitespace-nowrap px-4 py-2 text-right">{{ formatMoney(String(i.month_over ? Number(i.principal_paid ?? 0) : Math.max(0, demandedOf(i) - Number(i.interest)))) }}</td>
                <td class="whitespace-nowrap px-4 py-2 text-right">{{ formatMoney(i.interest) }}</td>
                <td class="whitespace-nowrap px-4 py-2 text-right font-medium">{{ formatMoney(String(demandedOf(i))) }}</td>
                <td v-if="loan.installments?.length" class="whitespace-nowrap px-4 py-2 text-right" :class="paidOn(i) > 0 ? 'text-green-700' : 'text-gray-400'">{{ paidOn(i) > 0 ? formatMoney(String(paidOn(i))) : '—' }}</td>
                <td v-if="added.length" class="whitespace-nowrap px-4 py-2 text-right" :class="Number(i.capitalised ?? 0) > 0 ? 'text-amber-800' : 'text-gray-300'">{{ Number(i.capitalised ?? 0) > 0 ? formatMoney(i.capitalised!) : '—' }}</td>
                <td class="whitespace-nowrap px-4 py-2 text-right text-gray-700">{{ formatMoney(String(balanceAfter[i.number])) }}</td>
                <td v-if="loan.installments?.length" class="whitespace-nowrap px-4 py-2 text-sm" :class="isPaid(i) ? 'text-emerald-700' : installmentState(i)?.style">{{ isPaid(i) ? '✓ Paid' : installmentState(i)?.label }}</td>
              </tr>
            </tbody>
          </table>

          <!-- Phones: one line per instalment, the payment large, what's paid and left under it -->
          <ul class="divide-y divide-gray-100 text-sm tabular-nums sm:hidden">
            <li v-if="shown[0] && shown[0].number > 1 && !showAll" class="bg-gray-50/60 px-4 py-2 text-xs text-gray-600">
              {{ shown[0] ? shown[0].number - 1 : 0 }} month{{ shown[0] && shown[0].number === 2 ? '' : 's' }} before this already over
            </li>
            <li
              v-for="i in shown"
              :key="i.number"
              class="px-4 py-3"
              :class="i.number === nextNumber ? 'bg-saffron-50/60' : isPaid(i) ? 'text-gray-400' : ''"
            >
              <div class="flex items-baseline justify-between gap-3">
                <p class="font-medium" :class="isPaid(i) ? '' : 'text-ink'">
                  <span class="text-gray-400">{{ i.number }}.</span> {{ formatDate(i.due_date) }}
                  <span v-if="i.number === nextNumber" class="ml-1 rounded-full bg-saffron-100 px-2 py-0.5 text-[11px] font-semibold text-saffron-700">Next</span>
                </p>
                <p class="font-semibold" :class="isPaid(i) ? '' : 'text-ink'">{{ formatMoney(String(demandedOf(i))) }}</p>
              </div>
              <div class="mt-0.5 flex items-baseline justify-between gap-3 text-xs text-gray-500">
                <span>
                  <template v-if="loan.installments?.length">
                    <span :class="isPaid(i) ? 'text-emerald-700' : installmentState(i)?.style">{{ isPaid(i) ? '✓ Paid' : installmentState(i)?.label }}</span>
                    <template v-if="paidOn(i) > 0 && !isPaid(i)"> · {{ formatMoney(String(paidOn(i))) }} paid</template>
                    <template v-if="Number(i.capitalised ?? 0) > 0"> · <span class="text-amber-800">{{ formatMoney(i.capitalised!) }} interest added to principal</span></template>
                  </template>
                  <template v-else>Interest {{ formatMoney(i.interest) }}</template>
                </span>
                <span>Balance {{ formatMoney(String(balanceAfter[i.number])) }}</span>
              </div>
            </li>
          </ul>
        </div>
        <button v-if="schedule.length > 12 && loan.installments?.length" type="button" class="mt-2 text-sm font-medium text-brand hover:underline" @click="showAll = !showAll">
          {{ showAll ? 'Show only what\'s next' : `Show all ${schedule.length} instalments` }}
        </button>
      </section>

      <!-- Penalties and other charges -->
      <section v-if="loan.charges?.length" class="mt-8">
        <h2 class="font-semibold">Penalties</h2>
        <ul class="card mt-3 divide-y divide-line">
          <li v-for="c in loan.charges" :key="c.id" class="flex flex-wrap items-center justify-between gap-2 p-4 text-sm" :class="{ 'text-gray-400': c.waived_at }">
            <div>
              <p class="font-medium" :class="{ 'line-through': c.waived_at }">Late-payment penalty · <span class="tabular-nums">{{ formatMoney(c.amount) }}</span></p>
              <p class="text-gray-600">{{ formatDate(c.charged_on) }}<template v-if="c.note"> · {{ c.note }}</template></p>
            </div>
            <div class="flex items-center gap-2">
              <span v-if="!c.waived_at" class="text-xs font-semibold" :class="Number(c.paid) >= Number(c.amount) ? 'text-emerald-700' : 'text-amber-700'">
                {{ Number(c.paid) >= Number(c.amount) ? 'Paid' : `${formatMoney(String(Number(c.amount) - Number(c.paid)))} to pay` }}
              </span>
              <button v-can="'loans'" v-if="canAdmin && !c.waived_at && Number(c.paid) < Number(c.amount)" type="button" class="btn-ghost px-2 py-1" @click="waiving = c; open('waive')">Waive</button>
            </div>
          </li>
        </ul>
      </section>

      <!-- Repayments -->
      <section v-if="loan.payments?.length" class="mt-8">
        <h2 class="font-semibold">Repayments</h2>
        <ul class="card mt-3 divide-y divide-gray-100">
          <li v-for="p in loan.payments" :key="p.id" class="flex flex-wrap items-center justify-between gap-2 p-4 text-sm" :class="{ 'text-gray-400': p.reversed_by }">
            <div>
              <p class="font-medium" :class="{ 'line-through': p.reversed_by }">
                {{ p.reversal_of ? 'Reversal' : 'Repayment' }} · <span class="tabular-nums">{{ formatMoney(p.amount, { sign: true }) }}</span>
              </p>
              <p v-if="p.split && !p.reversed_by" class="mt-1 flex flex-wrap gap-1.5 text-xs">
                <span v-if="p.split.penalty" class="rounded-full bg-amber-50 px-2 py-0.5 text-amber-800">Penalty {{ formatMoney(p.split.penalty) }}</span>
                <span v-if="p.split.interest" class="rounded-full bg-navy-50 px-2 py-0.5 text-navy-800">Interest {{ formatMoney(p.split.interest) }}</span>
                <span v-if="p.split.principal" class="rounded-full bg-emerald-50 px-2 py-0.5 text-emerald-800">Principal {{ formatMoney(p.split.principal) }}</span>
              </p>
              <p class="text-gray-600">{{ formatDate(p.paid_on) }}<template v-if="p.reference"> · {{ p.reference }}</template><template v-if="p.narration"> · {{ p.narration }}</template><template v-if="p.created_by_name"> · by {{ p.created_by_name }}</template></p>
            </div>
            <div class="flex shrink-0 items-center gap-1">
              <button v-can="'loans'" v-if="canAdmin && !p.reversal_of && !p.reversed_by" type="button" class="btn-ghost px-2 py-1" @click="open('reverse', p)">Reverse</button>
              <button v-if="canDelete && !p.reversal_of" type="button" class="btn-ghost px-2 py-1 !text-red-700" @click="open('deletePayment', p)">Delete</button>
            </div>
          </li>
        </ul>
      </section>

      <!-- Does the borrower qualify? (admins, before payout) -->
      <section v-if="canAdmin && loan.assessment" class="card mt-8 overflow-hidden">
        <button
          type="button"
          class="flex w-full items-center gap-3 px-5 py-4 text-left"
          :aria-expanded="showChecks"
          @click="showChecks = !showChecks"
          :class="{
            'bg-emerald-50': loan.assessment.verdict === 'qualifies',
            'bg-amber-50': loan.assessment.verdict === 'qualifies_with_concerns',
            'bg-red-50': loan.assessment.verdict === 'does_not_qualify',
          }"
        >
          <ShieldCheckIcon v-if="loan.assessment.verdict === 'qualifies'" class="h-6 w-6 text-emerald-700" aria-hidden="true" />
          <ExclamationTriangleIcon v-else-if="loan.assessment.verdict === 'qualifies_with_concerns'" class="h-6 w-6 text-amber-700" aria-hidden="true" />
          <XCircleIcon v-else class="h-6 w-6 text-red-700" aria-hidden="true" />
          <div>
            <p class="font-semibold" :class="{ 'text-emerald-800': loan.assessment.verdict === 'qualifies', 'text-amber-800': loan.assessment.verdict === 'qualifies_with_concerns', 'text-red-800': loan.assessment.verdict === 'does_not_qualify' }">
              {{ loan.assessment.verdict === 'qualifies' ? 'Qualifies' : loan.assessment.verdict === 'qualifies_with_concerns' ? 'Qualifies, but look at the warning' : 'Does not qualify yet' }}
            </p>
            <p class="text-xs text-gray-600"><template v-if="showChecks">Assessment against the SACCO's rules, with today's figures</template><template v-else>Tap to see each check</template></p>
          </div>
          <ChevronDownIcon class="ml-auto h-5 w-5 shrink-0 text-gray-500 transition-transform" :class="showChecks ? 'rotate-180' : ''" aria-hidden="true" />
        </button>
        <template v-if="showChecks">
        <div v-if="loan.borrower_credit" class="flex flex-wrap items-center gap-2 border-b border-line px-5 py-3 text-sm">
          <span class="font-medium">Repayment record</span>
          <CreditBadge :credit="loan.borrower_credit" />
          <span class="text-gray-600">{{ creditSummary(loan.borrower_credit) }}<template v-if="loan.borrower_credit.marked"> Marked as a slow payer by the office<template v-if="loan.borrower_credit.marked.note"> ({{ loan.borrower_credit.marked.note }})</template>, so they can borrow {{ loan.borrower_credit.limit_percent }}% of the usual limit.</template></span>
        </div>
        <ul class="divide-y divide-line">
          <li v-for="c in loan.assessment.checks" :key="c.label" class="flex gap-3 px-5 py-3 text-sm">
            <span
              class="mt-0.5 inline-flex h-5 w-5 shrink-0 items-center justify-center rounded-full text-[11px] font-bold"
              :class="{ 'bg-emerald-50 text-emerald-700': c.level === 'pass', 'bg-amber-50 text-amber-700': c.level === 'warn', 'bg-red-50 text-red-700': c.level === 'fail' }"
              :aria-label="c.level"
            >{{ c.level === 'pass' ? '✓' : c.level === 'warn' ? '!' : '✕' }}</span>
            <div>
              <p class="font-medium">{{ c.label }}</p>
              <p class="text-gray-600">{{ c.detail }}</p>
            </div>
          </li>
        </ul>
        </template>
      </section>
    </template>

    <!-- Dialogs -->
    <Modal v-if="dialog === 'more' && loan" title="Need more guarantors" @close="dialog = null">
      <form class="space-y-4" @submit.prevent="act(`/loans/${loan.id}/more-guarantors`, { count: Number(form.amount), note: form.note })">
        <div v-if="formError" class="rounded-lg bg-red-50 px-3 py-2 text-sm text-red-700" role="alert">{{ formError }}</div>
        <p class="text-sm text-gray-700">
          {{ agreedGuarantors }} {{ agreedGuarantors === 1 ? 'guarantor has' : 'guarantors have' }} agreed<template v-if="loan.product_name">; a {{ loan.product_name }} usually has {{ loan.usual_guarantors }}</template>.
          The application goes back to {{ loan.borrower_name }}, who asks more members on it. Once that many have agreed, it comes back here by itself.
        </p>
        <div>
          <label for="more-count" class="label">Guarantors wanted in all</label>
          <input id="more-count" v-model="form.amount" type="number" class="input w-32" :min="agreedGuarantors + 1" max="10" required />
        </div>
        <div>
          <label for="more-note" class="label">Note to the borrower <span class="font-normal text-gray-500">(optional)</span></label>
          <input id="more-note" v-model="form.note" class="input" maxlength="255" placeholder="e.g. the loan is large; we need guarantors from more than one department" />
        </div>
        <div class="sheet-actions flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
          <button type="button" class="btn-secondary" @click="dialog = null">Cancel</button>
          <button type="submit" class="btn-primary" :disabled="busy || Number(form.amount) <= agreedGuarantors">Send back for more guarantors</button>
        </div>
      </form>
    </Modal>

    <Modal v-if="dialog === 'reject' && loan" title="Reject this loan" @close="dialog = null">
      <form class="space-y-4" @submit.prevent="act(`/loans/${loan.id}/reject`, { note: form.note })">
        <div v-if="formError" class="rounded-lg bg-red-50 px-3 py-2 text-sm text-red-700" role="alert">{{ formError }}</div>
        <div>
          <label for="note" class="label">Reason (the member will see this)</label>
          <input id="note" v-model="form.note" class="input" maxlength="255" />
        </div>
        <div class="sheet-actions flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
          <button type="button" class="btn-secondary" @click="dialog = null">Cancel</button>
          <button type="submit" class="btn-primary" :disabled="busy || !form.note.trim()">Reject loan</button>
        </div>
      </form>
    </Modal>

    <Modal v-if="dialog === 'disburse' && loan" title="Record the payout" @close="dialog = null">
      <form class="space-y-4" @submit.prevent="disburse">
        <div v-if="formError" class="rounded-lg bg-red-50 px-3 py-2 text-sm text-red-700" role="alert">{{ formError }}</div>
        <p class="text-sm text-gray-700">Record the cheque issued to {{ loan.borrower_name }}. The repayment schedule starts from this date.</p>
        <dl class="grid grid-cols-2 gap-y-1 rounded-xl bg-gray-50 p-3 text-sm">
          <dt class="text-gray-600">Loan</dt><dd class="text-right tabular-nums">{{ formatMoney(loan.amount) }}</dd>
          <template v-if="Number(loan.processing_fee) > 0">
            <dt class="text-gray-600">Processing fee{{ loan.fee_from_savings ? ' (from their savings)' : '' }}</dt><dd class="text-right tabular-nums">{{ loan.fee_from_savings ? '' : '−' }}{{ formatMoney(loan.processing_fee) }}</dd>
          </template>
          <dt class="font-semibold">Cheque amount</dt><dd class="text-right font-semibold tabular-nums">{{ formatMoney(String(Number(loan.amount) - (loan.fee_from_savings ? 0 : Number(loan.processing_fee || 0)))) }}</dd>
        </dl>
        <div class="grid gap-4 sm:grid-cols-2">
          <div><label for="ref" class="label">Cheque number</label><input id="ref" v-model="form.reference" class="input" maxlength="80" /></div>
          <MoneyAccountSelect id="d-money" v-model="form.money_account_id" label="Paid from" class="sm:col-span-2" />
          <div><label for="date" class="label">Date issued</label><input id="date" v-model="form.date" type="date" :max="today" class="input" /></div>
        </div>
        <div class="rounded-xl border border-line p-3">
          <p v-if="loan.securities?.length" class="mb-2 text-sm text-gray-700">Security already recorded: {{ loan.securities.map((x) => x.kind).join(', ') }}.</p>
          <label class="flex items-center gap-2 text-sm font-medium">
            <input v-model="withSecurity" type="checkbox" class="h-4 w-4 accent-brand" />
            The borrower is leaving {{ loan.securities?.length ? 'another' : 'a' }} security (land title, logbook…)
          </label>
          <div v-if="withSecurity" class="mt-3">
            <SecurityFields :security="security" :kinds="SECURITY_KINDS" />
          </div>
        </div>
        <div class="sheet-actions flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
          <button type="button" class="btn-secondary" @click="dialog = null">Cancel</button>
          <button type="submit" class="btn-primary" :disabled="busy || !form.reference.trim() || (withSecurity && (!security.kind || !security.description.trim()))">Record payout</button>
        </div>
      </form>
    </Modal>

    <Modal v-if="dialog === 'security' && loan" title="Add loan security" @close="dialog = null">
      <form class="space-y-4" @submit.prevent="addSecurity">
        <div v-if="formError" class="rounded-lg bg-red-50 px-3 py-2 text-sm text-red-700" role="alert">{{ formError }}</div>
        <p class="text-sm text-gray-700">Something {{ loan.borrower_name }} leaves with the SACCO for loan {{ loan.loan_no }}. They see it on their loan page, and the office is reminded to hand it back once the loan is repaid.</p>
        <SecurityFields :security="security" :kinds="SECURITY_KINDS" />
        <div class="sheet-actions flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
          <button type="button" class="btn-secondary" @click="dialog = null">Cancel</button>
          <button type="submit" class="btn-primary" :disabled="busy || !security.kind || !security.description.trim()">Save security</button>
        </div>
      </form>
    </Modal>

    <Modal v-if="dialog === 'payment' && loan" title="Record a repayment" @close="dialog = null">
      <form class="space-y-4" @submit.prevent="act(`/loans/${loan.id}/payments`, { money_account_id: form.money_account_id, amount: form.amount, paid_on: form.date, reference: form.reference })">
        <div v-if="formError" class="rounded-lg bg-red-50 px-3 py-2 text-sm text-red-700" role="alert">{{ formError }}</div>
        <p v-if="loan.position" class="text-sm text-gray-700">
          {{ formatMoney(loan.position.total_left) }} still owed. A repayment clears any penalty first, then this month's interest, then principal.
        </p>
        <div class="grid gap-4 sm:grid-cols-2">
          <div><label for="amt" class="label">Amount</label><input id="amt" v-model="form.amount" class="input tabular-nums" inputmode="decimal" /><AmountWords :value="form.amount" /></div>
          <div><label for="pdate" class="label">Date paid</label><input id="pdate" v-model="form.date" type="date" :max="today" class="input" /></div>
        </div>
        <MoneyAccountSelect id="p-money" v-model="form.money_account_id" label="Paid into" />
        <div><label for="pref" class="label">Reference <span class="font-normal text-gray-400">(optional)</span></label><input id="pref" v-model="form.reference" class="input" maxlength="80" placeholder="Receipt or payroll month" /></div>

        <!-- What this repayment will do -->
        <div v-if="preview" class="rounded-xl border border-line bg-gray-50 p-4 text-sm" aria-live="polite">
          <p class="eyebrow">This repayment</p>
          <dl class="mt-2 space-y-1">
            <div v-if="Number(preview.penalties)" class="flex justify-between"><dt class="text-gray-600">Clears penalties</dt><dd class="tabular-nums">{{ formatMoney(preview.penalties) }}</dd></div>
            <div class="flex justify-between"><dt class="text-gray-600">Pays interest</dt><dd class="tabular-nums">{{ formatMoney(preview.interest) }}</dd></div>
            <div class="flex justify-between"><dt class="text-gray-600">Reduces the principal by</dt><dd class="tabular-nums">{{ formatMoney(preview.principal) }}</dd></div>
          </dl>
          <div class="mt-3 grid grid-cols-2 gap-3 border-t border-line pt-3">
            <div>
              <p class="text-xs text-gray-500">Still owed after</p>
              <p class="text-lg font-bold tabular-nums">{{ preview.closed ? 'Nothing: repaid' : formatMoney(preview.owed_after) }}</p>
            </div>
            <div v-if="!preview.closed && preview.next_due_date">
              <p class="text-xs text-gray-500">Next amount due</p>
              <p class="text-lg font-bold tabular-nums">{{ formatMoney(preview.next_due_amount) }}</p>
              <p class="text-xs text-gray-500">{{ formatDate(preview.next_due_date) }}<template v-if="Number(preview.overdue_after)"> · {{ formatMoney(preview.overdue_after) }} still late</template></p>
            </div>
          </div>
        </div>
        <p v-else-if="previewError" class="rounded-lg bg-amber-50 px-3 py-2 text-sm text-amber-800">{{ previewError }}</p>

        <div class="sheet-actions flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
          <button type="button" class="btn-secondary" @click="dialog = null">Cancel</button>
          <button type="submit" class="btn-primary" :disabled="busy || !form.amount || !!previewError">Record repayment</button>
        </div>
      </form>
    </Modal>

    <Modal v-if="dialog === 'reverse' && reversing" title="Reverse a repayment" @close="dialog = null">
      <form class="space-y-4" @submit.prevent="act(`/loan-payments/${reversing.id}/reverse`, { reason: form.reason })">
        <div v-if="formError" class="rounded-lg bg-red-50 px-3 py-2 text-sm text-red-700" role="alert">{{ formError }}</div>
        <p class="text-sm text-gray-700">The {{ formatMoney(reversing.amount) }} repayment of {{ formatDate(reversing.paid_on) }} will no longer count. Both entries stay in the history.</p>
        <div><label for="reason" class="label">Why?</label><input id="reason" v-model="form.reason" class="input" maxlength="255" placeholder="e.g. Cheque bounced" /></div>
        <div class="sheet-actions flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
          <button type="button" class="btn-secondary" @click="dialog = null">Cancel</button>
          <button type="submit" class="btn-primary" :disabled="busy || !form.reason.trim()">Reverse repayment</button>
        </div>
      </form>
    </Modal>

    <Modal v-if="dialog === 'deletePayment' && reversing" title="Delete a repayment" @close="dialog = null">
      <form class="space-y-4" @submit.prevent="remove(`/loan-payments/${reversing.id}`)">
        <div v-if="formError" class="rounded-lg bg-red-50 px-3 py-2 text-sm text-red-700" role="alert">{{ formError }}</div>
        <div class="rounded-xl bg-gray-50 p-4 text-sm">
          <p class="font-semibold tabular-nums">{{ formatMoney(reversing.amount) }} repayment</p>
          <p class="mt-1 text-gray-600">{{ formatDate(reversing.paid_on) }}<template v-if="reversing.reference"> · {{ reversing.reference }}</template></p>
        </div>
        <p class="rounded-lg bg-amber-50 px-3 py-2 text-sm text-amber-900">
          The repayment disappears as if it was never recorded (with its reversal, or the whole transfer if it came from savings), and the loan is worked out again.
          <strong>The member is not told.</strong> The office is, and the audit report keeps what was deleted, by whom and why.
        </p>
        <div><label for="del-why" class="label">Why it is being deleted</label><input id="del-why" v-model="form.reason" class="input" maxlength="255" placeholder="e.g. recorded twice" /></div>
        <div class="sheet-actions flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
          <button type="button" class="btn-secondary" @click="dialog = null">Cancel</button>
          <button type="submit" class="btn bg-red-600 text-white hover:bg-red-700" :disabled="busy || !form.reason.trim()">{{ busy ? 'Deleting…' : 'Delete the repayment' }}</button>
        </div>
      </form>
    </Modal>

    <Modal v-if="dialog === 'deleteLoan' && loan" title="Delete this loan" @close="dialog = null">
      <form class="space-y-4" @submit.prevent="remove(`/loans/${loan.id}`)">
        <div v-if="formError" class="rounded-lg bg-red-50 px-3 py-2 text-sm text-red-700" role="alert">{{ formError }}</div>
        <div class="rounded-xl bg-gray-50 p-4 text-sm">
          <p class="font-semibold">{{ loan.loan_no }} · <span class="tabular-nums">{{ formatMoney(loan.amount) }}</span></p>
          <p class="mt-1 text-gray-600">{{ loan.borrower_name }} · {{ loanStatus[loan.status].label }}</p>
        </div>
        <div class="rounded-lg bg-amber-50 px-3 py-2 text-sm text-amber-900">
          <p>The whole loan goes as if it was never applied for:</p>
          <ul class="mt-1 list-disc space-y-0.5 pl-5">
            <li>its payment plan, every repayment on it, penalties and loan security;</li>
            <li>its guarantors, whose savings are free again;</li>
            <li>its processing fee, which goes back into the savings of the member;</li>
            <li v-if="loan.replaces_loan_id">the repayment that cleared the earlier loan, which is open again as it was.</li>
          </ul>
          <p class="mt-1"><strong>The member and the guarantors are not told.</strong> The office is, and the audit report keeps what was deleted, by whom and why.</p>
        </div>
        <div><label for="del-loan-why" class="label">Why it is being deleted</label><input id="del-loan-why" v-model="form.reason" class="input" maxlength="255" placeholder="e.g. entered for the wrong member" /></div>
        <div class="sheet-actions flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
          <button type="button" class="btn-secondary" @click="dialog = null">Cancel</button>
          <button type="submit" class="btn bg-red-600 text-white hover:bg-red-700" :disabled="busy || !form.reason.trim()">{{ busy ? 'Deleting…' : 'Delete the loan' }}</button>
        </div>
      </form>
    </Modal>

    <Modal v-if="dialog === 'approve' && loan" title="Approve this loan" @close="dialog = null">
      <form class="space-y-4" @submit.prevent="act(`/loans/${loan.id}/approve`, { message: form.message })">
        <div v-if="formError" class="rounded-lg bg-red-50 px-3 py-2 text-sm text-red-700" role="alert">{{ formError }}</div>
        <p v-if="loan.assessment && loan.assessment.verdict !== 'qualifies'" class="rounded-lg bg-amber-50 px-3 py-2 text-sm text-amber-800">
          The assessment flagged something. Check it before approving.
        </p>
        <dl class="grid grid-cols-2 gap-y-1 rounded-xl bg-gray-50 p-3 text-sm">
          <dt class="text-gray-600">Borrower</dt><dd class="text-right font-medium">{{ loan.borrower_name }}</dd>
          <dt class="text-gray-600">Loan</dt><dd class="text-right tabular-nums">{{ formatMoney(loan.amount) }} · {{ loan.months }} months</dd>
        </dl>
        <div>
          <label for="amsg" class="label">Message to {{ loan.borrower_name.split(' ')[0] }}</label>
          <textarea id="amsg" v-model="form.message" class="input min-h-[6rem]" maxlength="2000" />
          <p class="mt-1 text-xs text-gray-500 phone-hide">They see it under the bell when they log in. Add when and where to pick up the cheque.</p>
        </div>
        <div class="sheet-actions flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
          <button type="button" class="btn-secondary" @click="dialog = null">Cancel</button>
          <button type="submit" class="btn-primary" :disabled="busy || !form.message.trim()">Approve and send message</button>
        </div>
      </form>
    </Modal>

    <Modal v-if="dialog === 'settle' && loan?.settlement" title="Pay off early" @close="dialog = null">
      <form class="space-y-4" @submit.prevent="act(`/loans/${loan.id}/settle`, { reference: form.reference, money_account_id: form.money_account_id })">
        <div v-if="formError" class="rounded-lg bg-red-50 px-3 py-2 text-sm text-red-700" role="alert">{{ formError }}</div>
        <p class="text-sm text-gray-700">
          {{ loan.borrower_name }} pays everything off today: the principal still owed, any penalties, and interest only up to this month.
        </p>
        <dl class="grid grid-cols-2 gap-y-1 rounded-xl bg-gray-50 p-3 text-sm">
          <dt class="font-semibold">To pay today</dt><dd class="text-right font-semibold tabular-nums">{{ formatMoney(loan.settlement.amount) }}</dd>
          <dt class="text-gray-600">Interest they save</dt><dd class="text-right tabular-nums text-emerald-700">{{ formatMoney(loan.settlement.interest_saved) }}</dd>
        </dl>
        <MoneyAccountSelect id="s-money" v-model="form.money_account_id" label="Paid into" />
        <div><label for="sref" class="label">Reference <span class="font-normal text-gray-400">(optional)</span></label><input id="sref" v-model="form.reference" class="input" maxlength="80" placeholder="Receipt or bank slip" /></div>
        <div class="sheet-actions flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
          <button type="button" class="btn-secondary" @click="dialog = null">Cancel</button>
          <button type="submit" class="btn-primary" :disabled="busy">Record payment and close loan</button>
        </div>
      </form>
    </Modal>

    <Modal v-if="dialog === 'waive' && waiving" title="Waive a penalty" @close="dialog = null">
      <form class="space-y-4" @submit.prevent="act(`/loan-charges/${waiving.id}/waive`, { reason: form.reason })">
        <div v-if="formError" class="rounded-lg bg-red-50 px-3 py-2 text-sm text-red-700" role="alert">{{ formError }}</div>
        <p class="text-sm text-gray-700">The {{ formatMoney(waiving.amount) }} penalty of {{ formatDate(waiving.charged_on) }} will no longer be owed.</p>
        <div><label for="wreason" class="label">Why?</label><input id="wreason" v-model="form.reason" class="input" maxlength="200" placeholder="e.g. Payroll was late, not the member" /></div>
        <div class="sheet-actions flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
          <button type="button" class="btn-secondary" @click="dialog = null">Cancel</button>
          <button type="submit" class="btn-primary" :disabled="busy || !form.reason.trim()">Waive penalty</button>
        </div>
      </form>
    </Modal>

    <Modal v-if="dialog === 'replace' && loan && replacing" :title="`Replace ${replacing.full_name}`" @close="dialog = null">
      <form class="space-y-4" @submit.prevent="newGuarantor && act(`/loans/${loan.id}/guarantors/${replacing.id}/replace`, { user_id: newGuarantor.id, amount: newGuarantor.amount })">
        <p class="text-sm text-gray-700">Choose a member to take over {{ replacing.full_name }}'s guarantee of {{ formatMoney(replacing.amount) }}. They are asked first; {{ replacing.full_name }} is released once they agree.</p>
        <div v-if="formError" class="rounded-lg bg-red-50 px-3 py-2 text-sm text-red-700" role="alert">{{ formError }}</div>
        <MemberPicker
          for-guarantee
          v-if="!newGuarantor"
          :exclude="[loan.user_id, ...(loan.guarantors ?? []).map((g) => g.guarantor_id)]"
          @pick="newGuarantor = { ...$event, amount: replacing!.amount }"
        />
        <div v-else class="flex flex-wrap items-center gap-3 rounded-lg border border-gray-200 p-3">
          <p class="flex-1 font-medium">{{ newGuarantor.full_name }}</p>
          <input v-model="newGuarantor.amount" class="input w-40 tabular-nums" inputmode="numeric" aria-label="Amount to guarantee" />
          <button type="button" class="btn-ghost px-2 py-1" @click="newGuarantor = null">Change</button>
        </div>
        <div class="sheet-actions flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
          <button type="button" class="btn-secondary" @click="dialog = null">Cancel</button>
          <button type="submit" class="btn-primary" :disabled="busy || !newGuarantor">Ask them</button>
        </div>
      </form>
    </Modal>

    <Modal v-if="dialog === 'months' && loan" title="Change how long the loan runs" @close="dialog = null">
      <form class="space-y-4" @submit.prevent="act(`/loans/${loan.id}/months`, { months: Number(newMonths), reason: form.reason })">
        <p class="text-sm text-gray-600">
          {{ loan.loan_no }} runs over <strong>{{ loan.months }} months</strong> now.
          <template v-if="loan.status === 'active'">It is re-planned from its payout date ({{ formatDate(loan.disbursed_on) }}) over the new months, and every repayment already made counts towards it.</template>
          <template v-else>Its schedule is set when it is paid out.</template>
        </p>
        <div v-if="formError" class="rounded-lg bg-red-50 px-3 py-2 text-sm text-red-700" role="alert">{{ formError }}</div>
        <div>
          <label for="new-months" class="label">Months</label>
          <div class="flex flex-wrap items-center gap-2">
            <input id="new-months" v-model="newMonths" class="input w-28 text-lg font-semibold tabular-nums" inputmode="numeric" autocomplete="off" />
            <button
              v-for="m in [6, 12, 18, 24, 36]"
              :key="m"
              type="button"
              class="rounded-full border px-3 py-1 text-xs font-semibold"
              :class="Number(newMonths) === m ? 'border-brand bg-navy-50 text-navy-800' : 'border-line text-gray-600 hover:bg-gray-50'"
              @click="newMonths = String(m)"
            >{{ m }}</button>
          </div>
        </div>
        <!-- What changes -->
        <div v-if="monthsQuote" class="rounded-xl border border-line">
          <dl class="grid grid-cols-3 text-sm">
            <dt class="px-3 py-2 text-gray-500" />
            <dt class="px-3 py-2 text-right text-xs font-semibold uppercase tracking-wide text-gray-500">Now</dt>
            <dt class="px-3 py-2 text-right text-xs font-semibold uppercase tracking-wide text-navy-700">New</dt>
            <dd class="border-t border-line px-3 py-2 text-gray-600">Months</dd>
            <dd class="border-t border-line px-3 py-2 text-right tabular-nums">{{ monthsQuote.before }}</dd>
            <dd class="border-t border-line px-3 py-2 text-right font-semibold tabular-nums">{{ monthsQuote.months }}</dd>
            <dd class="border-t border-line px-3 py-2 text-gray-600">Each month</dd>
            <dd class="border-t border-line px-3 py-2 text-right tabular-nums">{{ formatMoney(monthsQuote.monthly_before) }}</dd>
            <dd class="border-t border-line px-3 py-2 text-right font-semibold tabular-nums">{{ formatMoney(monthsQuote.monthly) }}</dd>
            <dd class="border-t border-line px-3 py-2 text-gray-600">Total interest</dd>
            <dd class="border-t border-line px-3 py-2 text-right tabular-nums">{{ formatMoney(monthsQuote.interest_before) }}</dd>
            <dd class="border-t border-line px-3 py-2 text-right font-semibold tabular-nums">{{ formatMoney(monthsQuote.interest) }}</dd>
          </dl>
          <p v-if="monthsQuote.paid_out && monthsQuote.last_due" class="border-t border-line px-3 py-2 text-xs text-gray-600">The last payment would be due {{ formatDate(monthsQuote.last_due) }}.</p>
          <p v-if="monthsQuote.over_type_max" class="border-t border-line bg-amber-50 px-3 py-2 text-xs text-amber-900">
            Longer than the {{ monthsQuote.product_name ?? 'loan type' }}'s usual {{ monthsQuote.over_type_max }} months. You can still set it.
          </p>
        </div>
        <p v-else-if="monthsQuoteError" class="text-sm text-amber-800">{{ monthsQuoteError }}</p>
        <div>
          <label for="months-reason" class="label">Why</label>
          <input id="months-reason" v-model="form.reason" class="input" maxlength="255" placeholder="e.g. Committee decision of 15 November" />
          <p class="mt-1 text-xs text-gray-500 phone-hide">Kept with the loan and sent to the borrower with the new monthly payment.</p>
        </div>
        <div class="sheet-actions flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
          <button type="button" class="btn-secondary" @click="dialog = null">Cancel</button>
          <button type="submit" class="btn-primary" :disabled="busy || !monthsQuote || !form.reason.trim()">Change to {{ newMonths || '…' }} months</button>
        </div>
      </form>
    </Modal>

    <Modal v-if="dialog === 'paper' && loan" title="Record a signed guarantee form" @close="dialog = null">
      <form class="space-y-4" @submit.prevent="newGuarantor && act(`/loans/${loan.id}/guarantors/paper`, { user_id: newGuarantor.id, amount: newGuarantor.amount, signed_on: form.date })">
        <p class="text-sm text-gray-600">
          For a member who signed the printed form instead of agreeing online. The same rules apply: the amount must fit in their free savings,
          and it is held from their savings like any guarantee. Keep the signed form on file.
        </p>
        <div v-if="formError" class="rounded-lg bg-red-50 px-3 py-2 text-sm text-red-700" role="alert">{{ formError }}</div>
        <div>
          <p class="label">Guarantor</p>
          <MemberPicker
            for-guarantee
            v-if="!newGuarantor"
            :exclude="[loan.user_id, ...(loan.guarantors ?? []).filter((g) => g.status === 'accepted').map((g) => g.guarantor_id)]"
            @pick="newGuarantor = { ...$event, amount: form.amount }"
          />
          <div v-else class="flex items-center justify-between gap-3 rounded-lg border border-line p-3">
            <p class="font-medium">{{ newGuarantor.full_name }} <span v-if="newGuarantor.account_no" class="font-mono text-xs text-gray-500">{{ newGuarantor.account_no }}</span></p>
            <button type="button" class="btn-ghost px-2 py-1" @click="newGuarantor = null">Change</button>
          </div>
        </div>
        <div v-if="newGuarantor" class="grid gap-4 sm:grid-cols-2">
          <div>
            <label for="paper-amount" class="label">Amount they guarantee (as written on the form)</label>
            <input id="paper-amount" v-model="newGuarantor.amount" class="input tabular-nums" inputmode="numeric" autocomplete="off" />
          </div>
          <div>
            <label for="paper-date" class="label">Date signed</label>
            <input id="paper-date" v-model="form.date" type="date" class="input" :max="today" />
          </div>
        </div>
        <div class="sheet-actions flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
          <button type="button" class="btn-secondary" @click="dialog = null">Cancel</button>
          <button type="submit" class="btn-primary" :disabled="busy || !newGuarantor || !newGuarantor.amount">Record the guarantee</button>
        </div>
      </form>
    </Modal>

    <Modal v-if="dialog === 'guarantor' && loan" title="Ask another guarantor" @close="dialog = null">
      <form class="space-y-4" @submit.prevent="newGuarantor && act(`/loans/${loan.id}/guarantors`, { user_id: newGuarantor.id, amount: newGuarantor.amount })">
        <div v-if="formError" class="rounded-lg bg-red-50 px-3 py-2 text-sm text-red-700" role="alert">{{ formError }}</div>
        <p v-if="loan.guarantee_shortfall && Number(loan.guarantee_shortfall.unasked) > 0" class="text-sm text-gray-700">
          Still to be guaranteed: <span class="font-semibold tabular-nums">{{ formatMoney(loan.guarantee_shortfall.unasked) }}</span>. Choose a member to ask for it.
        </p>
        <MemberPicker
          for-guarantee
          v-if="!newGuarantor"
          :exclude="(loan.guarantors ?? []).filter((g) => g.status !== 'declined').map((g) => g.guarantor_id)"
          @pick="newGuarantor = { ...$event, amount: String(Math.round(Number(Number(loan.guarantee_shortfall?.unasked) > 0 ? loan.guarantee_shortfall!.unasked : loan.guarantee_shortfall?.amount ?? 0)) || '') }"
        />
        <div v-else class="flex flex-wrap items-center gap-3 rounded-lg border border-gray-200 p-3">
          <p class="flex-1 font-medium">{{ newGuarantor.full_name }}</p>
          <input v-model="newGuarantor.amount" class="input w-40 tabular-nums" inputmode="numeric" aria-label="Amount to guarantee" />
          <button type="button" class="btn-ghost px-2 py-1" @click="newGuarantor = null">Change</button>
        </div>
        <div class="sheet-actions flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
          <button type="button" class="btn-secondary" @click="dialog = null">Cancel</button>
          <button type="submit" class="btn-primary" :disabled="busy || !newGuarantor || !newGuarantor.amount">Send request</button>
        </div>
      </form>
    </Modal>
  </div>
</template>
