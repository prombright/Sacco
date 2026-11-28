<script setup lang="ts">
import { computed, reactive, ref } from 'vue'
import { PencilSquareIcon } from '@heroicons/vue/24/outline'
import type { User } from '@/types'
import { formatDate } from '@/money'
import { api, ApiError } from '@/api'
import { useAuth } from '@/stores/auth'

/** A member's personal details (KYC). Read-only, unless `editable` (their own profile) - then they
 * can correct their contact details: email, phone and address. Everything else goes through the office. */
const props = defineProps<{ user: User; editable?: boolean }>()
const emit = defineEmits<{ updated: [User] }>()
const auth = useAuth()

const age = computed(() => {
  if (!props.user.date_of_birth) return null
  const b = new Date(props.user.date_of_birth + 'T00:00:00')
  const now = new Date()
  return now.getFullYear() - b.getFullYear() - (now < new Date(now.getFullYear(), b.getMonth(), b.getDate()) ? 1 : 0)
})

const rows = computed<[string, string | null][]>(() => [
  ['Account number', props.user.account_no],
  ['Member since', props.user.joined_on ? formatDate(props.user.joined_on) : null],
  ['Employee number', props.user.employee_no],
  ['Email', props.user.email],
  ['Phone', props.user.phone],
  ['National ID', props.user.national_id],
  ['Date of birth', props.user.date_of_birth ? `${formatDate(props.user.date_of_birth)} (${age.value})` : null],
  ['Gender', props.user.gender ? props.user.gender[0].toUpperCase() + props.user.gender.slice(1) : null],
  ['Department', props.user.department],
  ['Position', props.user.position],
  ['Address', props.user.address],
])
const missing = computed(() => rows.value.filter(([, v]) => !v).length)

// --- Editing my own contact details
const editing = ref(false)
const busy = ref(false)
const error = ref('')
const form = reactive({ email: '', phone: '', address: '' })

function startEdit() {
  form.email = props.user.email ?? ''
  form.phone = props.user.phone ?? ''
  form.address = props.user.address ?? ''
  error.value = ''
  editing.value = true
}

async function saveEdit() {
  busy.value = true
  error.value = ''
  try {
    const res = await api.patch<{ user: User }>('/me/profile', { email: form.email.trim(), phone: form.phone.trim(), address: form.address.trim() })
    emit('updated', res.user)
    // keep the signed-in person's own copy fresh (email shows around the app)
    if (auth.user && auth.user.id === res.user.id) {
      auth.user.email = res.user.email
      auth.user.phone = res.user.phone
      auth.user.address = res.user.address
    }
    editing.value = false
  } catch (err) {
    error.value = err instanceof ApiError ? err.message : 'Couldn\'t save. Please try again.'
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <section class="card p-5">
    <div class="flex items-start justify-between gap-3">
      <h2 class="font-semibold">Details</h2>
      <button v-if="editable && !editing" type="button" class="btn-ghost px-2 py-1 text-sm" @click="startEdit">
        <PencilSquareIcon class="h-4 w-4" aria-hidden="true" />Edit my contact details
      </button>
    </div>

    <!-- Edit mode: the member's own contact details -->
    <form v-if="editing" class="mt-4 space-y-4" novalidate @submit.prevent="saveEdit">
      <p class="text-sm text-gray-600">Keep your own email, phone and address up to date. Everything else is changed by the SACCO office.</p>
      <div v-if="error" class="rounded-lg bg-red-50 px-3 py-2 text-sm text-red-700" role="alert">{{ error }}</div>
      <div>
        <label for="my-email" class="label">Email</label>
        <input id="my-email" v-model="form.email" type="email" class="input" autocomplete="email" autocapitalize="none" spellcheck="false" placeholder="you@example.com" />
        <p class="mt-1 text-xs text-gray-500">Used for your messages by email and to reset your own password.</p>
      </div>
      <div>
        <label for="my-phone" class="label">Phone</label>
        <input id="my-phone" v-model="form.phone" type="tel" class="input" autocomplete="tel" placeholder="e.g. 07xx xxx xxx" />
      </div>
      <div>
        <label for="my-address" class="label">Address</label>
        <input id="my-address" v-model="form.address" class="input" autocomplete="street-address" placeholder="Where you live or work" />
      </div>
      <div class="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
        <button type="button" class="btn-secondary" :disabled="busy" @click="editing = false">Cancel</button>
        <button type="submit" class="btn-primary" :disabled="busy">{{ busy ? 'Saving…' : 'Save' }}</button>
      </div>
    </form>

    <!-- Read-only view -->
    <template v-else>
      <dl class="mt-4 grid gap-x-6 gap-y-3 text-sm sm:grid-cols-2">
        <div v-for="[label, value] in rows" :key="label">
          <dt class="text-xs text-gray-500">{{ label }}</dt>
          <dd :class="value ? 'font-medium' : 'text-gray-400'">{{ value || 'Not recorded' }}</dd>
        </div>
      </dl>
      <p v-if="!editable && missing > 3" class="mt-4 text-xs text-gray-500">{{ missing }} details aren't recorded yet. An admin can add them with "Edit details".</p>
    </template>
  </section>
</template>
