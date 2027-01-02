<script setup>
// 30 nights side by side. Choosing one says what going back to it would cost.
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import DialogTitle from '../frame/DialogTitle.vue'
import BackupByHand from './BackupByHand.vue'
import BackupFiles from './BackupFiles.vue'
import BackupPlace from './BackupPlace.vue'
import BackupRestore from './BackupRestore.vue'
import Box from './Box.vue'
import Command from './Command.vue'
import Fields from './Fields.vue'
import Rules from './Rules.vue'
import StartBackup from './StartBackup.vue'
import { PLACES, copyOf, hasPapers, placeForm, placeRequest, proofOf } from './backups.js'
import { fill } from './flow.js'
import { changedFields, count, drafted } from './pages.js'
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

const moment = seconds => new Date(seconds * 1000).toLocaleString(language, { dateStyle: 'medium', timeStyle: 'short' })
const cleaned = ({ at, files }) => count(t, 'pilot_cleaned', files, { at: moment(at) })

// ---- the files, read apart: they are not needed to draw the nights
const files = ref(null)
const lists = ref({ scheduled: null, hand: null, away: null })
const known = computed(() => night.value && lists.value.scheduled?.find(({ name }) => name === night.value.file.name))
const facts = computed(() => known.value && [
  hasPapers(known.value) ? t.pilot_file_papers : t.pilot_file_base,
  known.value.tp_files_version && 'TeamPass ' + known.value.tp_files_version,
  // The other place is only known once it has been read
  lists.value.away && (lists.value.away.some(({ name }) => name === copyOf(known.value.name)) ? t.pilot_file_both : t.pilot_file_here)
].filter(Boolean).join('. '))
const proof = computed(() => known.value ? proofOf(known.value, t, moment) : null)
const source = ref(null)
const goBack = () => { source.value = { list: 'scheduled', name: night.value.file.name, title: `${day(night.value, true)}, ${hour(night.value.file.at)}`, lost: lost.value, own: false } }
const byHand = ref(false)

const starter = ref(null)
const started = type => props.done(type === 'externalized_run_now' ? t.pilot_copy_queued : t.pilot_backup_queued, null)
const isMoving = computed(() => page.value.pending || page.value.copying || page.value.verifying)
let timer
watch(isMoving, (on, before) => {
  window.clearInterval(timer)
  if (on) timer = window.setInterval(() => flow.refresh(), 8000)
  else if (before) files.value?.refresh()
}, { immediate: true })
onBeforeUnmount(() => window.clearInterval(timer))

// ---- folder of the nightly backups
const choosing = ref(false)
const folder = computed(() => page.value.fields.folder)
const typed = computed(() => changedFields(folder.value, state.fields[VIEW]))
watch(choosing, () => { state.fields[VIEW] = {} })
const saveFolder = async () => {
  const answer = await flow.writeFields(VIEW, typed.value)
  if (!answer) return
  choosing.value = false
  props.done(t.pilot_fields_saved, answer.batch)
  await files.value.refresh()
}

// ---- copies elsewhere
const placing = ref(false)
const wanted = computed(() => drafted(page.value.rules, state.rules[VIEW]))
const trigger = computed(() => wanted.value.offsite.knobs.trigger)
const hidden = computed(() => [trigger.value !== 'own' && 'offtime', trigger.value === 'after' && 'offform'].filter(Boolean))
const isStuck = computed(() => trigger.value === 'after' && !page.value.rules.find(({ id }) => id === 'nightly').on)
const AWAY = { fine: ['i-lucide-check', 'text-success'], tried: ['i-lucide-check', 'text-success'], moving: ['i-lucide-loader-circle', 'text-primary'], never: ['i-lucide-info', 'text-muted'], failed: ['i-lucide-triangle-alert', 'text-warning'], refused: ['i-lucide-triangle-alert', 'text-warning'] }
const news = computed(() => {
  const { state: how, at, size, why } = page.value.away
  const line = fill(t['pilot_away_' + how], { at: moment(at), size: sizeOf(size) })
  return ['failed', 'refused'].includes(how) ? `${line} ${why}` : line
})
const turnAway = async on => {
  if (on) { placing.value = true; return }
  const answer = await flow.read('externalized_get_settings', null, HANDLER)
  if (answer && await flow.askFormer('externalized_save_settings', placeRequest(answer.settings, placeForm(answer.settings), false), {}, HANDLER)) props.done(t.pilot_away_stopped, null)
}
const tryPlace = async () => {
  if (await flow.askFormer('externalized_test_destination', {}, {}, HANDLER)) props.done(t.pilot_place_fine, null)
}

