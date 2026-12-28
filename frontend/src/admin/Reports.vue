<script setup>
// A report is a question. Its answer shows before it leaves, and can be narrowed. The questions nobody thought of are
// written here too, and kept.
import { computed, onMounted, ref, watch } from 'vue'
import LoadingBones from '../frame/LoadingBones.vue'
import SearchInput from '../frame/SearchInput.vue'
import { saveFile } from '../shared/download.js'
import { decodeEntities } from '../shared/text.js'
import Box from './Box.vue'
import Facets from './Facets.vue'
import OwnSearch from './OwnSearch.vue'
import PinnedList from './PinnedList.vue'
import Ranks from './Ranks.vue'
import Rows from './Rows.vue'
import Rules from './Rules.vue'
import Senders from './Senders.vue'
import Timeline from './Timeline.vue'
import TurnedOff from './TurnedOff.vue'
import { fill } from './flow.js'
import { count } from './pages.js'
import { REPORTS, ROWS, answerOf, cellOf, csvOf, dayOf, facetsOf, isNumber, narrow, solidityOf, sorted } from './proof.js'
import { SUBJECTS } from './search.js'
import { NONE, barsOf, countIn, foldsOf, isIn, periodOf, tell } from './timeline.js'

const props = defineProps({
  config: { type: Object, required: true },
  state: { type: Object, required: true },
  flow: { type: Object, required: true },
  done: { type: Function, required: true }
})
const { state, flow } = props
const t = props.config.texts
const VIEW = 'reports'
const NEW = 'new'
const language = document.documentElement.lang || undefined

const page = computed(() => state.pages[VIEW])
const ruleOf = id => page.value.rules.find(rule => rule.id === id)
const isOn = computed(() => ruleOf('reports').on)
// Id of a report, of a search kept, or NEW
const current = ref(REPORTS[0].id)
const report = computed(() => REPORTS.find(({ id }) => id === current.value))
const kept = computed(() => page.value.searches.find(({ id }) => id === current.value) ?? null)
// Writes a new search from the start
const turn = ref(0)
const open = id => { current.value = id; if (id === NEW) turn.value++ }
const wish = () => {
  if (state.wish?.report) open(state.wish.report)
  state.wish = null
}
watch(() => state.wish, now => { if (now) wish() })
onMounted(wish)
const lacks = computed(() => report.value?.needs && !ruleOf(report.value.needs).on ? report.value.needs : '')

const answer = ref(null)
const failed = ref(false)
const period = ref(periodOf('30', page.value.today, page.value.oldest))
const span = ref(NONE)
const term = ref('')
const chosen = ref({})
const sort = ref({ by: '', down: false })
const most = ref(ROWS)

// A slower answer never takes the place of the one asked after it
let asked = 0
const read = async () => {
  const rank = ++asked
  answer.value = null
  failed.value = false
  if (!report.value || !isOn.value || lacks.value) return
  const found = await flow.read('report_' + current.value, null, 'sources/reports.queries.php', report.value.dated ? { start_date: period.value.from, end_date: period.value.to } : {})
  if (rank !== asked) return
  answer.value = found
  failed.value = found === null
}
watch(current, () => {
  term.value = ''
  chosen.value = {}
  sort.value = { by: '', down: false }
  span.value = NONE
  period.value = report.value?.dated ? periodOf('30', page.value.today, page.value.oldest) : periodOf('all', page.value.today, page.value.today)
})
// Another period only asks the server for a dated report: the rows of the others are all there
watch([current, isOn, lacks, period], (now, before) => { if (report.value?.dated || now.slice(0, 3).some((value, at) => value !== before[at])) read() })
onMounted(read)

