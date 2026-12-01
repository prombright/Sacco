<script setup lang="ts">
import { onMounted, onUnmounted, ref } from 'vue'
import { ArrowPathIcon } from '@heroicons/vue/24/outline'
import { api, ApiError } from '@/api'
import { ago, initials, roleName, type DevActivity, type OnlinePerson, type SignIn } from './dev'

/** Live across every SACCO: who is online now, what people just did, and recent sign-ins */
interface Live {
  online: OnlinePerson[]
  activity: DevActivity[]
  sign_ins: SignIn[]
}

const data = ref<Live | null>(null)
const error = ref('')
const refreshing = ref(false)
let timer: ReturnType<typeof setInterval> | undefined

async function load() {
  refreshing.value = true
  try {
    data.value = await api.get<Live>('/dev/online')
    error.value = ''
  } catch (e) {
    error.value = e instanceof ApiError ? e.message : 'Couldn\'t load the live view.'
  } finally {
    refreshing.value = false
  }
}

onMounted(() => {
  load()
  timer = setInterval(load, 30000) // keep it live without a page reload
})
onUnmounted(() => clearInterval(timer))

/** A short, readable device label from a browser's user-agent string */
function device(ua: string | null): string {
  if (!ua) return 'Unknown device'
  const os = /Android/i.test(ua) ? 'Android' : /iPhone|iPad|iOS/i.test(ua) ? 'iPhone/iPad' : /Windows/i.test(ua) ? 'Windows' : /Mac OS X|Macintosh/i.test(ua) ? 'Mac' : /Linux/i.test(ua) ? 'Linux' : ''
  const br = /Edg/i.test(ua) ? 'Edge' : /OPR|Opera/i.test(ua) ? 'Opera' : /Chrome/i.test(ua) ? 'Chrome' : /Firefox/i.test(ua) ? 'Firefox' : /Safari/i.test(ua) ? 'Safari' : ''
  return [br, os].filter(Boolean).join(' · ') || 'Browser'
}
</script>

