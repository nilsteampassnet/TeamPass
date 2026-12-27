<script setup>
// Each finding sits beside its repair.
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import DialogTitle from '../frame/DialogTitle.vue'
import Box from './Box.vue'
import Command from './Command.vue'
import Former from './Former.vue'
import Rules from './Rules.vue'
import { STATES, fill } from './flow.js'
import { count } from './pages.js'

const props = defineProps({
  config: { type: Object, required: true },
  state: { type: Object, required: true },
  flow: { type: Object, required: true },
  done: { type: Function, required: true }
})
const { state, flow } = props
const t = props.config.texts
const VIEW = 'health'
const HANDLER = 'sources/utilities.queries.php'
const GROUPS = ['vault', 'teampass', 'server']
const language = document.documentElement.lang || undefined

const page = computed(() => state.pages[VIEW])
const broken = computed(() => page.value.checks.filter(check => check.state !== 'good'))
const worst = computed(() => broken.value.some(check => check.state === 'act') ? 'act' : broken.value.length ? 'watch' : 'good')
const isScanning = computed(() => page.value.checks.some(({ fix }) => fix === 'wait'))

// ---- the files are checked by a background task: the page looks again while it runs
let timer
watch(isScanning, on => {
  window.clearInterval(timer)
  if (on) timer = window.setInterval(() => flow.refresh(), 6000)
}, { immediate: true })
onBeforeUnmount(() => window.clearInterval(timer))

const scanFiles = () => flow.askFormer('health_start_file_integrity_scan', null, {}, HANDLER)
const readItems = () => flow.askFormer('health_scan_corrupted_items', null, {}, HANDLER)
const checkAll = async () => { if (await scanFiles()) await readItems() }

// ---- what is found, and the commands that repair it
const shown = ref('')
const found = ref({ list: [], commands: '' })
const isShown = computed({ get: () => shown.value !== '', set: value => { if (!value) shown.value = '' } })
const REASONS = ['empty_key', 'decrypt_failed', 'binary_bytes', 'len_mismatch']
const open = async kind => {
  if (kind === 'items') {
    const answer = await flow.askFormer('health_get_corrupted_items_list', null, {}, HANDLER)
    if (!answer) return
    found.value = { commands: '', list: answer.items.map(({ id, label, reason }) => ({ name: label || '#' + id, line: REASONS.includes(reason) ? t['health_corrupted_reason_' + reason] : reason })) }
  } else {
    const answer = await flow.askFormer('health_get_file_integrity_issues', { category: kind === 'rights' ? 'permissions' : 'all', offset: 0, limit: 200 }, {}, HANDLER)
    if (!answer) return
    const list = answer.page.items.filter(({ category }) => kind === 'rights' || ['modified', 'missing', 'unknown'].includes(category))
    found.value = {
      commands: (kind === 'rights' ? answer.permissions_plan : answer.cleanup_plan).join('\n'),
      list: list.map(({ path, category, reason }) => ({ name: path, line: t['health_file_permissions_reason_' + reason] ?? t['health_file_integrity_' + category] ?? '' }))
    }
  }
  shown.value = kind
}
const FIXES = {
  read: readItems, scan: scanFiles, files: () => open('files'), rights: () => open('rights'), items: () => open('items'), tasks: () => flow.go('tasks'), tools: () => window.location.assign('index.php?page=tools'),
  crontab: () => flow.askFormer('handle_crontab_job', null, {}, HANDLER)
}

// ---- people
const since = seconds => new Date(seconds * 1000).toLocaleString(language, { dateStyle: 'short', timeStyle: 'short' })
const leave = async person => {
  if (await flow.disconnect(person.id)) props.done(fill(t.pilot_left, { who: person.name }), null)
}
const free = async item => {
  if (await flow.freeItem(item.id)) props.done(fill(t.pilot_held_done, { name: item.name }), null)
}
const reopen = async () => {
  state.rules[VIEW].pause = { on: false, knobs: {} }
  const answer = await flow.applyRules(VIEW)
  if (answer) props.done(t.pilot_open_again, answer.batch)
}
</script>

