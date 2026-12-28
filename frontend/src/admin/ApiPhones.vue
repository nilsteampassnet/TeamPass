<script setup>
// The phones paired by QR code. Each one has its own access, that can be taken back.
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { count } from './pages.js'
import { fill } from './flow.js'
import SearchInput from '../frame/SearchInput.vue'
import PinnedList from './PinnedList.vue'

const props = defineProps({
  config: { type: Object, required: true },
  state: { type: Object, required: true },
  flow: { type: Object, required: true },
  done: { type: Function, required: true }
})
const { state, flow } = props
const t = props.config.texts
const DAY = 86400
const SOON = 7
const language = document.documentElement.lang || undefined
const day = seconds => new Date(seconds * 1000).toLocaleDateString(language, { dateStyle: 'medium' })

const total = computed(() => state.pages.api.devices)
const term = ref('')
const devices = ref([])
const hasMore = ref(false)
const isRead = ref(false)
// Device about to be removed
const asked = ref(0)
let turn = 0
const read = async (from = 0) => {
  if (total.value === null) return
  const mine = ++turn
  const answer = await flow.readDevices(term.value.trim(), from)
  // Something else was typed meanwhile
  if (!answer || mine !== turn) return
  const known = new Set(from ? devices.value.map(({ id }) => id) : [])
  const found = answer.devices.map(device => ({
    id: Number(device.id), person: Number(device.user_id), name: device.label || t.device_pairing_unnamed,
    who: [device.name, device.lastname].filter(Boolean).join(' ') || device.login, used: Number(device.last_used_at ?? 0), until: Number(device.expires_at ?? 0)
  }))
  devices.value = [...(from ? devices.value : []), ...found.filter(({ id }) => !known.has(id))]
  hasMore.value = answer.has_more
  isRead.value = true
}
let timer = 0
watch(term, () => {
  clearTimeout(timer)
  timer = setTimeout(read, 300)
})
onMounted(() => read())
onBeforeUnmount(() => clearTimeout(timer))

const now = Math.floor(Date.now() / 1000)
const until = seconds => {
  if (!seconds) return { text: t.pilot_device_forever }
  if (seconds <= now) return { text: fill(t.pilot_device_over, { date: day(seconds) }), isSoon: true }
  const days = Math.ceil((seconds - now) / DAY)
  return days <= SOON ? { text: count(t, 'pilot_device_soon', days), isSoon: true } : { text: fill(t.pilot_device_until, { date: day(seconds) }) }
}
const remove = async device => {
  if (!await flow.removeDevice(device.person, device.id)) return
  asked.value = 0
  devices.value = devices.value.filter(({ id }) => id !== device.id)
  props.done(fill(t.pilot_device_removed, { device: device.name, who: device.who }), null)
}
</script>

<template>
  <section class="rounded-2xl border border-default bg-default p-5">
    <p v-if="total === null" id="devices-old" class="flex gap-3 text-highlighted"><UIcon name="i-lucide-triangle-alert" class="size-6 shrink-0 text-warning" />{{ t.device_pairing_upgrade_needed }}</p>
    <PinnedList v-else :asked="term" bar-class="bg-default -mx-5 -mt-3 px-5 py-3">
      <template #bar>
        <div class="flex flex-wrap items-center gap-x-5 gap-y-2">
          <h2 id="devices-title" class="flex-1 basis-52 text-lg font-semibold text-highlighted">{{ total ? count(t, 'pilot_devices', total) : t.pilot_devices_none }}</h2>
          <SearchInput v-if="total" id="page-search" v-model="term" size="lg" class="flex-1 min-w-52" :placeholder="t.pilot_device_find" :clear-label="t.vault_clear_search" :aria-label="t.pilot_device_find" />
        </div>
      </template>
      <p class="text-sm text-muted">{{ total ? t.pilot_device_help : t.pilot_devices_none_help }}</p>
      <ul id="devices" class="mt-1 divide-y divide-default">
        <li v-for="device in devices" :key="device.id" class="py-2">
          <div class="flex flex-wrap items-center gap-x-4 gap-y-1">
            <span class="flex-1 basis-48 min-w-0"><b class="block text-highlighted break-words">{{ device.name }}</b><span class="block text-sm text-muted">{{ device.who }}</span></span>
            <span class="flex-1 basis-44">{{ device.used ? fill(t.pilot_device_used, { date: day(device.used) }) : t.pilot_device_never }}</span>
            <span class="flex-1 basis-40" :class="until(device.until).isSoon && 'font-medium text-warning'">{{ until(device.until).text }}</span>
            <UButton :id="'remove-' + device.id" size="lg" color="neutral" variant="outline" :aria-expanded="asked === device.id" @click="asked = asked === device.id ? 0 : device.id">{{ t.pilot_device_remove }}</UButton>
          </div>
          <div v-if="asked === device.id" class="my-2 rounded-xl bg-error/12 p-4 flex flex-wrap items-center gap-2"><b class="flex-1 basis-60 text-highlighted">{{ t.pilot_device_sure }}</b><UButton :id="'remove-go-' + device.id" size="lg" color="error" :loading="state.busy === 'pilot_device_remove'" @click="remove(device)">{{ t.pilot_device_remove }}</UButton><UButton size="lg" color="neutral" variant="ghost" @click="asked = 0">{{ t.pilot_draft_cancel }}</UButton></div>
        </li>
      </ul>
      <p v-if="isRead && total && !devices.length" id="devices-nothing" class="py-4 text-muted">{{ t.device_pairing_no_results }}</p>
      <UButton v-if="hasMore" id="more-devices" class="mt-2" size="lg" color="neutral" variant="ghost" @click="read(devices.length)">{{ t.pilot_devices_more }}</UButton>
    </PinnedList>
  </section>
</template>
