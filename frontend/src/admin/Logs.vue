<script setup>
// The bars filter the list: one day, or a stretch of days.
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import LoadingBones from '../frame/LoadingBones.vue'
import { saveFile } from '../shared/download.js'
import Box from './Box.vue'
import Chips from './Chips.vue'
import Fields from './Fields.vue'
import Former from './Former.vue'
import Rules from './Rules.vue'
import { fill } from './flow.js'
import { changedFields, count, fieldsOf, sentence } from './pages.js'
import { LOGS, daysIn, eventsOf, pickDay } from './proof.js'
import SearchInput from '../frame/SearchInput.vue'

const props = defineProps({
  config: { type: Object, required: true },
  state: { type: Object, required: true },
  flow: { type: Object, required: true },
  done: { type: Function, required: true }
})
const { state, flow } = props
const t = props.config.texts
const VIEW = 'logs'
const STEP = 15
const MOST = 500
const language = document.documentElement.lang || undefined
const nameOf = day => new Date(day + 'T12:00').toLocaleDateString(language, { weekday: 'short', day: 'numeric', month: 'long' })
const when = seconds => new Date(seconds * 1000).toLocaleString(language, { weekday: 'short', day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' })

const log = ref(null)
const failed = ref(false)
const kind = ref('')
const term = ref('')
const span = ref({ from: '', to: '' })
const most = ref(STEP)
const reading = ref(false)

let asked = 0
const read = async () => {
  const rank = ++asked
  reading.value = true
  const answer = await flow.readLog({ ...span.value, kind: kind.value, term: term.value.trim(), most: most.value })
  if (rank !== asked) return
  reading.value = false
  failed.value = answer === null && log.value === null
  if (answer) log.value = answer.log
}
const again = () => { most.value = STEP; read() }
watch([kind, span], again)
let timer
watch(term, () => { window.clearTimeout(timer); timer = window.setTimeout(again, 350) })
onMounted(read)
onBeforeUnmount(() => window.clearTimeout(timer))
const more = () => { most.value = Math.min(MOST, most.value + STEP * 4); read() }

const days = computed(() => (log.value?.days ?? []).map(({ day, counts }) => ({ day, n: eventsOf(counts, kind.value), on: span.value.from === '' || (day >= span.value.from && day <= span.value.to) })))
const top = computed(() => Math.max(1, ...days.value.map(({ n }) => n)))
const chosen = computed(() => daysIn(log.value?.days ?? [], span.value))
const events = id => chosen.value.reduce((sum, { counts }) => sum + eventsOf(counts, id), 0)
const kinds = computed(() => ['', ...Object.keys(LOGS)].map(id => ({ id, name: id === '' ? t.pilot_everything : t['pilot_logs_' + id], count: events(id) })))
const all = computed(() => events(kind.value))
const spanName = computed(() => span.value.from === span.value.to ? nameOf(span.value.from) : fill(t.pilot_logs_from_to, { from: nameOf(span.value.from), to: nameOf(span.value.to) }))
const pick = (event, day) => { span.value = pickDay(span.value, day, event.shiftKey) }
const last = n => { const list = log.value.days; span.value = { from: list.at(-n).day, to: list.at(-1).day } }

const by = ref('people')
const ranks = computed(() => log.value?.ranks[by.value] ?? [])
const words = line => sentence(line.text).map(part => part.knob ? { text: line[part.knob], strong: true } : part)

const writing = ref(false)
const write = async () => {
  writing.value = true
  const answer = await flow.readLog({ ...span.value, kind: kind.value, term: term.value.trim(), most: 1, write: true })
  writing.value = false
  if (!answer) return
  saveFile('\ufeff' + answer.file.csv, `teampass-${span.value.from || log.value.days[0].day}.csv`, 'text/csv')
  props.done(count(t, 'pilot_logs_written', answer.file.n), null, answer.file.n < all.value ? t.pilot_logs_cut : '')
}

const draft = computed({ get: () => state.fields[VIEW], set: value => { state.fields[VIEW] = value } })
const changed = computed(() => changedFields(fieldsOf(state.pages[VIEW]), draft.value))
const save = async () => {
  const answer = await flow.writeFields(VIEW, changed.value)
  if (answer) props.done(t.pilot_fields_saved, answer.batch)
}
</script>

<template>
  <div class="space-y-5">
    <div v-if="failed" class="p-8 text-center"><UButton size="lg" color="neutral" variant="outline" @click="read">{{ t.vault_try_again }}</UButton></div>
    <LoadingBones v-else-if="!log" shape="posture" :label="t.loading" />
    <template v-else>
      <Box :title="t.pilot_logs_days" :note="t.pilot_logs_days_help">
        <template #tools>
          <UButton v-if="span.from" id="all-days" size="lg" color="neutral" variant="outline" trailing-icon="i-lucide-x" @click="span = { from: '', to: '' }">{{ spanName }}</UButton>
          <template v-else>
            <UButton id="last-day" size="lg" color="neutral" variant="outline" @click="last(1)">{{ t.pilot_logs_today }}</UButton>
            <UButton id="last-week" size="lg" color="neutral" variant="outline" @click="last(7)">{{ t.pilot_logs_week }}</UButton>
          </template>
        </template>
        <div id="days" class="flex items-end gap-0.5 @2xl:gap-1 h-36">
          <button v-for="(entry, index) in days" :key="entry.day" type="button" class="flex-1 min-w-0 h-full flex flex-col justify-end group cursor-pointer" :title="`${nameOf(entry.day)} : ${count(t, 'pilot_events', entry.n)}`" :aria-label="`${nameOf(entry.day)} : ${count(t, 'pilot_events', entry.n)}`" :aria-pressed="span.from !== '' && entry.on" @click="pick($event, entry.day)">
            <span class="w-full rounded-t-sm group-hover:opacity-80" :class="entry.on ? 'bg-primary' : 'bg-accented'" :style="{ height: entry.n / top * 84 + '%', minHeight: '3px' }" />
            <span class="text-xs text-muted pt-1 whitespace-nowrap" :class="(days.length - 1 - index) % 7 && 'invisible'">{{ Number(entry.day.slice(8)) }}</span>
          </button>
        </div>
      </Box>
      <div class="flex flex-wrap items-center gap-3">
        <Chips v-model="kind" :items="kinds" :label="t.pilot_logs_kind" prefix="kind" />
        <SearchInput id="page-search" v-model="term" size="xl" :placeholder="t.pilot_logs_find" :clear-label="t.vault_clear_search" :aria-label="t.pilot_logs_find" :loading="reading" class="flex-1 min-w-64" maxlength="100" />
      </div>
      <div class="grid grid-cols-1 @4xl:grid-cols-[minmax(0,1.7fr)_minmax(0,1fr)] gap-5 items-start">
        <section class="rounded-2xl border border-default bg-default overflow-clip" :class="reading && 'opacity-70'" :aria-label="t.pilot_topic_logs">
          <ul id="lines" class="divide-y divide-default">
            <li v-for="line in log.lines" :key="line.id" class="px-4 py-2.5 flex items-start gap-3">
              <UIcon :name="LOGS[line.kind]" class="size-5 mt-0.5 shrink-0" :class="line.kind === 'refused' ? 'text-error' : 'text-primary'" />
              <span class="flex-1 min-w-0 break-words"><template v-for="(part, index) in words(line)" :key="index"><b v-if="part.strong" class="text-highlighted font-semibold">{{ part.text }}</b><template v-else>{{ part.text }}</template></template><span v-if="line.more" class="block text-sm text-muted">{{ line.more }}</span></span>
              <span class="text-sm text-muted text-end shrink-0 max-w-28 tabular-nums">{{ when(line.at) }}</span>
            </li>
            <li v-if="!log.lines.length" class="p-8 text-center text-muted">{{ t.pilot_logs_none }}</li>
          </ul>
          <div class="border-t border-default px-4 py-2.5 flex flex-wrap items-center gap-3">
            <span class="flex-1 min-w-36 text-muted">{{ fill(t.pilot_logs_shown, { n: log.lines.length, all: count(t, 'pilot_lines', all) }) }}</span>
            <UButton v-if="all > log.lines.length && most < MOST" id="more-lines" size="lg" color="neutral" variant="ghost" icon="i-lucide-chevron-down" :disabled="reading" @click="more">{{ t.pilot_logs_more }}</UButton>
            <UButton id="write-log" size="lg" color="neutral" variant="outline" icon="i-lucide-download" :loading="writing" :disabled="!all" @click="write">{{ t.pilot_export }}</UButton>
          </div>
        </section>
        <Box :title="t.pilot_logs_who">
          <Chips v-model="by" :items="[{ id: 'people', name: t.pilot_logs_people }, { id: 'roles', name: t.pilot_roles }]" :label="t.pilot_logs_who" prefix="by" />
          <p v-if="!ranks.length" class="mt-4 text-muted">{{ kind === 'refused' ? t.pilot_logs_who_refused : t.pilot_logs_none }}</p>
          <ul id="ranks" class="mt-4 space-y-3"><li v-for="rank in ranks" :key="rank.name"><span class="flex justify-between gap-3"><span class="text-highlighted break-words min-w-0">{{ rank.name }}</span><b class="tabular-nums">{{ rank.n.toLocaleString(language) }}</b></span><span class="block h-2 mt-1 rounded-full bg-elevated"><span class="block h-full rounded-full bg-primary" :style="{ width: rank.n / ranks[0].n * 100 + '%' }" /></span></li></ul>
          <p v-if="by === 'roles' && ranks.length" class="mt-4 text-sm text-muted">{{ t.pilot_logs_roles_help }}</p>
        </Box>
      </div>
    </template>
    <Rules :view="VIEW" :config="config" :state="state" :flow="flow" :done="done" />
    <Box :title="t.pilot_syslog_fields" :note="t.pilot_syslog_fields_help">
      <Fields v-model="draft" :texts="t" :fields="state.pages[VIEW].fields.syslog" :changed="Object.keys(changed).length > 0" :busy="state.busy === 'pilot_fields'" @save="save" @cancel="draft = {}" />
    </Box>
    <Former page="utilities.logs" :name="t.pilot_former_logs">{{ t.pilot_former_logs_help }}</Former>
  </div>
</template>
