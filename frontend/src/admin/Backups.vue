<script setup>
// 30 nights side by side. Choosing one says what going back to it would cost.
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import DialogTitle from '../frame/DialogTitle.vue'
import Box from './Box.vue'
import Command from './Command.vue'
import Former from './Former.vue'
import Rules from './Rules.vue'
import { fill } from './flow.js'
import { count } from './pages.js'
import { lastBackup, sizeOf } from './server.js'

const props = defineProps({
  config: { type: Object, required: true },
  state: { type: Object, required: true },
  flow: { type: Object, required: true },
  done: { type: Function, required: true }
})
const { state, flow } = props
const t = props.config.texts
const VIEW = 'backups'
const HANDLER = 'sources/backups.queries.php'
const language = document.documentElement.lang || undefined

const page = computed(() => state.pages[VIEW])
const nights = computed(() => page.value.nights)
// Read at noon: a browser some hours away from the server still names the same day
const day = (night, long) => new Date((night.day + 43200) * 1000).toLocaleDateString(language, long ? { weekday: 'long', day: 'numeric', month: 'long' } : { day: 'numeric' })
const hour = seconds => new Date(seconds * 1000).toLocaleTimeString(language, { timeStyle: 'short' })
const largest = computed(() => Math.max(1, ...nights.value.map(({ file }) => file?.size ?? 0)))
const picked = ref(lastBackup(nights.value))
const night = computed(() => nights.value[picked.value] ?? null)
// A new backup becomes the one looked at
watch(() => lastBackup(nights.value), last => { picked.value = last })
const lost = computed(() => {
  const { created, changed } = night.value.file
  return created + changed === 0 ? t.pilot_lost_nothing : fill(t.pilot_lost, { created: count(t, 'pilot_lost_created', created), changed: count(t, 'pilot_lost_changed', changed) })
})
const move = async event => {
  const way = { ArrowLeft: -1, ArrowRight: 1 }[event.key]
  if (!way) return
  event.preventDefault()
  let next = picked.value + way
  while (nights.value[next] && !nights.value[next].file) next += way
  if (!nights.value[next]) return
  picked.value = next
  await nextTick()
  document.getElementById('night-' + next)?.focus()
}

const runNow = async () => {
  if (await flow.askFormer('scheduled_run_now', null, {}, HANDLER)) props.done(t.pilot_backup_queued, null)
}
let timer
watch(() => page.value.pending, on => {
  window.clearInterval(timer)
  if (on) timer = window.setInterval(() => flow.refresh(), 8000)
}, { immediate: true })
onBeforeUnmount(() => window.clearInterval(timer))

// ---- going back: a command to run on the server, after everything is said
const going = ref(false)
const sure = ref(false)
const key = ref('')
const command = ref('')
const goBack = () => { sure.value = false; key.value = ''; command.value = ''; going.value = true }
const prepare = async () => {
  const answer = await flow.askFormer('prepare_restore_cli', { serverScope: 'scheduled', serverFile: night.value.file.name, overrideKey: key.value }, {}, HANDLER)
  key.value = ''
  if (answer) command.value = answer.command
}

// ---- recovery kit
const making = ref(false)
const phrase = ref('')
const again = ref('')
const kit = ref('')
watch(making, () => { phrase.value = ''; again.value = ''; kit.value = '' })
const make = async () => {
  const answer = await flow.askFormer('recovery_package_create', { passphrase: phrase.value }, {}, HANDLER)
  phrase.value = ''
  again.value = ''
  if (answer) kit.value = answer.download
}
// The receipt is written by the download itself
const downloaded = () => window.setTimeout(() => { making.value = false; flow.refresh() }, 2500)

const wish = () => {
  if (!state.wish) return
  if (state.wish.run) runNow()
  state.wish = null
}
watch(() => state.wish, wish)
onMounted(wish)
</script>

