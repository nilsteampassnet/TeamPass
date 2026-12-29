<script setup>
// The strip chooses the period, the filters what is told of it.
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import DialogTitle from '../frame/DialogTitle.vue'
import LoadingBones from '../frame/LoadingBones.vue'
import { saveFile } from '../shared/download.js'
import Box from './Box.vue'
import Chips from './Chips.vue'
import Facets from './Facets.vue'
import Fields from './Fields.vue'
import PinnedList from './PinnedList.vue'
import Rules from './Rules.vue'
import Timeline from './Timeline.vue'
import { fill } from './flow.js'
import { changedFields, count, fieldsOf, sentence } from './pages.js'
import { LOGS, RARE, byDay, eventsOf, folderItems } from './proof.js'
import { NONE, barsOf, foldsOf, isChosen, periodOf, tell } from './timeline.js'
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
const nameOf = day => tell(t, { from: day, to: day }, language)
const page = computed(() => state.pages[VIEW])
// The settings of the logs come to the administrators only: the others read a part of them, and erase nothing
const isOwner = computed(() => page.value.fields.syslog !== undefined)

const log = ref(null)
const failed = ref(false)
const kind = ref('')
const term = ref('')
const period = ref(periodOf('30', page.value.today, page.value.oldest))
const span = ref(NONE)
const chosen = ref({})
const most = ref(STEP)
const reading = ref(false)

// Somebody out of the team can have acted in its folders: their name comes with what they did
const met = ref([])
const facets = computed(() => {
  const items = list => list.map(({ id, name }) => ({ value: id, label: name }))
  return [
    { id: 'person', name: t.pilot_col_name, items: items([...page.value.people, ...met.value]) },
    { id: 'role', name: t.pilot_role, items: items(page.value.roles) },
    { id: 'folder', name: t.pilot_folder, items: folderItems(page.value.folders) },
    // The personal items are never shown to the others
    ...(isOwner.value ? [{ id: 'scope', name: t.logs_facet_scope, items: ['shared', 'personal'].map(value => ({ value, label: t['logs_scope_' + value] })) }] : []),
    { id: 'action', name: t.pilot_logs_action, items: items(page.value.actions) },
    { id: 'channel', name: t.pilot_channel, items: [{ value: 'web', label: t.pilot_channel_web }, { value: 'api', label: 'API' }] }
  ]
})
// What is asked, and not what was drawn meanwhile
const question = more => {
  const { from, to } = span.value.from ? span.value : period.value
  return { from, to, kind: kind.value, term: term.value.trim(), ...chosen.value, ...more }
}

let asked = 0
const read = async () => {
  const rank = ++asked
  const bars = barsOf(period.value)
  reading.value = true
  const answer = await flow.readLog(question({ most: most.value, bars: bars.map(({ from }) => from), until: period.value.to }))
  if (rank !== asked) return
  reading.value = false
  failed.value = answer === null && log.value === null
  const fresh = (answer?.log.ranks.people ?? []).filter(({ id }) => ![...page.value.people, ...met.value].some(one => one.id === id))
  if (fresh.length) met.value = [...met.value, ...fresh]
  if (answer) log.value = { ...answer.log, bars: bars.map((bar, index) => ({ ...bar, counts: answer.log.bars[index] ?? {} })) }
}
const again = () => { most.value = STEP; read() }
watch([kind, span, period, chosen], again)
let timer
watch(term, () => { window.clearTimeout(timer); timer = window.setTimeout(again, 350) })
// Another page sends here with its period and what it looks for
const wish = () => {
  const asked = state.wish
  state.wish = null
  if (!asked?.log) return false
  period.value = asked.log.period
  span.value = asked.log.span
  kind.value = asked.log.kind
  term.value = asked.log.term
  chosen.value = {}
  return true
}
watch(() => state.wish, now => { if (now) wish() })
// A period that changes is read by itself
onMounted(() => { if (!wish()) read() })
onBeforeUnmount(() => window.clearTimeout(timer))
const more = () => { most.value = Math.min(MOST, most.value + STEP * 4); read() }

const counts = computed(() => log.value.bars.map(({ counts }) => ({ n: eventsOf(counts, kind.value), bad: kind.value === '' ? counts.refused ?? 0 : 0 })))
const events = id => log.value.bars.filter(bar => !span.value.from || isChosen(bar, span.value)).reduce((sum, { counts }) => sum + eventsOf(counts, id), 0)
const isSome = id => !RARE.includes(id) || kind.value === id || log.value.bars.some(({ counts }) => eventsOf(counts, id) > 0)
const kinds = computed(() => ['', ...Object.keys(LOGS).filter(isSome)].map(id => ({ id, name: id === '' ? t.pilot_everything : t['pilot_logs_' + id], count: events(id) })))
const all = computed(() => events(kind.value))
const days = computed(() => byDay(log.value.lines))