// ---- key of the nightly backups. Shown only when the browser refuses to copy it
const secret = ref('')
const copyKey = async () => {
  secret.value = ''
  const answer = await flow.read('copy_instance_key', {}, HANDLER)
  if (!answer) return
  try {
    await navigator.clipboard.writeText(answer.instanceKey)
    props.done(t.pilot_key_copied, null)
  } catch {
    secret.value = answer.instanceKey
  }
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
  if (state.wish.run) byHand.value = true
  // The folder is typed in a window of its own
  if (folder.value.some(({ id }) => id === state.wish.line)) choosing.value = true
  state.wish = null
}
watch(() => state.wish, wish)
onMounted(wish)
</script>

<template>
  <div class="space-y-5">
    <div v-if="page.failed !== null" id="backup-failed" class="rounded-2xl bg-error/10 p-4 flex gap-3"><UIcon name="i-lucide-triangle-alert" class="size-6 shrink-0 text-error" /><p class="min-w-0 text-highlighted break-words">{{ t.pilot_backup_failed }} {{ page.failed }}</p></div>
    <Box :title="t.pilot_nights" :note="fill(t.pilot_nights_free, { size: page.free, all: page.all })">
      <template #tools>
        <UButton id="backup-scheduled" size="lg" color="neutral" variant="outline" icon="i-lucide-clock" class="whitespace-normal" :loading="page.pending || state.busy === 'scheduled_run_now'" @click="starter.start('scheduled_run_now')">{{ page.pending ? t.pilot_backup_running : t.pilot_backup_scheduled_now }}</UButton>
        <UButton id="backup-now" size="lg" icon="i-lucide-archive" :loading="state.busy === 'onthefly_backup'" @click="byHand = true">{{ t.pilot_backup_now }}</UButton>
      </template>
      <div id="nights" class="grid grid-cols-10 @3xl:grid-cols-[repeat(30,minmax(0,1fr))] gap-1" role="group" :aria-label="t.pilot_nights" @keydown="move">
        <button v-for="(entry, index) in nights" :id="'night-' + index" :key="entry.day" type="button" class="h-20 @3xl:h-32 rounded-md flex flex-col justify-end items-center" :class="[picked === index ? 'bg-(--tint) ring-2 ring-primary' : entry.file && 'hover:bg-elevated', entry.file && 'cursor-pointer']" :disabled="!entry.file" :tabindex="picked === index ? 0 : -1" :aria-pressed="picked === index" :aria-label="entry.file ? `${day(entry, true)}, ${sizeOf(entry.file.size)}` : `${day(entry, true)}, ${t.pilot_night_none}`" :title="day(entry, true)" @click="picked = index"><span class="w-3/5 rounded-t-sm" :class="entry.file ? 'bg-primary' : 'bg-accented'" :style="{ height: entry.file ? `${Math.max(8, entry.file.size / largest * 62)}%` : '3px' }" /><span class="text-xs py-1" :class="picked === index ? 'font-bold text-highlighted' : 'text-muted'">{{ day(entry) }}</span></button>
      </div>
      <div v-if="night" id="night" class="mt-4 rounded-xl bg-(--tint) p-4 flex flex-wrap items-center gap-x-6 gap-y-3" aria-live="polite">
        <div class="flex-1 basis-80 min-w-0"><h3 class="text-xl font-bold text-highlighted first-letter:uppercase">{{ day(night, true) }}, {{ hour(night.file.at) }}</h3><p class="mt-1">{{ sizeOf(night.file.size) }}. {{ lost }}</p><p v-if="facts" id="night-facts" class="text-sm text-muted">{{ facts }}</p><p v-if="proof" id="night-proof" class="mt-1 flex items-start gap-2 text-sm"><UIcon :name="proof.icon" class="size-5 shrink-0" :class="[proof.tone, proof.state === 'pending' && 'animate-spin']" /><span class="min-w-0 break-words text-highlighted">{{ proof.line }}</span></p></div>
        <div class="flex flex-wrap gap-2">
          <UButton v-if="known" id="night-download" size="xl" color="neutral" variant="ghost" icon="i-lucide-download" :to="known.download" external>{{ t.pilot_file_download }}</UButton>
          <UButton v-if="proof && proof.state !== 'pending'" id="night-verify" size="xl" color="neutral" variant="ghost" icon="i-lucide-shield-check" :loading="state.busy === 'scheduled_verify_backup'" @click="files.verify(known)">{{ t.pilot_verify_go }}</UButton>
          <UButton v-if="known" id="night-drop" size="xl" color="neutral" variant="ghost" icon="i-lucide-trash-2" @click="files.remove('scheduled', known)">{{ t.pilot_file_drop }}</UButton>
          <UButton id="go-back" size="xl" color="neutral" variant="outline" icon="i-lucide-history" @click="goBack">{{ t.pilot_go_back }}</UButton>
        </div>
      </div>
      <p v-else id="no-backup" class="mt-4 rounded-xl bg-warning/15 p-4 text-highlighted">{{ t.pilot_nights_none }}</p>
      <p v-if="page.next || page.cleaned" id="next" class="mt-3 flex flex-wrap gap-x-6 gap-y-1"><span v-if="page.next">{{ fill(t.pilot_backup_next, { at: moment(page.next) }) }}</span><span v-if="page.cleaned">{{ cleaned(page.cleaned) }}</span></p>
    </Box>
    <div class="grid grid-cols-1 @4xl:grid-cols-2 gap-5 items-start">
      <div class="space-y-5">
      <Rules :view="VIEW" at="" own :config="config" :state="state" :flow="flow" :done="done">
        <template #more>
          <li id="rule-folder" class="py-3 flex items-start gap-3 -mx-3 px-3">
            <UIcon name="i-lucide-folder" class="size-5 mt-1.5 shrink-0 text-primary" />
            <div class="flex-1 min-w-0"><p class="leading-8 text-highlighted">{{ t.pilot_backup_in }} <button id="folder" type="button" class="knob text-start leading-6 break-all" @click="choosing = true">{{ page.folder || t.pilot_backup_folder_lost }}</button></p><p class="text-sm text-muted">{{ t.pilot_backup_in_help }}</p></div>
          </li>
        </template>
      </Rules>
      <Box :title="t.pilot_kit">
        <p>{{ t.pilot_kit_help }}</p>
        <p id="kit" class="mt-3 flex items-start gap-2 font-medium" :class="page.kit.fine ? 'text-success' : 'text-warning'"><UIcon :name="page.kit.fine ? 'i-lucide-check' : 'i-lucide-triangle-alert'" class="size-5 mt-0.5 shrink-0" />{{ page.kit.line }}</p>
        <UButton id="recovery" class="mt-3" size="xl" icon="i-lucide-briefcase-medical" :color="page.kit.fine ? 'neutral' : 'primary'" :variant="page.kit.fine ? 'outline' : 'solid'" @click="making = true">{{ page.kit.made ? t.pilot_kit_again : t.pilot_kit_make }}</UButton>
        <UButton id="copy-key" class="mt-3 ms-2" size="xl" color="neutral" variant="ghost" icon="i-lucide-key-round" @click="copyKey">{{ t.pilot_key_copy }}</UButton>
        <Command v-if="secret" id="copy-key-again" class="mt-3" :texts="t" :text="secret" />
      </Box>
      </div>
      <Box id="away" :title="t.pilot_away">
        <template #tools>
          <UButton v-if="page.away" id="copy-now" size="lg" color="neutral" variant="outline" icon="i-lucide-cloud-upload" :loading="page.copying || state.busy === 'externalized_run_now'" @click="starter.start('externalized_run_now')">{{ page.copying ? t.pilot_copy_running : t.pilot_copy_now }}</UButton>
          <USwitch id="away-on" size="lg" :model-value="page.away !== null" :disabled="state.busy !== ''" :aria-label="t.pilot_away" @update:model-value="turnAway" />
        </template>
        <div v-if="!page.away" id="no-away" class="rounded-xl bg-warning/15 p-4 space-y-3 text-highlighted"><p>{{ t.pilot_away_none }}</p><UButton id="away-choose" size="xl" icon="i-lucide-cloud-upload" @click="placing = true">{{ t.pilot_away_choose }}</UButton></div>
        <template v-else>
          <div class="flex flex-wrap items-center gap-3">
            <UIcon :name="PLACES[page.away.type]" class="size-6 shrink-0 text-primary" />
            <p class="flex-1 basis-48 min-w-0"><b class="block text-highlighted">{{ t['pilot_place_' + page.away.type] }}</b><span id="away-where" class="block break-all">{{ page.away.where }}</span></p>
            <div class="flex gap-2"><UButton id="away-try" size="lg" color="neutral" variant="ghost" icon="i-lucide-activity" :disabled="state.busy !== ''" :loading="state.busy === 'externalized_test_destination'" @click="tryPlace">{{ t.pilot_try_go }}</UButton><UButton id="away-change" size="lg" color="neutral" variant="outline" icon="i-lucide-pencil" @click="placing = true">{{ t.pilot_place_change }}</UButton></div>
          </div>
          <p id="away-news" class="mt-3 flex items-start gap-2"><UIcon :name="AWAY[page.away.state][0]" class="size-5 mt-0.5 shrink-0" :class="[AWAY[page.away.state][1], page.away.state === 'moving' && 'animate-spin']" /><span class="min-w-0 break-words">{{ news }}</span></p>
          <p v-if="isStuck" id="away-stuck" class="mt-2 flex items-start gap-2"><UIcon name="i-lucide-triangle-alert" class="size-5 mt-0.5 shrink-0 text-warning" />{{ t.pilot_away_stuck }}</p>
          <p v-if="page.away.next || page.away.cleaned" class="mt-2 flex flex-wrap gap-x-6 gap-y-1 text-sm text-muted"><span v-if="page.away.next">{{ fill(t.pilot_copy_next, { at: moment(page.away.next) }) }}</span><span v-if="page.away.cleaned">{{ cleaned(page.away.cleaned) }}</span></p>
          <Rules class="mt-2" :view="VIEW" at="away" own bare :hide="hidden" :config="config" :state="state" :flow="flow" :done="done" />
        </template>
      </Box>
    </div>
    <BackupFiles ref="files" v-model="lists" :texts="t" :state="state" :flow="flow" :done="done" :has-away="page.away !== null" @restore="wanted => source = wanted" />

    <StartBackup ref="starter" :texts="t" :state="state" :flow="flow" @started="started" />
    <BackupByHand v-model:open="byHand" :texts="t" :state="state" :flow="flow" @made="files.refresh('hand')" />
    <BackupRestore v-model="source" :texts="t" :state="state" :flow="flow" />
    <BackupPlace v-model:open="placing" :texts="t" :state="state" :flow="flow" @saved="done(t.pilot_place_saved, null)" />
    <USlideover v-model:open="choosing" :description="t.pilot_backup_folder_what" :ui="{ content: 'max-w-lg' }">
      <template #title><DialogTitle icon="i-lucide-folder">{{ t.pilot_backup_folder_title }}</DialogTitle></template>
      <template #body><Fields v-model="state.fields[VIEW]" :texts="t" :fields="folder" :changed="Object.keys(typed).length > 0" :busy="state.busy === 'pilot_fields'" @save="saveFolder" @cancel="choosing = false" /></template>
    </USlideover>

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
