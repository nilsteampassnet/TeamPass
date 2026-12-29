<script setup>
// Record of somebody: they leave. Closing the account is not enough, what they know has to change.
import { computed, onMounted, ref } from 'vue'
import LoadingBones from '../frame/LoadingBones.vue'
import { count, inside } from './pages.js'
import { fill } from './flow.js'

const props = defineProps({
  config: { type: Object, required: true },
  state: { type: Object, required: true },
  flow: { type: Object, required: true },
  page: { type: Object, required: true },
  person: { type: Object, required: true },
  access: { type: Object, default: null },
  change: { type: Function, required: true },
  done: { type: Function, required: true }
})
const { state, flow } = props
const t = props.config.texts
const MOST = 50
const language = document.documentElement.lang || undefined
const day = seconds => seconds ? new Date(seconds * 1000).toLocaleDateString(language, { dateStyle: 'medium' }) : t.pilot_unknown

// ---- what they know: undefined until it is read, null when the rule that lists it is off
const known = ref(undefined)
const chosen = ref(new Set())
const read = async () => {
  if (!props.page.can.known) return
  const answer = await flow.readKnown(props.person.id)
  if (!answer) return
  known.value = answer.known
  chosen.value = new Set((answer.known ?? []).filter(({ marked }) => !marked).map(({ id }) => id))
}
onMounted(read)
const folder = ref(0)
const deep = ref(true)
const folders = computed(() => [{ value: 0, label: t.pilot_all_folders }, ...[...new Map((known.value ?? []).map(item => [item.folder, { value: item.folder, label: item.where }])).values()]])
const within = computed(() => {
  const place = props.access?.folders.find(({ id }) => id === folder.value)
  return new Set([folder.value, ...(deep.value && place ? inside(props.access.folders, folder.value).map(({ id }) => id) : [])])
})
const found = computed(() => (known.value ?? []).filter(item => folder.value === 0 || within.value.has(item.folder)))
const most = ref(MOST)
const all = computed(() => found.value.length > 0 && found.value.every(({ id }) => chosen.value.has(id)))
const pick = (items, on) => {
  const next = new Set(chosen.value)
  for (const { id } of items) next[on ? 'add' : 'delete'](id)
  chosen.value = next
}
// The rule of the page marks everything when the account is only closed
const marksAll = computed(() => props.page.marksLeavers && end.value === 'off' && (known.value ?? []).length > 0)
const marked = computed(() => marksAll.value ? known.value.length : chosen.value.size)

// ---- and the account
const ends = computed(() => ['off', 'trash', 'keep'].filter(id => (id !== 'off' || props.page.can.close) && (id !== 'keep' || (known.value ?? []).length > 0)).filter(id => props.person.state === 'open' || id !== 'off').map(id => ({ value: id, label: t['pilot_end_' + id], description: t[`pilot_end_${id}_help`] })))
const end = ref(props.page.can.close && props.person.state === 'open' ? 'off' : 'trash')
const label = computed(() => [marked.value ? count(t, 'pilot_leave_mark', marked.value) : '', end.value === 'keep' ? '' : t['pilot_end_' + end.value]].filter(Boolean).join(' + '))
const go = async () => {
  if (chosen.value.size && !marksAll.value) {
    const answer = await flow.markLeaver(props.person.id, [...chosen.value])
    if (!answer) return
    if (end.value === 'keep') props.done(count(t, 'pilot_marked', answer.marked), null, '')
  }
  if (end.value !== 'keep') await props.change([props.person], end.value)
  await read()
}
</script>

<template>
  <div class="space-y-5">
    <template v-if="page.can.known">
      <LoadingBones v-if="known === undefined" class="rounded-2xl border border-default bg-default overflow-hidden" :label="t.loading" />
      <p v-else id="leave-story" class="rounded-2xl border border-default bg-default px-5 py-4 text-lg text-highlighted">{{ known === null ? fill(t.pilot_leave_unlisted, { who: person.name }) : known.length ? count(t, 'pilot_leave_knows', known.length, { who: person.name }) : fill(t.pilot_leave_none, { who: person.name }) }}</p>
      <section v-if="known?.length" class="rounded-2xl border border-default bg-default overflow-clip">
        <div class="flex flex-wrap items-center gap-3 px-5 py-3">
          <UCheckbox id="known-all" :model-value="marksAll || all" size="xl" class="flex-1 basis-52 py-2" :disabled="marksAll" :label="t.pilot_to_change" @update:model-value="on => pick(found, on === true)" />
          <USelectMenu id="known-folder" v-model="folder" value-key="value" :items="folders" size="lg" class="w-56" :aria-label="t.pilot_folder" :search-input="{ placeholder: t.pilot_find_folder }" />
          <USwitch v-if="folder" id="known-deep" v-model="deep" :label="t.pilot_deep" />
        </div>
        <ul id="known" class="divide-y divide-default border-t border-default">
          <li v-for="item in found.slice(0, most)" :key="item.id" class="flex flex-wrap items-center gap-x-4 px-5 py-2">
            <UCheckbox :id="'known-' + item.id" :model-value="marksAll || chosen.has(item.id)" :disabled="marksAll" size="xl" class="flex-1 basis-60" :label="item.name" :description="item.where" :ui="{ label: 'break-words' }" @update:model-value="on => pick([item], on === true)" />
            <span class="text-sm text-muted w-52">{{ item.marked ? t.pilot_already_marked : fill(t.pilot_changed_on, { when: day(item.changed) }) }}</span>
            <span class="text-sm text-muted w-40">{{ count(t, 'pilot_also_known', item.others) }}</span>
          </li>
          <li v-if="found.length > most"><button id="more-known" type="button" class="w-full min-h-12 px-5 text-start font-medium text-primary cursor-pointer hover:bg-elevated" @click="most += MOST * 4">{{ fill(t.pilot_see_all, { n: found.length - most }) }}</button></li>
        </ul>
        <p v-if="marksAll" class="border-t border-default px-5 py-3 text-sm">{{ t.pilot_marks_all }}</p>
      </section>
    </template>
    <section class="rounded-2xl border border-default bg-default p-5 space-y-4">
      <h3 class="text-lg font-semibold text-highlighted">{{ t.pilot_and_account }}</h3>
      <URadioGroup id="leave-end" v-model="end" :items="ends" size="xl" :aria-label="t.pilot_and_account" />
      <UButton id="do-leave" size="xl" icon="i-lucide-check" :loading="state.busy !== ''" :disabled="!label || (page.can.known && known === undefined)" @click="go">{{ label || t.pilot_leave }}</UButton>
    </section>
  </div>
</template>