<template>
  <div>
    <div class="flex flex-wrap items-end justify-between gap-4">
      <div>
        <p class="eyebrow">Developer portal</p>
        <h1 class="mt-1 flex items-center gap-2 text-2xl font-bold sm:text-3xl">
          <span class="relative flex h-3 w-3" aria-hidden="true"><span v-if="data?.online.length" class="absolute inline-flex h-full w-full animate-ping rounded-full bg-emerald-400 opacity-75" /><span class="relative inline-flex h-3 w-3 rounded-full" :class="data?.online.length ? 'bg-emerald-500' : 'bg-gray-300'" /></span>
          Who's online
        </h1>
        <p class="mt-1 text-gray-600">Across every SACCO, live — who is signed in now and what people are doing. Updates on its own every 30 seconds.</p>
      </div>
      <button type="button" class="btn-secondary" :disabled="refreshing" @click="load"><ArrowPathIcon class="h-4 w-4" :class="{ 'animate-spin': refreshing }" aria-hidden="true" />Refresh</button>
    </div>

    <div v-if="error" class="mt-6 rounded-lg bg-red-50 px-3 py-2 text-sm text-red-700" role="alert">{{ error }}</div>

    <template v-if="data">
      <!-- Online now -->
      <section class="card mt-6 p-5" aria-labelledby="online-title">
        <div class="flex items-center justify-between gap-2">
          <h2 id="online-title" class="font-semibold">Online now</h2>
          <span class="text-sm text-gray-500">{{ data.online.length }} {{ data.online.length === 1 ? 'person' : 'people' }} · active in the last 5 minutes</span>
        </div>
        <ul v-if="data.online.length" class="mt-4 grid gap-2 sm:grid-cols-2 lg:grid-cols-3">
          <li v-for="p in data.online" :key="p.sacco_id + '-' + p.id">
            <RouterLink :to="{ name: 'dev-sacco', params: { id: p.sacco_id }, query: { tab: 'signins' } }" class="flex items-center gap-3 rounded-xl border border-line p-3 transition hover:border-emerald-300 hover:bg-emerald-50/40">
              <span class="relative inline-flex h-9 w-9 shrink-0 items-center justify-center rounded-full bg-navy-50 text-xs font-bold text-navy-800">
                {{ initials(p.full_name) }}
                <span class="absolute -bottom-0.5 -right-0.5 h-3 w-3 rounded-full border-2 border-surface bg-emerald-500" aria-hidden="true" />
              </span>
              <span class="min-w-0 flex-1">
                <span class="block truncate font-medium">{{ p.full_name }}</span>
                <span class="block truncate text-xs text-gray-500">{{ roleName(p.role) }} · {{ p.sacco }}</span>
              </span>
              <span class="shrink-0 text-xs text-gray-400">{{ ago(p.last_seen_at) }}</span>
            </RouterLink>
          </li>
        </ul>
        <p v-else class="mt-3 text-sm text-gray-500">Nobody is online right now.</p>
      </section>

      <div class="mt-4 grid gap-4 xl:grid-cols-2">
        <!-- What people did -->
        <section class="card p-5" aria-labelledby="did-title">
          <h2 id="did-title" class="font-semibold">What people did</h2>
          <p class="mt-1 text-sm text-gray-500">The latest actions across every SACCO, newest first.</p>
          <ol class="mt-3 divide-y divide-line text-sm">
            <li v-for="(a, i) in data.activity" :key="i" class="flex gap-3 py-2.5">
              <span class="mt-1.5 h-2 w-2 shrink-0 rounded-full" :class="a.actor_role === 'super_admin' ? 'bg-saffron-500' : a.actor === 'System provider' ? 'bg-red-500' : 'bg-navy-200'" aria-hidden="true" />
              <div class="min-w-0 flex-1">
                <p><span class="font-semibold">{{ a.actor }}</span> <span class="text-gray-700">{{ a.text }}</span></p>
                <p class="text-xs text-gray-500">
                  <RouterLink :to="{ name: 'dev-sacco', params: { id: a.sacco_id }, query: { tab: 'activity' } }" class="hover:text-brand hover:underline">{{ a.sacco }}</RouterLink>
                  · {{ ago(a.at) }}
                </p>
              </div>
            </li>
            <li v-if="!data.activity.length" class="py-3 text-gray-500">Nothing yet.</li>
          </ol>
        </section>

        <!-- Recent sign-ins -->
        <section class="card p-5" aria-labelledby="in-title">
          <h2 id="in-title" class="font-semibold">Recent sign-ins</h2>
          <p class="mt-1 text-sm text-gray-500">Who logged in, when, and from where.</p>
          <ol class="mt-3 divide-y divide-line text-sm">
            <li v-for="(l, i) in data.sign_ins" :key="i" class="flex items-start justify-between gap-3 py-2.5">
              <div class="min-w-0">
                <p class="font-medium">{{ l.full_name }} <span class="text-xs font-normal text-gray-500">{{ roleName(l.role) }}</span></p>
                <p class="text-xs text-gray-500">
                  <RouterLink :to="{ name: 'dev-sacco', params: { id: l.sacco_id }, query: { tab: 'signins' } }" class="hover:text-brand hover:underline">{{ l.sacco }}</RouterLink>
                  · {{ device(l.user_agent) }}<template v-if="l.ip"> · {{ l.ip }}</template>
                </p>
              </div>
              <span class="shrink-0 text-right text-xs text-gray-500">{{ ago(l.created_at) }}</span>
            </li>
            <li v-if="!data.sign_ins.length" class="py-3 text-gray-500">No sign-ins yet.</li>
          </ol>
        </section>
      </div>
    </template>

    <div v-else-if="!error" class="mt-6 h-40 animate-pulse rounded-2xl bg-surface" aria-hidden="true" />
  </div>
</template>
