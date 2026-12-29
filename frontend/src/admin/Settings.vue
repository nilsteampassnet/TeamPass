<script setup>
// Every setting by its name. Those a page holds are changed there, the others here.
import { computed, ref, watch } from 'vue'
import Box from './Box.vue'
import Chips from './Chips.vue'
import DraftBar from './DraftBar.vue'
import Fields from './Fields.vue'
import PinnedList from './PinnedList.vue'
import Sure from './Sure.vue'
import { nameOf } from './flow.js'
import { goToLine } from './line.js'
import { PAGES, changedFields, count, fieldsOf, questionsOf } from './pages.js'
import { findSettings } from './shape.js'
import SearchInput from '../frame/SearchInput.vue'

const props = defineProps({
  config: { type: Object, required: true },
  state: { type: Object, required: true },
  flow: { type: Object, required: true },
  done: { type: Function, required: true }
})
const { state, flow } = props
const t = props.config.texts
const VIEW = 'settings'

const data = computed(() => state.pages[VIEW])
const term = ref('')
const place = ref('')
const isPlace = id => place.value === '' || place.value === id

// ---- the ones changed here, by theme
const own = computed(() => Object.entries(data.value.fields).map(([id, fields]) => ({
  id, name: data.value.names[id], all: fields.length,
  fields: findSettings(fields.map(field => ({ ...field, text: `${field.label} ${field.help} ${field.id} ${data.value.names[id]}` })), term.value)
})))
const shown = computed(() => own.value.filter(({ id, fields }) => isPlace(id) && fields.length))

// ---- the ones another page holds
const HELD = 'held'
const held = computed(() => Object.keys(PAGES).map(page => ({
  page, name: nameOf(t, page), icon: PAGES[page].icon,
  list: findSettings(data.value.held.filter(entry => entry.page === page).map(entry => ({ ...entry, line: entry.text, text: [entry.text, ...entry.names, ...entry.settings, nameOf(t, page)].join(' ') })), term.value)
})).filter(({ list }) => list.length))
const total = computed(() => new Set([...fieldsOf(data.value).map(({ id }) => id), ...data.value.held.flatMap(({ settings }) => settings)]).size)
const chips = computed(() => [
  { id: '', name: t.pilot_settings_all, count: total.value },
  ...own.value.map(({ id, name, all }) => ({ id, name, count: all })),
  { id: HELD, name: t.pilot_settings_elsewhere, count: total.value - fieldsOf(data.value).length }
])
const isEmpty = computed(() => !shown.value.length && !(isPlace(HELD) && held.value.length))

const goTo = entry => goToLine(state, flow, entry)
// A setting asked for is never hidden by what was searched before
const wish = () => {
  if (state.wish?.line) term.value = place.value = ''
  state.wish = null
}
watch(() => state.wish, now => { if (now) wish() })

const changed = computed(() => changedFields(fieldsOf(data.value), state.fields[VIEW]))
const number = computed(() => Object.keys(changed.value).length)
const sure = ref(null)
const save = async () => {
  if (!await sure.value.ask(questionsOf(changed.value, data.value.sure))) return
  const answer = await flow.writeFields(VIEW, changed.value)
  if (answer) props.done(t.pilot_settings_saved, answer.batch)
}
</script>

<template>
  <div class="space-y-5">
    <PinnedList :asked="[term, place]" bar-class="bg-muted pb-4 space-y-4">
      <template #bar>
        <SearchInput id="page-search" v-model="term" size="xl" :placeholder="t.pilot_settings_find" :clear-label="t.vault_clear_search" :aria-label="t.pilot_settings_find_label" class="w-full" />
        <Chips v-model="place" :items="chips" :label="t.pilot_topic_settings" prefix="set" />
      </template>
      <div class="space-y-5">
        <p v-if="isEmpty" id="no-setting" class="rounded-2xl border border-default bg-default p-8 text-center text-lg text-highlighted" role="status">{{ t.pilot_settings_none }}</p>
        <template v-for="group in shown" :key="group.id">
          <Box :id="'box-' + group.id" :title="group.name"><Fields v-model="state.fields[VIEW]" :texts="t" :fields="group.fields" /></Box>
        </template>
        <Box v-if="isPlace(HELD) && held.length" id="box-held" :title="t.pilot_settings_elsewhere" :note="t.pilot_settings_elsewhere_help">
          <div class="@4xl:columns-2 gap-8">
            <section v-for="group in held" :key="group.page" class="mb-5 break-inside-avoid" :aria-label="group.name">
              <h3 class="flex items-center gap-2 font-semibold text-highlighted"><UIcon :name="group.icon" class="size-5 text-primary" />{{ group.name }}</h3>
              <ul class="mt-1">
                <li v-for="entry in group.list" :key="entry.id"><button :id="`held-${entry.page}-${entry.id}`" type="button" class="w-full min-h-10 -mx-2 px-2 py-1.5 flex items-start gap-3 rounded-lg text-start cursor-pointer hover:bg-elevated" @click="goTo(entry)"><span class="flex-1 min-w-0 text-default">{{ entry.line }}</span><span v-if="entry.value" class="max-w-40 truncate text-sm leading-6 text-muted">{{ entry.value }}</span></button></li>
              </ul>
            </section>
          </div>
        </Box>
      </div>
    </PinnedList>
    <Sure ref="sure" :texts="t" />
    <div v-if="number" class="sticky bottom-0 z-20 rounded-2xl overflow-clip border border-default shadow-lg"><DraftBar id="settings" :texts="t" :title="count(t, 'pilot_settings_changed', number)" :busy="state.busy === 'pilot_fields'" @cancel="state.fields[VIEW] = {}" @apply="save" /></div>
  </div>
</template>