const cell = (column, row) => decodeEntities(cellOf(t, current.value, column, row, language))
const rows = computed(() => answer.value?.rows ?? [])
const when = computed(() => report.value?.when)
const oldest = computed(() => report.value?.dated || !when.value ? page.value.oldest : rows.value.map(row => row[when.value].slice(0, 10)).filter(Boolean).sort()[0] ?? page.value.today)
watch(oldest, day => { if (!report.value?.dated && period.value.id === 'all') period.value = periodOf('all', page.value.today, day) })
const inPeriod = computed(() => !when.value || report.value.dated || period.value.id === 'all' ? rows.value : rows.value.filter(row => isIn(row[when.value], period.value)))
const facets = computed(() => facetsOf(report.value.facets ?? [], rows.value, cell).map(({ id, values }) => ({ id, name: t['pilot_col_' + id], items: values.map(value => ({ value, label: value })) })))
// Nothing to narrow while a search of one's own is open
const narrowed = computed(() => !report.value ? [] : narrow(inPeriod.value, report.value.columns, term.value, chosen.value, cell))
const hasStrip = computed(() => Boolean(report.value?.dated || (when.value && rows.value.length)))
const counts = computed(() => when.value ? countIn(barsOf(period.value), narrowed.value.map(row => row[when.value])) : null)
const list = computed(() => sorted(when.value ? narrowed.value.filter(row => isIn(row[when.value], span.value)) : narrowed.value, sort.value, cell))
watch(list, () => { most.value = ROWS })
const isWhole = computed(() => list.value.length === rows.value.length && sort.value.by === '')
const solidity = computed(() => answer.value?.solidity ? solidityOf(t, answer.value.solidity, language) : [])
const columns = computed(() => report.value.columns.map(id => ({ id, name: t['pilot_col_' + id], isNumber: isNumber(id), isDate: ['date', 'flagged_at', 'due_at'].includes(id) })))
const told = computed(() => {
  const { from, to } = span.value.from ? span.value : period.value
  const read = day => tell(t, { from: day, to: day }, language)
  return { from: read(from), to: read(to) }
})

// Everything is the file of the server, with the columns the page does not show
const write = () => saveFile('\ufeff' + (isWhole.value ? answer.value.csv : csvOf([columns.value.map(({ name }) => name), ...list.value.map(row => report.value.columns.map(column => cell(column, row)))])), `teampass-${current.value.replaceAll('_', '-')}-${dayOf(new Date())}.csv`, 'text/csv')
const turnOn = async id => {
  const result = await flow.turnOn(VIEW, id)
  if (result) props.done(t.pilot_turned_on, result.batch)
}
const look = id => current.value === id ? 'bg-primary border-primary text-inverted' : 'bg-default border-default hover:border-primary text-highlighted'
</script>