<template>
  <div class="space-y-5">
    <div v-if="page.failed !== null" id="backup-failed" class="rounded-2xl bg-error/10 p-4 flex gap-3"><UIcon name="i-lucide-triangle-alert" class="size-6 shrink-0 text-error" /><p class="min-w-0 text-highlighted break-words">{{ t.pilot_backup_failed }} {{ page.failed }}</p></div>
    <Box :title="t.pilot_nights" :note="fill(t.pilot_nights_free, { size: page.free })">
      <template #tools><UButton id="backup-now" size="lg" icon="i-lucide-archive" :loading="page.pending || state.busy === 'scheduled_run_now'" @click="runNow">{{ page.pending ? t.pilot_backup_running : t.pilot_backup_now }}</UButton></template>
      <div id="nights" class="grid grid-cols-10 @3xl:grid-cols-[repeat(30,minmax(0,1fr))] gap-1" role="group" :aria-label="t.pilot_nights" @keydown="move">
        <button v-for="(entry, index) in nights" :id="'night-' + index" :key="entry.day" type="button" class="h-20 @3xl:h-32 rounded-md flex flex-col justify-end items-center" :class="[picked === index ? 'bg-(--tint) ring-2 ring-primary' : entry.file && 'hover:bg-elevated', entry.file && 'cursor-pointer']" :disabled="!entry.file" :tabindex="picked === index ? 0 : -1" :aria-pressed="picked === index" :aria-label="entry.file ? `${day(entry, true)}, ${sizeOf(entry.file.size)}` : `${day(entry, true)}, ${t.pilot_night_none}`" :title="day(entry, true)" @click="picked = index"><span class="w-3/5 rounded-t-sm" :class="entry.file ? 'bg-primary' : 'bg-accented'" :style="{ height: entry.file ? `${Math.max(8, entry.file.size / largest * 62)}%` : '3px' }" /><span class="text-xs py-1" :class="picked === index ? 'font-bold text-highlighted' : 'text-muted'">{{ day(entry) }}</span></button>
      </div>
      <div v-if="night" id="night" class="mt-4 rounded-xl bg-(--tint) p-4 flex flex-wrap items-center gap-x-6 gap-y-3" aria-live="polite">
        <div class="flex-1 basis-80 min-w-0"><h3 class="text-xl font-bold text-highlighted first-letter:uppercase">{{ day(night, true) }}, {{ hour(night.file.at) }}</h3><p class="mt-1">{{ sizeOf(night.file.size) }}. {{ lost }}</p></div>
        <UButton id="go-back" size="xl" color="neutral" variant="outline" icon="i-lucide-history" @click="goBack">{{ t.pilot_go_back }}</UButton>
      </div>
      <p v-else id="no-backup" class="mt-4 rounded-xl bg-warning/15 p-4 text-highlighted">{{ t.pilot_nights_none }}</p>
      <p v-if="page.away" class="mt-3 flex items-start gap-2"><UIcon :name="page.away.fine ? 'i-lucide-check' : 'i-lucide-triangle-alert'" class="size-5 mt-0.5 shrink-0" :class="page.away.fine ? 'text-success' : 'text-warning'" /><span class="min-w-0 break-words">{{ page.away.fine ? t.pilot_away_fine : t.pilot_away_failed }} <template v-if="!page.away.fine">{{ page.away.why }}</template></span></p>
    </Box>
    <div class="grid grid-cols-1 @4xl:grid-cols-[minmax(0,1.4fr)_minmax(0,1fr)] gap-5 items-start">
      <Rules :view="VIEW" :config="config" :state="state" :flow="flow" :done="done" />
      <Box :title="t.pilot_kit">
        <p>{{ t.pilot_kit_help }}</p>
        <p id="kit" class="mt-3 flex items-start gap-2 font-medium" :class="page.kit.fine ? 'text-success' : 'text-warning'"><UIcon :name="page.kit.fine ? 'i-lucide-check' : 'i-lucide-triangle-alert'" class="size-5 mt-0.5 shrink-0" />{{ page.kit.line }}</p>
        <UButton id="recovery" class="mt-3" size="xl" icon="i-lucide-briefcase-medical" :color="page.kit.fine ? 'neutral' : 'primary'" :variant="page.kit.fine ? 'outline' : 'solid'" @click="making = true">{{ page.kit.made ? t.pilot_kit_again : t.pilot_kit_make }}</UButton>
      </Box>
    </div>
    <Former page="backups" :name="t.pilot_former_backups">{{ t.pilot_former_backups_help }}</Former>

    <UModal v-model:open="going" :description="t.pilot_go_back_help">
      <template #title><DialogTitle icon="i-lucide-history" tone="warning">{{ t.pilot_go_back }}</DialogTitle></template>
      <template #body>
        <form v-if="night" class="space-y-4" autocomplete="off" @submit.prevent="prepare">
          <p class="text-lg text-highlighted"><span class="first-letter:uppercase inline-block">{{ day(night, true) }}, {{ hour(night.file.at) }}.</span> {{ lost }}</p>
          <p>{{ t.pilot_go_back_how }}</p>
          <template v-if="!command">
            <UFormField :label="t.pilot_go_back_key" :help="t.pilot_go_back_key_help"><UInput id="restore-key" v-model="key" type="password" size="xl" class="w-full" autocomplete="new-password" /></UFormField>
            <UCheckbox id="sure" v-model="sure" size="xl" :label="t.pilot_go_back_sure" :ui="{ label: 'cursor-pointer', base: 'cursor-pointer' }" />
            <UButton id="prepare" type="submit" size="xl" :disabled="!sure" :loading="state.busy === 'prepare_restore_cli'">{{ t.pilot_go_back_prepare }}</UButton>
          </template>
          <template v-else><Command id="copy-command" :texts="t" :text="command" /><p class="text-sm text-muted">{{ t.pilot_go_back_hour }}</p></template>
        </form>
      </template>
    </UModal>

    <UModal v-model:open="making" :description="t.pilot_kit_phrase_help">
      <template #title><DialogTitle icon="i-lucide-briefcase-medical">{{ t.pilot_kit_make }}</DialogTitle></template>
      <template #body>
        <form v-if="!kit" class="space-y-4" autocomplete="off" @submit.prevent="make">
          <UFormField :label="t.pilot_kit_phrase" :help="t.pilot_kit_phrase_min"><UInput id="kit-phrase" v-model="phrase" type="password" size="xl" class="w-full" autofocus autocomplete="new-password" /></UFormField>
          <UFormField :label="t.pilot_kit_phrase_again" :error="again && again !== phrase ? t.pilot_kit_phrase_differs : undefined"><UInput id="kit-again" v-model="again" type="password" size="xl" class="w-full" autocomplete="new-password" /></UFormField>
          <UButton id="kit-go" type="submit" size="xl" :disabled="phrase.length < 12 || again !== phrase" :loading="state.busy === 'recovery_package_create'">{{ t.pilot_kit_go }}</UButton>
        </form>
        <div v-else class="space-y-4"><p class="text-highlighted">{{ t.pilot_kit_ready }}</p><UButton id="kit-download" size="xl" icon="i-lucide-download" :to="kit" external @click="downloaded">{{ t.pilot_kit_download }}</UButton></div>
      </template>
    </UModal>
  </div>
</template>