const by = ref('people')
const ranks = computed(() => log.value?.ranks[by.value] ?? [])
const facetOf = computed(() => by.value === 'people' ? 'person' : 'role')
const follow = ({ id }) => { chosen.value = { ...chosen.value, [facetOf.value]: chosen.value[facetOf.value] === id ? undefined : id } }
const words = line => sentence(line.text).map(part => part.knob ? { text: line[part.knob], strong: true } : part)

const writing = ref(false)
const write = async () => {
  writing.value = true
  const answer = await flow.readLog(question({ most: 1, write: true }))
  writing.value = false
  if (!answer) return
  saveFile('\ufeff' + answer.file.csv, `teampass-${(span.value.from || period.value.from).slice(0, 10)}.csv`, 'text/csv')
  props.done(count(t, 'pilot_logs_written', answer.file.n), null, answer.file.n < all.value ? t.pilot_logs_cut : '')
}

// ---- clean-up: exactly what is asked above, counted first
const cleaning = ref(null)
const isCleaning = computed({ get: () => cleaning.value !== null, set: on => { if (!on) cleaning.value = null } })
const about = computed(() => [
  tell(t, span.value.from ? span.value : period.value, language),
  kind.value && t['pilot_logs_' + kind.value],
  term.value.trim() && `“${term.value.trim()}”`,
  ...facets.value.map(({ id, items }) => items.find(({ value }) => value === chosen.value[id])?.label)
].filter(Boolean))
const total = cleaned => Object.values(cleaned).reduce((sum, n) => sum + n, 0)
const ask = async () => {
  const asked = question()
  const answer = await flow.cleanLog(asked)
  if (answer) cleaning.value = { asked, at: answer.at, n: total(answer.cleaned), items: answer.cleaned.items }
}
const clean = async () => {
  const { asked, at } = cleaning.value
  const answer = await flow.cleanLog({ ...asked, at, erase: true })
  if (!answer) return
  cleaning.value = null
  props.done(count(t, 'pilot_logs_cleaned', total(answer.cleaned)), null)
  again()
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
      <PinnedList :folds="foldsOf(true, span.from !== '')" :asked="[kind, term, period, span, chosen]">
        <template #bar>
          <div class="space-y-4">
            <Timeline v-model:period="period" v-model:span="span" :texts="t" :title="t.pilot_topic_logs" :today="page.today" :oldest="page.oldest" :counts="counts" :say="n => count(t, 'pilot_events', n, { n: n.toLocaleString(language) })" :busy="reading" />
            <div class="space-y-3">
              <div class="flex flex-wrap items-center gap-3">
                <Chips v-model="kind" :items="kinds" :label="t.pilot_logs_kind" prefix="kind" />
                <SearchInput id="page-search" v-model="term" size="xl" :placeholder="t.pilot_logs_find" :clear-label="t.vault_clear_search" :aria-label="t.pilot_logs_find" :loading="reading" class="flex-1 min-w-64" maxlength="100" />
              </div>
              <Facets v-model="chosen" :texts="t" :facets="facets" />
            </div>
          </div>
        </template>
        <div class="grid grid-cols-1 @4xl:grid-cols-[minmax(0,1.7fr)_minmax(0,1fr)] gap-5 items-start">
          <section class="rounded-2xl border border-default bg-default overflow-clip" :class="reading && 'opacity-70'" :aria-label="t.pilot_topic_logs">
            <div id="lines">
              <section v-for="day in days" :key="day.day">
                <h3 class="sticky top-(--pinned) z-10 bg-elevated px-4 py-2 font-semibold text-highlighted">{{ nameOf(day.day) }}</h3>
                <ul class="divide-y divide-default">
                  <li v-for="line in day.lines" :key="line.id" class="px-4 py-2.5 flex items-start gap-3">
                    <span class="text-muted tabular-nums shrink-0 w-12">{{ line.hour }}</span>
                    <UIcon :name="LOGS[line.kind]" class="size-5 mt-0.5 shrink-0" :class="['refused', 'error'].includes(line.kind) ? 'text-error' : 'text-primary'" />
                    <span class="flex-1 min-w-0 break-words"><template v-for="(part, index) in words(line)" :key="index"><b v-if="part.strong" class="text-highlighted font-semibold">{{ part.text }}</b><template v-else>{{ part.text }}</template></template><span v-if="line.more" class="block text-sm text-muted">{{ line.more }}</span></span>
                  </li>
                </ul>
              </section>
              <p v-if="!log.lines.length" class="p-8 text-center text-muted">{{ t.pilot_logs_none }}</p>
            </div>
            <div class="border-t border-default px-4 py-2.5 flex flex-wrap items-center gap-3">
              <span class="flex-1 min-w-36 text-muted">{{ fill(t.pilot_logs_shown, { n: log.lines.length, all: count(t, 'pilot_lines', all) }) }}</span>
              <UButton v-if="all > log.lines.length && most < MOST" id="more-lines" size="lg" color="neutral" variant="ghost" icon="i-lucide-chevron-down" :disabled="reading" @click="more">{{ t.pilot_logs_more }}</UButton>
              <UButton id="write-log" size="lg" color="neutral" variant="outline" icon="i-lucide-download" :loading="writing" :disabled="!all" @click="write">{{ t.pilot_export }}</UButton>
              <UButton v-if="isOwner && kind !== 'sent'" id="clean-log" size="lg" color="neutral" variant="outline" icon="i-lucide-eraser" :loading="state.busy === 'pilot_log_clean'" :disabled="!all || reading" @click="ask">{{ t.pilot_logs_clean }}</UButton>
              <p v-else-if="isOwner" id="sent-kept" class="w-full text-sm text-muted">{{ t.pilot_logs_sent_kept }}</p>
            </div>
          </section>
          <Box :title="t.pilot_logs_who">
            <Chips v-model="by" :items="[{ id: 'people', name: t.pilot_logs_people }, { id: 'roles', name: t.pilot_roles }]" :label="t.pilot_logs_who" prefix="by" />
            <p v-if="!ranks.length" class="mt-4 text-muted">{{ kind === 'refused' ? t.pilot_logs_who_refused : t.pilot_logs_none }}</p>
            <ul id="ranks" class="mt-4 space-y-1"><li v-for="rank in ranks" :key="rank.id"><button type="button" class="w-full rounded-lg px-2 py-1.5 -mx-2 text-start cursor-pointer" :class="chosen[facetOf] === rank.id ? 'bg-(--tint)' : 'hover:bg-elevated'" :aria-pressed="chosen[facetOf] === rank.id" @click="follow(rank)"><span class="flex justify-between gap-3"><span class="text-highlighted break-words min-w-0">{{ rank.name }}</span><b class="tabular-nums">{{ rank.n.toLocaleString(language) }}</b></span><span class="block h-2 mt-1 rounded-full bg-elevated"><span class="block h-full rounded-full bg-primary" :style="{ width: rank.n / ranks[0].n * 100 + '%' }" /></span></button></li></ul>
            <p v-if="by === 'roles' && ranks.length" class="mt-4 text-sm text-muted">{{ t.pilot_logs_roles_help }}</p>
          </Box>
        </div>
      </PinnedList>
    </template>
    <Rules v-if="isOwner" :view="VIEW" :config="config" :state="state" :flow="flow" :done="done" />
    <Box v-if="isOwner" :title="t.pilot_syslog_fields" :note="t.pilot_syslog_fields_help">
      <Fields v-model="draft" :texts="t" :fields="state.pages[VIEW].fields.syslog" :changed="Object.keys(changed).length > 0" :busy="state.busy === 'pilot_fields'" @save="save" @cancel="draft = {}" />
    </Box>
    <UModal v-model:open="isCleaning" :description="t.pilot_logs_clean_help">
      <template #title><DialogTitle icon="i-lucide-eraser">{{ t.pilot_logs_clean }}</DialogTitle></template>
      <template #body>
        <template v-if="cleaning">
          <p id="clean-what" class="text-lg text-highlighted">{{ count(t, 'pilot_logs_clean_what', cleaning.n, { n: cleaning.n.toLocaleString(language) }) }}</p>
          <p id="clean-about" class="mt-1 break-words">{{ about.join(', ') }}</p>
          <p v-if="cleaning.items && ['', 'changed'].includes(kind)" id="clean-changes" class="mt-4 rounded-xl bg-warning/12 p-4 text-highlighted">{{ t.pilot_logs_clean_changes }}</p>
          <p v-if="kind === '' && events('sent')" class="mt-4 text-sm text-muted">{{ t.pilot_logs_sent_kept }}</p>
          <div class="mt-5 flex gap-3"><UButton id="clean-go" size="xl" color="error" icon="i-lucide-eraser" :disabled="!cleaning.n" :loading="state.busy === 'pilot_log_clean'" @click="clean">{{ t.pilot_trash_erase }}</UButton><UButton id="clean-no" size="xl" color="neutral" variant="ghost" @click="cleaning = null">{{ t.pilot_trash_keep }}</UButton></div>
        </template>
      </template>
    </UModal>
  </div>
</template>