<template>
  <div class="space-y-5">
    <TurnedOff v-if="!isOn" :texts="t" :text="t.pilot_reports_off" icon="i-lucide-file-chart-column" :busy="state.busy === 'pilot_sentences'" @on="turnOn('reports')" />
    <div v-else class="grid grid-cols-1 @4xl:grid-cols-[19rem_minmax(0,1fr)] gap-5 items-start">
      <div class="space-y-5">
        <section>
          <h2 class="mb-2 font-semibold text-highlighted">{{ t.pilot_searches }}</h2>
          <ul id="searches" class="grid grid-cols-1 @lg:grid-cols-2 @4xl:grid-cols-1 gap-1.5">
            <li v-for="entry in page.searches" :key="entry.id"><button :id="'search-' + entry.id" type="button" class="w-full h-full min-h-14 px-4 py-2 rounded-xl border flex items-center gap-3 text-start font-medium cursor-pointer" :class="look(entry.id)" :aria-pressed="current === entry.id" @click="open(entry.id)"><UIcon :name="SUBJECTS[entry.subject]" class="size-6 shrink-0" :class="current !== entry.id && 'text-primary'" /><span class="min-w-0 break-words">{{ entry.name }}</span></button></li>
            <li><button id="new-search" type="button" class="w-full h-full min-h-14 px-4 py-2 rounded-xl border border-dashed flex items-center gap-3 text-start font-medium cursor-pointer" :class="current === NEW ? 'bg-primary border-primary text-inverted' : 'border-accented hover:border-primary text-highlighted'" :aria-pressed="current === NEW" @click="open(NEW)"><UIcon name="i-lucide-search-plus" class="size-6 shrink-0" :class="current !== NEW && 'text-primary'" />{{ t.pilot_search_new }}</button></li>
          </ul>
        </section>
        <section>
          <h2 class="mb-2 font-semibold text-highlighted">{{ t.pilot_questions }}</h2>
          <ul class="grid grid-cols-1 @lg:grid-cols-2 @4xl:grid-cols-1 gap-1.5">
            <li v-for="entry in REPORTS" :key="entry.id"><button :id="'report-' + entry.id" type="button" class="w-full h-full min-h-14 px-4 py-2 rounded-xl border flex items-center gap-3 text-start font-medium cursor-pointer" :class="look(entry.id)" :aria-pressed="current === entry.id" @click="open(entry.id)"><UIcon :name="entry.icon" class="size-6 shrink-0" :class="current !== entry.id && 'text-primary'" />{{ t['pilot_report_' + entry.id] }}</button></li>
          </ul>
        </section>
      </div>
      <OwnSearch v-if="!report" :key="current === NEW ? NEW + turn : current" :config="config" :state="state" :flow="flow" :done="done" :kept="kept" @kept="id => { current = id ?? NEW }" @gone="current = REPORTS[0].id" />
      <TurnedOff v-else-if="lacks" :texts="t" :text="t['pilot_lacks_' + lacks]" :icon="report.icon" :busy="state.busy === 'pilot_sentences'" @on="turnOn(lacks)" />
      <div v-else class="space-y-5 min-w-0">
        <PinnedList :folds="hasStrip ? foldsOf(counts !== null, span.from !== '') : 0" :asked="[current, term, period, span, chosen, sort]" :bar-class="hasStrip || (rows.length && !report.fixed) ? 'bg-muted pb-4 space-y-4' : ''">
          <template #bar>
            <Timeline v-if="hasStrip" v-model:period="period" v-model:span="span" :texts="t" :title="t.pilot_period" :today="page.today" :oldest="oldest" :counts="counts" :say="n => count(t, 'pilot_lines', n, { n: n.toLocaleString(language) })" :busy="!answer" />
            <div v-if="rows.length && !report.fixed" class="flex flex-wrap items-center gap-2">
              <SearchInput id="page-search" v-model="term" size="xl" :placeholder="t.pilot_report_find" :clear-label="t.vault_clear_search" :aria-label="t.pilot_report_find" class="flex-1 min-w-56" />
              <Facets v-model="chosen" :texts="t" :facets="facets" />
            </div>
          </template>
          <section class="rounded-2xl border border-default bg-default p-5 min-w-0">
            <div class="flex flex-wrap items-start gap-3">
              <div class="flex-1 basis-72" aria-live="polite">
                <h2 class="text-2xl font-bold text-highlighted">{{ t['pilot_report_' + current] }}</h2>
                <p v-if="answer" id="answer" class="mt-1 text-lg">{{ answerOf(t, current, { ...answer, rows: list }, told) }}</p>
              </div>
              <UButton id="report-export" size="xl" icon="i-lucide-download" :disabled="!list.length" @click="write">{{ t.pilot_export }}</UButton>
            </div>
            <div class="mt-4">
              <LoadingBones v-if="!answer && !failed" shape="posture" :label="t.loading" />
              <UButton v-else-if="failed" size="lg" color="neutral" variant="outline" @click="read">{{ t.vault_try_again }}</UButton>
              <p v-else-if="!list.length" class="py-6 text-muted">{{ t.pilot_report_empty }}</p>
              <Rows v-else v-model:sort="sort" :columns="columns" :rows="list.slice(0, most)" :cell="cell" :fixed="report.fixed" />
              <UButton v-if="list.length > most" id="more-rows" class="mt-3" size="lg" color="neutral" variant="ghost" icon="i-lucide-chevron-down" @click="most += ROWS * 4">{{ fill(t.pilot_see_all, { n: (list.length - most).toLocaleString(language) }) }}</UButton>
            </div>
          </section>
        </PinnedList>
        <div v-if="solidity.length" class="grid grid-cols-1 @3xl:grid-cols-2 gap-5 items-start">
          <Box v-for="part in solidity" :key="part.id" :title="part.title"><Ranks :texts="t" :lines="part.lines" :prefix="'solid-' + part.id" /><p v-if="part.note" class="mt-3 text-sm text-muted">{{ part.note }}</p></Box>
        </div>
        <Senders v-if="current === 'secure_send' && answer" :key="period.from + period.to" :texts="t" :flow="flow" :period="period" />
      </div>
    </div>
    <Rules v-if="isOn" :view="VIEW" :config="config" :state="state" :flow="flow" :done="done" />
  </div>
</template>
