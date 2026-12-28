<script setup>
// A search written as a sentence: what is looked for, and what it has to meet. The answer follows each word changed.
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import LoadingBones from '../frame/LoadingBones.vue'
import { saveFile } from '../shared/download.js'
import Knob from './Knob.vue'
import Rows from './Rows.vue'
import { fill } from './flow.js'
import { count, sentence } from './pages.js'
import { dayOf, isNumber } from './proof.js'
import { BEGINNINGS, MOST, WAYS, askedOf, changeCondition, firstValue, isWhole, searchOf, typedFor } from './search.js'

const props = defineProps({
  config: { type: Object, required: true },
  state: { type: Object, required: true },
  flow: { type: Object, required: true },
  done: { type: Function, required: true },
  // The one kept, null for a new one
  kept: { type: Object, default: null }
})
const emit = defineEmits(['kept', 'gone'])
const { state, flow } = props
const t = props.config.texts
const language = document.documentElement.lang || undefined

const subjects = computed(() => state.pages.reports.subjects)
const startOf = kept => searchOf(kept ?? { subject: 'items' }, subjects.value)
const search = ref(startOf(props.kept))
const name = ref(props.kept?.name ?? '')
const fields = computed(() => subjects.value.find(({ id }) => id === search.value.subject).fields)
const fieldOf = id => fields.value.find(field => field.id === id)
const isChanged = computed(() => !props.kept || name.value.trim() !== props.kept.name || JSON.stringify(search.value) !== JSON.stringify(startOf(props.kept)))

// ---- the sentence
const subjectChoices = computed(() => subjects.value.map(({ id }) => ({ id, name: t['pilot_subject_' + id] })))
const setSubject = subject => { search.value = searchOf({ subject }, subjects.value) }
const begin = beginning => { search.value = searchOf(beginning, subjects.value) }
const change = (at, value) => { search.value.conditions[at] = changeCondition(search.value.conditions[at], value, fields.value) }
const add = () => {
  const field = fields.value.find(({ id }) => !search.value.conditions.some(condition => condition.field === id)) ?? fields.value[0]
  const way = WAYS[field.kind][0]
  search.value.conditions.push({ field: field.id, way, value: firstValue(field, way) })
}
const drop = at => { search.value.conditions.splice(at, 1) }
const waysOf = field => WAYS[fieldOf(field).kind].map(id => ({ id, name: t['pilot_way_to_' + id] }))
const columnItems = computed(() => fields.value.map(({ id, name: label }) => ({ value: id, label })))
const setColumns = columns => {
  if (!columns.length) return
  search.value.columns = fields.value.map(({ id }) => id).filter(id => columns.includes(id))
  if (!search.value.columns.includes(search.value.sort)) search.value.sort = search.value.columns[0]
}

// ---- the answer. A slower one never takes the place of the one asked after it
const found = ref(null)
const failed = ref(false)
const reading = ref(false)
const asked = computed(() => JSON.stringify(askedOf(search.value)))
let rank = 0
const read = async () => {
  const mine = ++rank
  reading.value = true
  const answer = await flow.search(JSON.parse(asked.value))
  if (mine !== rank) return
  reading.value = false
  failed.value = answer === null
  // The columns stay the ones of the rows until the next answer
  if (answer) found.value = { ...answer, columns: JSON.parse(asked.value).columns, subject: search.value.subject }
}
let timer
watch(asked, () => { window.clearTimeout(timer); timer = window.setTimeout(read, 350) })
read()
onBeforeUnmount(() => { window.clearTimeout(timer); rank++ })

