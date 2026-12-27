<script setup>
// What the vault is used for: a sentence, four numbers, and the strip that says when. The people are named on demand only,
// the personal items never.
import { computed, onMounted, ref, watch } from 'vue'
import LoadingBones from '../frame/LoadingBones.vue'
import { saveFile } from '../shared/download.js'
import Box from './Box.vue'
import Former from './Former.vue'
import Ranks from './Ranks.vue'
import Timeline from './Timeline.vue'
import TurnedOff from './TurnedOff.vue'
import { fill } from './flow.js'
import { count } from './pages.js'
import { csvOf } from './proof.js'
import { NONE, barsOf, lengthOf, periodOf } from './timeline.js'
import { KINDS, MANY, beforeOf, changeOf, linesOf, shareOf, totalOf } from './usage.js'

const props = defineProps({
  config: { type: Object, required: true },
  state: { type: Object, required: true },
  flow: { type: Object, required: true },
  done: { type: Function, required: true }
})
const { state, flow } = props
const t = props.config.texts
const VIEW = 'usage'
const language = document.documentElement.lang || undefined
const read = n => n.toLocaleString(language)
const page = computed(() => state.pages[VIEW])

const kind = ref(KINDS[0].id)
const by = ref('roles')
const api = ref(true)
const personal = ref(false)
const period = ref(periodOf('30', page.value.today, page.value.oldest))
const span = ref(NONE)

const usage = ref(null)
const failed = ref(false)
const reading = ref(false)
// A slower answer never takes the place of the one asked after it
let asked = 0
const ask = async () => {
  const rank = ++asked
  const drawn = barsOf(period.value)
  const before = beforeOf(period.value, page.value.today, page.value.oldest)
  const { from, to } = span.value.from ? span.value : period.value
  const question = { from, to, bars: drawn.map(bar => bar.from), until: period.value.to, before, kind: kind.value, by: by.value, api: api.value, personal: personal.value }
  reading.value = true
  const answer = await flow.readUsage(question)
  if (rank !== asked) return
  reading.value = false
  failed.value = answer === null && usage.value === null
  // What is drawn stays with its question, until the next answer
  if (answer) usage.value = { ...answer, drawn, compared: before !== '', length: lengthOf(period.value), kind: question.kind, by: question.by, withApi: question.api }
}
watch([kind, by, api, personal, period, span], ask)
onMounted(ask)

const opened = computed(() => totalOf(usage.value.bars, 'open'))
const answer = computed(() => {
  const days = count(t, 'pilot_answer_days', usage.value.length)
  if (!opened.value) return fill(t.pilot_usage_answer_none, { days })
  return count(t, 'pilot_usage_answer', usage.value.people, { days, all: usage.value.all, times: read(opened.value) }) +
    (usage.value.withApi ? fill(t.pilot_usage_with_api, { n: shareOf(usage.value.api, opened.value) }) : t.pilot_usage_without_api)
})
const move = id => {
  const [now, before] = [totalOf(usage.value.bars, id), usage.value.before[id]]
  const change = usage.value.compared ? changeOf(now, before) : null
  if (change === null) return t.pilot_usage_no_before
  if (now >= before * MANY) return fill(t.pilot_usage_times, { n: read(Math.round(now / before)) })
  return change === 0 ? t.pilot_usage_same : fill(change > 0 ? t.pilot_usage_more : t.pilot_usage_less, { n: read(Math.abs(change)) })
}
// The strip changes its bars at once, before their numbers come
const counts = computed(() => usage.value.drawn.length === barsOf(period.value).length ? usage.value.bars.map(bar => ({ n: bar[usage.value.kind] })) : [])
const who = computed(() => usage.value.who.map(line => ({ ...line, more: line.people === null ? line.more : count(t, 'pilot_people', line.people) })))
const items = computed(() => usage.value.items.map(line => ({ ...line, open: line.id > 0 })))

const openWho = ({ id }) => usage.value.by === 'people' ? flow.go('accounts', { person: id }) : flow.go('rights', { role: id })
const openItem = ({ name }) => flow.go('logs', { log: { period: period.value, span: span.value, kind: 'seen', term: name.slice(0, 100) } })

