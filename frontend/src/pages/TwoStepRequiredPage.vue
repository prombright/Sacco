<script setup lang="ts">
import { computed, ref } from 'vue'
import { useRouter } from 'vue-router'
import { ShieldCheckIcon } from '@heroicons/vue/24/outline'
import { ApiError } from '@/api'
import { useAuth } from '@/stores/auth'
import SaccoMark from '@/components/SaccoMark.vue'
import TwoStepCard from '@/components/TwoStepCard.vue'

/**
 * Office accounts must use two-step login (Setup can turn the rule off). An office login turns it
 * on here; an office account reached from a member login sends the person back to that member
 * account, where the login they use is, to turn it on there.
 */
const auth = useAuth()
const router = useRouter()
const onMember = computed(() => auth.user?.two_step_required === 'member')
const enabled = ref(false)
const busy = ref(false)
const error = ref('')

async function goOn() {
  busy.value = true
  try {
    await auth.load()
    await router.replace('/')
  } finally {
    busy.value = false
  }
}
async function toMember() {
  busy.value = true
  error.value = ''
  try {
    await auth.switchAccount()
    await router.replace({ name: 'profile' })
  } catch (e) {
    error.value = e instanceof ApiError ? e.message : 'That didn\'t work.'
  } finally {
    busy.value = false
  }
}
async function signOut() {
  await auth.logout()
  await router.replace({ name: 'login' })
}
</script>

<template>
  <main class="flex min-h-screen items-center justify-center px-4 py-10">
    <div class="w-full max-w-lg">
      <div class="mb-6 flex flex-col items-center text-center">
        <SaccoMark :sacco="auth.sacco" size="lg" />
        <span class="mt-5 inline-flex h-12 w-12 items-center justify-center rounded-2xl bg-brand/10 text-brand"><ShieldCheckIcon class="h-7 w-7" aria-hidden="true" /></span>
        <h1 class="mt-3 text-xl font-semibold">Office accounts use two-step login</h1>
        <p class="mt-2 text-sm text-gray-600">
          The office handles everyone's money, so a password alone isn't enough. After your password you
          will also type a six-digit code from an app on your phone (Google Authenticator, Microsoft
          Authenticator or similar). It takes about a minute to set up.
        </p>
      </div>

      <div v-if="error" class="mb-4 rounded-lg bg-red-50 px-3 py-2 text-sm text-red-700" role="alert">{{ error }}</div>

      <template v-if="onMember">
        <div class="card space-y-4 p-6 text-sm text-gray-700">
          <p>
            You opened the office from your member account, so that is the login to protect. Switch back to it, turn
            two-step login on under <strong>Profile</strong>, then switch to the office again.
          </p>
          <button type="button" class="btn-primary w-full" :disabled="busy" @click="toMember">Go to my member account</button>
        </div>
      </template>
      <template v-else>
        <TwoStepCard @enabled="enabled = true" />
        <button v-if="enabled" type="button" class="btn-primary mt-4 w-full" :disabled="busy" @click="goOn">Continue to the office</button>
      </template>

      <p class="mt-6 text-center text-sm">
        <button type="button" class="font-semibold text-gray-600 hover:underline" @click="signOut">Sign out</button>
      </p>
    </div>
  </main>
</template>
