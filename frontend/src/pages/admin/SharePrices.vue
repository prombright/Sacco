<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { BanknotesIcon, PlusIcon, TrashIcon } from '@heroicons/vue/24/outline'
import { api, ApiError } from '@/api'
import { ask } from '@/confirm'
import { toast } from '@/toast'
import { formatDate, formatMoney } from '@/money'
import { useAuth } from '@/stores/auth'

/** The price of one share over time. A share is one whole share whatever it cost. */
interface Price {
  effective_from: string
  price: string
  note: string | null
}

const auth = useAuth()
const prices = ref<Price[]>([])
const current = ref('0')
const from = ref('')
const value = ref('')
const note = ref('')
const error = ref('')
const busy = ref(false)
const adding = ref(false)

function set(res: { prices: Price[]; current: string }) {
  prices.value = res.prices
  current.value = res.current
}

onMounted(async () => {
  try {
    set(await api.get<{ prices: Price[]; current: string }>('/share-prices'))
  } catch {
    /* a SACCO on an older version has no history yet */
  }
})

async function add() {
  error.value = ''
  busy.value = true
  try {
    set(await api.post<{ prices: Price[]; current: string }>('/share-prices', { effective_from: from.value, price: value.value, note: note.value }))
    from.value = ''
    value.value = ''
    note.value = ''
    adding.value = false
    toast('Share price saved; share counts were updated')
  } catch (e) {
    error.value = e instanceof ApiError ? e.message : 'Couldn\'t save the price.'
  } finally {
    busy.value = false
  }
}

async function remove(p: Price) {
  if (!(await ask(`Remove the price from ${formatDate(p.effective_from)}? Share counts will be worked out again.`))) return
  try {
    set(await api.post<{ prices: Price[]; current: string }>('/share-prices/delete', { effective_from: p.effective_from }))
    toast('Removed; share counts were updated')
  } catch (e) {
    error.value = e instanceof ApiError ? e.message : 'Couldn\'t remove it.'
  }
}
</script>

<template>
  <section class="card overflow-hidden">
    <div class="flex items-start gap-3 border-b border-line px-5 py-4">
      <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-xl icon-gold"><BanknotesIcon class="h-5 w-5" aria-hidden="true" /></span>
      <div class="min-w-0 flex-1">
        <h2 class="font-semibold">Share value</h2>
        <p class="text-sm text-gray-600">What one share costs, and from when. A share always counts as one whole share, whatever it cost — a 20,000 share and a 40,000 share each count as one. When the price changes, add the new price and the date it starts; shares bought from that date count at the new price, and everything already bought stays the same.</p>
      </div>
      <span class="shrink-0 rounded-full bg-[#eef0ff] px-3 py-1 text-sm font-semibold text-[#3034b0] dark:bg-white/10 dark:text-[#a5abfa]">Now: {{ formatMoney(current) }}</span>
    </div>

    <div class="p-5">
      <ul class="divide-y divide-line rounded-xl border border-line">
        <li v-for="p in prices" :key="p.effective_from" class="flex items-center justify-between gap-3 px-4 py-2.5 text-sm">
          <div class="min-w-0">
            <span class="font-semibold tabular-nums">{{ formatMoney(p.price) }}</span>
            <span class="text-gray-600"> · from {{ formatDate(p.effective_from) }}</span>
            <span v-if="p.note" class="text-gray-500"> · {{ p.note }}</span>
          </div>
          <button v-if="auth.isSuperAdmin && prices.length > 1" type="button" class="btn-ghost px-2 py-1 text-xs text-red-700 hover:bg-red-50" @click="remove(p)">
            <TrashIcon class="h-4 w-4" aria-hidden="true" />
          </button>
        </li>
        <li v-if="!prices.length" class="px-4 py-3 text-sm text-gray-500">No share price set yet.</li>
      </ul>

      <div v-if="error" class="mt-3 rounded-lg bg-red-50 px-3 py-2 text-sm text-red-700" role="alert">{{ error }}</div>

      <template v-if="auth.isSuperAdmin">
        <form v-if="adding" class="mt-4 grid gap-3 rounded-xl border border-line p-4 sm:grid-cols-[1fr_1fr_1.4fr_auto]" @submit.prevent="add">
          <div>
            <label for="sp-from" class="label">From</label>
            <input id="sp-from" v-model="from" type="date" class="input" />
          </div>
          <div>
            <label for="sp-value" class="label">Price (UGX)</label>
            <input id="sp-value" v-model="value" class="input tabular-nums" inputmode="numeric" placeholder="40000" />
          </div>
          <div>
            <label for="sp-note" class="label">Note (optional)</label>
            <input id="sp-note" v-model="note" class="input" placeholder="e.g. AGM 2025" />
          </div>
          <div class="flex items-end gap-2">
            <button type="submit" class="btn-primary" :disabled="busy || !from || !value">{{ busy ? 'Saving…' : 'Save' }}</button>
            <button type="button" class="btn-secondary" :disabled="busy" @click="adding = false">Cancel</button>
          </div>
        </form>
        <button v-else type="button" class="btn-secondary mt-4" @click="adding = true"><PlusIcon class="h-4 w-4" aria-hidden="true" />Add a price change</button>
      </template>
    </div>
  </section>
</template>