const turnOn = async () => {
  const result = await flow.turnOn('logs', 'log')
  if (!result) return
  props.done(t.pilot_turned_on, result.batch)
  flow.refresh()
}
const write = () => {
  const names = { kinds: Object.fromEntries(KINDS.map(({ id }) => [id, t['pilot_usage_' + id]])), period: t.pilot_period, who: usage.value.by === 'people' ? t.pilot_logs_people : t.pilot_roles, items: t.pilot_usage_items }
  const lines = linesOf({ ...usage.value, who: who.value }, usage.value.drawn, span.value, usage.value.kind, names)
  saveFile('\ufeff' + csvOf([[t.pilot_usage_part, t.pilot_from + ' / ' + t.pilot_col_name, t.pilot_to + ' / ' + t.pilot_usage_detail, t.pilot_usage_counted, t.pilot_usage_number], ...lines]), `teampass-usage-${(span.value.from || period.value.from).slice(0, 10)}.csv`, 'text/csv')
}
</script>

<template>
  <div class="space-y-5">
    <TurnedOff v-if="!page.counted" :texts="t" :text="t.pilot_usage_unlogged" icon="i-lucide-eye-off" :busy="state.busy === 'pilot_sentences'" @on="turnOn" />
    <div v-if="failed" class="p-8 text-center"><UButton size="lg" color="neutral" variant="outline" @click="ask">{{ t.vault_try_again }}</UButton></div>
    <LoadingBones v-else-if="!usage" shape="posture" :label="t.loading" />
    <template v-else>
      <div class="flex flex-wrap items-start gap-3">
        <h2 id="usage-answer" class="flex-1 basis-72 text-2xl font-bold text-highlighted text-pretty" aria-live="polite">{{ answer }}</h2>
        <UButton id="usage-export" size="lg" color="neutral" variant="outline" icon="i-lucide-download" :disabled="reading" @click="write">{{ t.pilot_export }}</UButton>
      </div>
      <div id="usage-kinds" class="grid grid-cols-2 @4xl:grid-cols-4 gap-3" role="group" :aria-label="t.pilot_usage_counted">
        <button v-for="entry in KINDS" :id="'usage-' + entry.id" :key="entry.id" type="button" class="rounded-2xl border-2 p-4 text-start cursor-pointer min-w-0" :class="kind === entry.id ? 'border-primary bg-(--tint)' : 'border-default bg-default hover:border-primary'" :aria-pressed="kind === entry.id" @click="kind = entry.id">
          <span class="flex items-center gap-2 font-medium text-highlighted"><UIcon :name="entry.icon" class="size-5 shrink-0 text-primary" />{{ t['pilot_usage_' + entry.id] }}</span>
          <b class="block mt-1 text-4xl font-bold text-highlighted tabular-nums">{{ read(totalOf(usage.bars, entry.id)) }}</b>
          <span class="block mt-1 text-sm">{{ move(entry.id) }}</span>
        </button>
      </div>
      <Timeline v-model:period="period" v-model:span="span" :texts="t" :title="t.pilot_topic_usage" :today="page.today" :oldest="page.oldest" :counts="counts" :say="n => count(t, 'pilot_usage_n_' + usage.kind, n, { n: read(n) })" :busy="reading">
        <span class="flex-1" />
        <div class="flex flex-wrap items-center gap-x-6 gap-y-2">
          <USwitch id="usage-api" v-model="api" size="lg" :label="t.pilot_usage_api" />
          <USwitch id="usage-personal" v-model="personal" size="lg" :label="t.pilot_usage_personals" />
        </div>
      </Timeline>
      <div class="grid grid-cols-1 @3xl:grid-cols-2 gap-5 items-start" :class="reading && 'opacity-70'">
        <Box :title="t[`pilot_usage_${usage.by}_${usage.kind}`]">
          <template #tools><UButton id="usage-by" size="lg" color="neutral" variant="outline" :icon="by === 'people' ? 'i-lucide-id-card' : 'i-lucide-users'" @click="by = by === 'people' ? 'roles' : 'people'">{{ by === 'people' ? t.pilot_usage_see_roles : t.pilot_usage_see_people }}</UButton></template>
          <Ranks :texts="t" :lines="who" :goes="usage.by === 'people' ? t.pilot_usage_open_person : t.pilot_usage_open_role" prefix="usage-who" @open="openWho" />
          <p v-if="usage.by === 'roles' && who.length" class="mt-3 text-sm text-muted">{{ t.pilot_logs_roles_help }}</p>
        </Box>
        <Box v-if="usage.kind !== 'make'" :title="t['pilot_usage_items_' + usage.kind]">
          <Ranks :texts="t" :lines="items" :goes="t.pilot_usage_open_item" prefix="usage-items" @open="openItem" />
          <p v-if="items.some(({ id }) => id === 0)" class="mt-3 text-sm text-muted">{{ t.pilot_usage_personal_help }}</p>
        </Box>
      </div>
    </template>
    <Former page="statistics" :name="t.pilot_usage_former">{{ t.pilot_usage_former_help }}</Former>
  </div>
</template>
