<script setup lang="ts">
import { onMounted, ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import { ArrowDownTrayIcon, MagnifyingGlassIcon } from '@heroicons/vue/24/outline'
import { api, ApiError } from '@/api'
import { formatDate, formatMoney } from '@/money'
import { useAuth } from '@/stores/auth'
import { downloadLoanForm, type LoanForm } from '@/documents'
import PageHeader from '@/components/PageHeader.vue'
import EmptyState from '@/components/EmptyState.vue'

/**
 * Every loan form the SACCO has issued: one for each loan approved and paid out in this system,
 * made at payout and sent to the borrower. The office downloads or prints any of them here.
 */
interface Row {
  id: number
  loan_no: string
  amount: string
  months: number
  disbursed_on: string
  disbursement_ref: string | null
  status: string
  borrower_name: string
  borrower_account_no: string | null
  product_name: string | null
  approved_by: string | null
}

const auth = useAuth()
const router = useRouter()
const year = ref(String(new Date().getFullYear()))
const q = ref('')
const rows = ref<Row[] | null>(null)
const years = ref<number[]>([])
const error = ref('')
const making = ref<number | null>(null)

let timer: ReturnType<typeof setTimeout> | undefined
async function load() {
  error.value = ''
  try {
    const res = await api.get<{ forms: Row[]; years: number[] }>('/loan-forms', { year: year.value, q: q.value.trim() })
    rows.value = res.forms
    years.value = res.years
  } catch (e) {
    error.value = e instanceof ApiError ? e.message : 'Couldn\'t load the loan forms.'
  }
}
onMounted(load)
watch(year, load)
watch(q, () => {
  clearTimeout(timer)
  timer = setTimeout(load, 300)
})

async function download(r: Row) {
  making.value = r.id
  try {
    const { form } = await api.get<{ form: LoanForm }>(`/loans/${r.id}/form`)
    await downloadLoanForm(form, { sacco: auth.sacco, user: auth.user?.full_name ?? null })
  } catch (e) {
    error.value = e instanceof ApiError ? e.message : 'The loan form couldn\'t be made.'
  } finally {
    making.value = null
  }
}
</script>

<template>
  <div>
    <PageHeader title="Loan forms">
      A loan form is made for every loan the moment it is paid out, and sent to the borrower: the loan, its terms, who approved and paid it out, and when each payment is due.
    </PageHeader>

    <div class="mt-5 flex flex-wrap items-end gap-3">
      <div class="w-36">
        <label for="lf-year" class="label">Year</label>
        <select id="lf-year" v-model="year" class="input">
          <option v-for="y in years.length ? years : [new Date().getFullYear()]" :key="y" :value="String(y)">{{ y }}</option>
          <option value="all">All years</option>
        </select>
      </div>
      <div class="relative min-w-[14rem] flex-1 sm:max-w-sm">
        <label for="lf-q" class="label">Find</label>
        <MagnifyingGlassIcon class="pointer-events-none absolute bottom-2.5 left-3 h-4 w-4 text-gray-400" aria-hidden="true" />
        <input id="lf-q" v-model="q" type="search" class="input pl-9" placeholder="Name, account or loan number" />
      </div>
    </div>

    <div v-if="error" class="mt-4 rounded-lg bg-red-50 px-3 py-2 text-sm text-red-700" role="alert">{{ error }}</div>

    <div v-if="rows && rows.length" class="card mt-5 overflow-x-auto">
      <table v-stack class="w-full text-sm">
        <thead class="bg-gray-50 text-left text-xs font-medium uppercase tracking-wide text-gray-500">
          <tr>
            <th class="px-4 py-2.5">Loan</th>
            <th class="px-4 py-2.5">Member</th>
            <th class="px-4 py-2.5 text-right">Amount</th>
            <th class="px-4 py-2.5">Paid out</th>
            <th class="px-4 py-2.5">Approved by</th>
            <th class="px-4 py-2.5"><span class="sr-only">Loan form</span></th>
          </tr>
        </thead>
        <tbody class="divide-y divide-gray-100">
          <tr v-for="r in rows" :key="r.id" class="cursor-pointer" @click="router.push({ name: 'loan', params: { id: r.id } })">
            <td class="px-4 py-3">
              <p class="font-mono font-medium">{{ r.loan_no }}</p>
              <p class="text-xs text-gray-500">{{ r.product_name ?? 'Loan' }} · {{ r.months }} months</p>
            </td>
            <td class="px-4 py-3">
              <p class="font-medium">{{ r.borrower_name }}</p>
              <p class="font-mono text-xs text-gray-500">{{ r.borrower_account_no }}</p>
            </td>
            <td class="px-4 py-3 text-right font-semibold tabular-nums">{{ formatMoney(r.amount) }}</td>
            <td class="px-4 py-3">{{ formatDate(r.disbursed_on) }}<p v-if="r.disbursement_ref" class="text-xs text-gray-500">{{ r.disbursement_ref }}</p></td>
            <td class="px-4 py-3">{{ r.approved_by ?? '—' }}</td>
            <td class="px-4 py-3 text-right">
              <button type="button" class="btn-secondary whitespace-nowrap" :disabled="making === r.id" @click.stop="download(r)">
                <ArrowDownTrayIcon class="h-4 w-4" aria-hidden="true" />{{ making === r.id ? 'Making it…' : 'Loan form' }}
              </button>
            </td>
          </tr>
        </tbody>
      </table>
    </div>
    <div v-else-if="rows" class="card mt-5">
      <EmptyState
        :title="q ? 'No loan form matches' : 'No loan forms yet'"
        :text="q ? `Nothing matches “${q}”.` : 'A loan form is made automatically when a loan approved in this system is paid out. Loans brought in from the old records have none.'"
      />
    </div>
    <div v-else-if="!error" class="card mt-5 h-48 animate-pulse" aria-hidden="true" />
  </div>
</template>
