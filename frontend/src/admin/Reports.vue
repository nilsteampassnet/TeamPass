<script setup>
// A report is a question. Its answer shows before it leaves.
import { computed, onMounted, ref, watch } from 'vue'
import LoadingBones from '../frame/LoadingBones.vue'
import { saveFile } from '../shared/download.js'
import { decodeEntities } from '../shared/text.js'
import Rules from './Rules.vue'
import TurnedOff from './TurnedOff.vue'
import { fill } from './flow.js'
import { count } from './pages.js'
import { REPORTS, ROWS, SPANS, answerOf, cellOf, dayOf, periodOf } from './proof.js'

const props = defineProps({
  config: { type: Object, required: true },
  state: { type: Object, required: true },
  flow: { type: Object, required: true },
  done: { type: Function, required: true }
})
const { state, flow } = props
const t = props.config.texts
const VIEW = 'reports'
const language = document.documentElement.lang || undefined

const ruleOf = id => state.pages[VIEW].rules.find(rule => rule.id === id)
const isOn = computed(() => ruleOf('reports').on)
const current = ref(REPORTS[0].id)
const report = computed(() => REPORTS.find(({ id }) => id === current.value))
const lacks = computed(() => report.value.needs && !ruleOf(report.value.needs).on ? report.value.needs : '')
const span = ref(SPANS[0])
const spans = SPANS.map(value => ({ value, label: fill(t.pilot_span, { n: value }) }))
const answer = ref(null)
const failed = ref(false)

// A slower answer never takes the place of the one asked after it
let asked = 0
const read = async () => {
  answer.value = null
  failed.value = false
  if (!isOn.value || lacks.value) return
  const rank = ++asked
  const found = await flow.read('report_' + current.value, null, 'sources/reports.queries.php', report.value.dated ? periodOf(span.value, new Date()) : {})
  if (rank !== asked) return
  answer.value = found
  failed.value = found === null
}
watch([current, span, isOn, lacks], read)
onMounted(read)

const rows = computed(() => (answer.value?.rows ?? []).slice(0, ROWS))
const cell = (column, row) => decodeEntities(cellOf(t, current.value, column, row, language))
// The rows of a same section stand under its name
const sectionOf = index => rows.value[index].section && rows.value[index].section !== rows.value[index - 1]?.section ? rows.value[index].section : ''
const isNumber = column => ['items', 'percent', 'days_overdue', 'covered_items', 'effective_overdue'].includes(column)
const write = () => saveFile('\ufeff' + answer.value.csv, `teampass-${current.value.replaceAll('_', '-')}-${dayOf(new Date())}.csv`, 'text/csv')
const turnOn = async id => {
  const result = await flow.turnOn(VIEW, id)
  if (result) props.done(t.pilot_turned_on, result.batch)
}
</script>

<template>
  <div class="space-y-5">
    <TurnedOff v-if="!isOn" :texts="t" :text="t.pilot_reports_off" icon="i-lucide-file-chart-column" :busy="state.busy === 'pilot_sentences'" @on="turnOn('reports')" />
    <div v-else class="grid grid-cols-1 @4xl:grid-cols-[21rem_minmax(0,1fr)] gap-5 items-start">
      <ul class="grid grid-cols-1 @lg:grid-cols-2 @4xl:grid-cols-1 gap-1.5">
        <li v-for="entry in REPORTS" :key="entry.id"><button :id="'report-' + entry.id" type="button" class="w-full h-full min-h-14 px-4 py-2 rounded-xl border flex items-center gap-3 text-start font-medium cursor-pointer" :class="current === entry.id ? 'bg-primary border-primary text-inverted' : 'bg-default border-default hover:border-primary text-highlighted'" :aria-pressed="current === entry.id" @click="current = entry.id"><UIcon :name="entry.icon" class="size-6 shrink-0" :class="current !== entry.id && 'text-primary'" />{{ t['pilot_report_' + entry.id] }}</button></li>
      </ul>
      <TurnedOff v-if="lacks" :texts="t" :text="t['pilot_lacks_' + lacks]" :icon="report.icon" :busy="state.busy === 'pilot_sentences'" @on="turnOn(lacks)" />
      <section v-else class="rounded-2xl border border-default bg-default p-5 min-w-0" aria-live="polite">
        <h2 class="text-2xl font-bold text-highlighted">{{ t['pilot_report_' + current] }}</h2>
        <p v-if="answer" id="answer" class="mt-1 text-lg">{{ answerOf(t, current, answer, span) }}</p>
        <div class="my-4 flex flex-wrap items-center gap-3">
          <USelect v-if="report.dated" id="report-span" v-model="span" value-key="value" :items="spans" size="xl" class="w-52" :aria-label="t.pilot_period" />
          <UButton id="report-export" size="xl" icon="i-lucide-download" :disabled="!answer || !answer.rows.length" @click="write">{{ t.pilot_export }}</UButton>
        </div>
        <LoadingBones v-if="!answer && !failed" shape="posture" :label="t.loading" />
        <UButton v-else-if="failed" size="lg" color="neutral" variant="outline" @click="read">{{ t.vault_try_again }}</UButton>
        <p v-else-if="!rows.length" class="py-6 text-muted">{{ t.pilot_report_empty }}</p>
        <div v-else class="overflow-x-auto -mx-5 px-5">
          <table id="report" class="w-full text-start">
            <thead><tr class="border-b-2 border-accented"><th v-for="column in report.columns" :key="column" scope="col" class="py-2 pe-4 text-sm text-muted font-medium" :class="isNumber(column) ? 'text-end' : 'text-start'">{{ t['pilot_col_' + column] }}</th></tr></thead>
            <tbody>
              <template v-for="(row, index) in rows" :key="index">
                <tr v-if="sectionOf(index)"><th :colspan="report.columns.length" scope="rowgroup" class="pt-5 pb-1 text-start font-semibold text-primary">{{ sectionOf(index) }}</th></tr>
                <tr class="border-b border-default"><td v-for="(column, place) in report.columns" :key="column" class="py-2.5 pe-4 break-words" :class="[place === 0 && 'font-medium text-highlighted min-w-32', isNumber(column) && 'text-end tabular-nums']">{{ cell(column, row) }}</td></tr>
              </template>
            </tbody>
          </table>
        </div>
        <p v-if="answer && answer.rows.length > ROWS" class="mt-3 text-sm text-muted">{{ fill(t.pilot_report_part, { n: ROWS, all: count(t, 'pilot_lines', answer.rows.length) }) }}</p>
      </section>
    </div>
    <Rules v-if="isOn" :view="VIEW" :config="config" :state="state" :flow="flow" :done="done" />
  </div>
</template>