<template>
  <div class="space-y-5">
    <div v-if="page.pause !== null" id="paused" class="rounded-2xl bg-warning/15 p-4 flex flex-wrap items-center gap-3">
      <UIcon name="i-lucide-construction" class="size-6 text-warning" /><b class="flex-1 basis-60 text-highlighted">{{ page.pause ? t.pilot_paused : t.pilot_paused_held }}</b>
      <UButton v-if="page.pause" id="reopen" size="lg" :disabled="state.busy !== ''" @click="reopen">{{ t.pilot_reopen }}</UButton>
    </div>
    <section id="findings" class="rounded-2xl p-5" :class="{ good: 'bg-success/12', watch: 'bg-warning/12', act: 'bg-error/10' }[worst]">
      <div class="flex flex-wrap items-center gap-3">
        <h2 class="flex-1 basis-60 text-2xl font-bold text-highlighted" aria-live="polite">{{ isScanning ? t.pilot_checking : broken.length ? count(t, 'pilot_health_bad', broken.length) : t.pilot_health_good }}</h2>
        <UButton id="check-all" size="lg" color="neutral" variant="outline" icon="i-lucide-refresh-cw" :loading="isScanning || state.busy.startsWith('health_')" @click="checkAll">{{ t.pilot_check_all }}</UButton>
      </div>
      <ul v-if="broken.length" class="mt-4 grid @3xl:grid-cols-2 gap-3">
        <li v-for="check in broken" :key="check.id" class="rounded-xl bg-default p-4">
          <p class="flex items-center gap-2 font-semibold text-highlighted"><UIcon :name="STATES[check.state].icon" class="size-5" :class="STATES[check.state].text" />{{ check.name }}</p>
          <p class="mt-1">{{ check.line }}</p>
          <p class="text-sm text-muted">{{ check.told }}</p>
          <UButton v-if="FIXES[check.fix]" :id="'fix-' + check.id" class="mt-3" size="xl" icon="i-lucide-wrench" :disabled="state.busy !== ''" @click="FIXES[check.fix]()">{{ t['pilot_fix_' + check.fix] }}</UButton>
        </li>
      </ul>
    </section>
    <div id="checks" class="grid grid-cols-1 @3xl:grid-cols-3 gap-5">
      <Box v-for="group in GROUPS" :key="group" :title="t['pilot_group_' + group]">
        <ul class="divide-y divide-default"><li v-for="check in page.checks.filter(entry => entry.group === group)" :key="check.id" class="py-2.5 flex items-start gap-3"><UIcon :name="check.fix === 'wait' ? 'i-lucide-loader-circle' : STATES[check.state].icon" class="size-5 mt-0.5 shrink-0" :class="[STATES[check.state].text, check.fix === 'wait' && 'animate-spin']" /><span class="min-w-0"><span class="block font-medium text-highlighted">{{ check.name }}</span><span class="block text-sm text-muted break-words">{{ check.line }}</span></span></li></ul>
      </Box>
    </div>
    <Box :title="t.pilot_here" :note="count(t, 'pilot_here_n', page.here.length)">
      <ul id="here" class="divide-y divide-default">
        <li v-for="person in page.here" :key="person.id" class="py-2 min-h-13 flex flex-wrap items-center gap-x-4 gap-y-1">
          <b class="w-44 text-highlighted">{{ person.name }}</b><span class="flex-1 basis-60">{{ fill(t.pilot_here_since, { at: since(person.since) }) }}<template v-if="person.api">, {{ t.pilot_others_api }}</template><template v-if="person.writing">{{ t.pilot_here_writing }}</template></span>
          <span v-if="person.me" class="text-muted">{{ t.pilot_here_you }}</span>
          <UButton v-else :id="'leave-' + person.id" size="lg" color="neutral" variant="outline" :disabled="state.busy !== ''" @click="leave(person)">{{ person.writing ? t.pilot_free_and_leave : t.pilot_disconnect }}</UButton>
        </li>
      </ul>
    </Box>
    <Box :title="t.pilot_held" :note="page.held.length ? count(t, 'pilot_held_n', page.held.length) : ''">
      <p v-if="!page.held.length" id="held-none">{{ t.pilot_held_none }}</p>
      <template v-else>
        <p class="text-muted">{{ t.pilot_held_help }}</p>
        <ul id="held" class="divide-y divide-default">
          <li v-for="item in page.held" :key="item.id + '-' + item.user" class="py-2 min-h-13 flex flex-wrap items-center gap-x-4 gap-y-1">
            <b class="flex-1 basis-60 min-w-0 text-highlighted break-words">{{ item.name }}</b><span class="flex-1 basis-60">{{ fill(t.pilot_held_by, { who: item.who, time: item.seen }) }}</span>
            <UButton :id="'free-' + item.id + '-' + item.user" size="lg" color="neutral" variant="outline" icon="i-lucide-lock-open" :disabled="state.busy !== ''" @click="free(item)">{{ t.pilot_held_free }}</UButton>
          </li>
        </ul>
      </template>
    </Box>
    <Rules :view="VIEW" :config="config" :state="state" :flow="flow" :done="done" />
    <Former page="tools" :name="t.pilot_former_tools">{{ t.pilot_former_health }}</Former>

    <USlideover v-model:open="isShown" :description="shown ? t['pilot_found_' + shown] : ''" :ui="{ content: 'max-w-xl' }">
      <template #title><DialogTitle :icon="shown === 'items' ? 'i-lucide-key-round' : 'i-lucide-file-warning'">{{ shown ? t['pilot_fix_' + shown] : '' }}</DialogTitle></template>
      <template #body>
        <div class="space-y-5">
          <Command v-if="found.commands" id="copy-commands" :texts="t" :text="found.commands" />
          <p v-else-if="shown !== 'items'">{{ t.pilot_no_command }}</p>
          <ul id="found" class="divide-y divide-default"><li v-for="(entry, index) in found.list" :key="index" class="py-2"><span class="block text-highlighted break-all">{{ entry.name }}</span><span class="text-sm text-muted">{{ entry.line }}</span></li></ul>
        </div>
      </template>
    </USlideover>
  </div>
</template>