const columns = computed(() => found.value.columns.flatMap(id => {
  const field = subjects.value.find(({ id: subject }) => subject === found.value.subject).fields.find(entry => entry.id === id)
  return field ? [{ id, name: field.name, kind: field.kind, isNumber: isNumber(id), isDate: field.kind === 'date' }] : []
}))
const cell = (id, row) => {
  const { kind } = columns.value.find(column => column.id === id)
  if (kind === 'date') return row[id] ? new Date(row[id].slice(0, 10) + 'T12:00').toLocaleDateString(language, { dateStyle: 'medium' }) : '–'
  return kind === 'number' ? row[id].toLocaleString(language) : row[id] || '–'
}
const sort = computed({ get: () => ({ by: search.value.sort, down: search.value.down }), set: ({ by, down }) => { Object.assign(search.value, { sort: by, down }) } })

const writing = ref(false)
const write = async () => {
  writing.value = true
  const answer = await flow.search({ ...JSON.parse(asked.value), write: true })
  writing.value = false
  if (answer) saveFile('\ufeff' + answer.csv, `teampass-${search.value.subject}-${dayOf(new Date())}.csv`, 'text/csv')
}

// ---- kept for the next time
const isWritten = computed(() => search.value.conditions.every(isWhole))
const keep = async () => {
  const known = state.pages.reports.searches.map(({ id }) => id)
  const label = name.value.trim()
  if (!await flow.keepSearch({ ...search.value, name: label, ...(props.kept ? { id: props.kept.id } : {}) })) return
  props.done(fill(t.pilot_search_kept, { name: label }), null)
  emit('kept', props.kept?.id ?? state.pages.reports.searches.find(({ id }) => !known.includes(id))?.id)
}
const isSure = ref(false)
const forget = async () => {
  if (!isSure.value) { isSure.value = true; return }
  if (!await flow.keepSearch({ id: props.kept.id, forget: true })) return
  props.done(fill(t.pilot_search_gone, { name: props.kept.name }), null)
  emit('gone')
}
</script>

<template>
  <section class="rounded-2xl border border-default bg-default p-5 min-w-0">
    <form class="flex flex-wrap items-center gap-2" @submit.prevent="keep">
      <UInput id="search-name" v-model="name" size="xl" variant="soft" maxlength="60" class="flex-1 basis-64" :placeholder="t.pilot_search_name" :aria-label="t.pilot_search_name" :ui="{ base: 'font-semibold' }" />
      <UButton v-if="isChanged" id="search-keep" type="submit" size="xl" icon="i-lucide-bookmark" :disabled="!name.trim() || !isWritten || state.busy !== ''" :loading="state.busy === 'pilot_search_keep'">{{ t.pilot_search_keep }}</UButton>
      <UButton v-if="kept" id="search-forget" size="xl" :color="isSure ? 'error' : 'neutral'" :variant="isSure ? 'solid' : 'ghost'" icon="i-lucide-trash-2" :disabled="state.busy !== ''" :aria-label="t.pilot_search_forget" :title="t.pilot_search_forget" @click="forget" @blur="isSure = false">{{ isSure ? t.pilot_search_forget_sure : '' }}</UButton>
    </form>

    <div class="mt-4 rounded-xl bg-(--tint) p-4">
      <p class="text-lg leading-9 text-highlighted">
        <template v-for="(part, index) in sentence(search.conditions.length ? t.pilot_search_says : t.pilot_search_says_all)" :key="index">
          <Knob v-if="part.knob === 'what'" id="search-subject" :model-value="search.subject" :texts="t" :label="t.pilot_search_subject" :choices="subjectChoices" @update:model-value="setSubject" />
          <Knob v-else-if="part.knob === 'how'" id="search-any" v-model="search.any" :texts="t" :label="t.pilot_search_how" :choices="[{ id: false, name: t.pilot_search_every }, { id: true, name: t.pilot_search_any }]" />
          <template v-else>{{ part.text }}</template>
        </template>
      </p>
      <ul id="conditions" class="space-y-1">
        <li v-for="(condition, at) in search.conditions" :key="at" class="flex flex-wrap items-center gap-2 min-h-11">
          <Knob :id="'field-' + at" :model-value="condition.field" :texts="t" :label="t.pilot_search_field" :choices="fields" @update:model-value="field => change(at, { field })" />
          <Knob :id="'way-' + at" :model-value="condition.way" :texts="t" :label="t.pilot_search_way" :choices="waysOf(condition.field)" @update:model-value="way => change(at, { way })" />
          <Knob v-if="typedFor(condition.way) === '' && fieldOf(condition.field).kind === 'choice'" :id="'value-' + at" v-model="condition.value" :texts="t" :label="t.pilot_search_value" :choices="fieldOf(condition.field).choices" />
          <UInput v-else-if="typedFor(condition.way) !== 'none'" :id="'value-' + at" v-model="condition.value" :type="{ number: 'number', day: 'date' }[typedFor(condition.way)] ?? 'text'" min="0" max="99999" maxlength="100" size="lg" :class="typedFor(condition.way) === 'number' ? 'w-24' : 'w-52'" :color="isWhole(condition) ? 'primary' : 'warning'" :aria-label="t.pilot_search_value" :model-modifiers="{ string: true }" @update:model-value="value => { condition.value = String(value) }" />
          <span v-if="['last', 'older', 'next'].includes(condition.way)">{{ t.pilot_search_days }}</span>
          <UButton :id="'drop-' + at" size="lg" color="neutral" variant="ghost" icon="i-lucide-x" :aria-label="t.pilot_search_drop" :title="t.pilot_search_drop" @click="drop(at)" />
        </li>
      </ul>
      <div class="mt-2 flex flex-wrap items-center gap-2">
        <UButton v-if="search.conditions.length < MOST" id="add-condition" size="lg" variant="soft" icon="i-lucide-plus" @click="add">{{ t.pilot_search_add }}</UButton>
        <template v-if="!kept && !search.conditions.length">
          <span class="text-sm text-muted ms-2">{{ t.pilot_search_begin }}</span>
          <UButton v-for="beginning in BEGINNINGS" :id="'begin-' + beginning.id" :key="beginning.id" size="lg" color="neutral" variant="outline" class="rounded-full" @click="begin(beginning)">{{ t['pilot_begin_' + beginning.id] }}</UButton>
        </template>
      </div>
    </div>

    <div class="my-4 flex flex-wrap items-center gap-3">
      <p id="found" class="flex-1 min-w-40 text-lg" aria-live="polite"><b v-if="found" class="text-highlighted">{{ count(t, 'pilot_found', found.total, { n: found.total.toLocaleString(language) }) }}</b></p>
      <USelectMenu id="search-columns" :model-value="search.columns" value-key="value" :items="columnItems" multiple size="xl" icon="i-lucide-columns-3" class="w-auto" :aria-label="t.pilot_search_columns" :search-input="false" :content="{ align: 'end' }" :ui="{ content: 'w-auto min-w-56' }" @update:model-value="setColumns">{{ t.pilot_search_columns }}</USelectMenu>
      <UButton id="search-export" size="xl" icon="i-lucide-download" :loading="writing" :disabled="!found?.total || reading" @click="write">{{ t.pilot_export }}</UButton>
    </div>
    <LoadingBones v-if="!found && !failed" shape="posture" :label="t.loading" />
    <UButton v-else-if="failed" id="search-again" size="lg" color="neutral" variant="outline" @click="read">{{ t.vault_try_again }}</UButton>
    <p v-else-if="!found.rows.length" class="py-6 text-muted">{{ t.pilot_report_empty }}</p>
    <Rows v-else v-model:sort="sort" :columns="columns" :rows="found.rows" :cell="cell" :class="reading && 'opacity-60'" />
    <p v-if="found && found.total > found.rows.length" class="mt-3 text-sm text-muted">{{ fill(t.pilot_report_part, { n: found.rows.length, all: count(t, 'pilot_lines', found.total) }) }}</p>
  </section>
</template>
