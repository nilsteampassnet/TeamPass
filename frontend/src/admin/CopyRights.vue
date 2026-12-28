<script setup>
// The rights of somebody given to others. What each one loses and receives is shown before anything is written.
import { computed, ref } from 'vue'
import { count, isWithin } from './pages.js'
import { fill } from './flow.js'
import { copied, rightsOf } from './people.js'

const props = defineProps({
  config: { type: Object, required: true },
  state: { type: Object, required: true },
  flow: { type: Object, required: true },
  page: { type: Object, required: true },
  names: { type: Object, required: true },
  people: { type: Array, required: true },
  access: { type: Object, default: null },
  done: { type: Function, required: true }
})
const emit = defineEmits(['close'])
const { state, flow } = props
const t = props.config.texts
const MOST = 20

const from = ref()
const sources = computed(() => props.page.people.filter(({ id, state: is }) => is === 'open' && !(props.people.length === 1 && props.people[0].id === id)).map(person => ({ value: person.id, label: person.name, description: person.roles.map(id => props.names[id]).join(', ') })).sort((one, other) => one.label.localeCompare(other.label)))
const rights = computed(() => {
  const source = props.page.people.find(({ id }) => id === from.value)
  return source && rightsOf(source, props.page.can)
})
// Nobody changes what they are themselves
const targets = computed(() => props.people.filter(({ id }) => id !== from.value && id !== props.config.user.id))
// Folders their reader cannot give in full
const beyond = computed(() => new Set((props.access?.folders ?? []).filter(({ own }) => !isWithin('W', own)).map(({ id }) => id)))
const plans = computed(() => rights.value ? targets.value.map(person => ({ person, lines: copied(person, rights.value, beyond.value) })) : [])
const changing = computed(() => plans.value.filter(({ lines }) => lines.length))
const folders = computed(() => new Map((props.access?.folders ?? []).map(({ id, name }) => [id, name])))
const word = (name, value) => {
  if (name === 'roles') return value.map(id => props.names[id]).join(', ') || t.pilot_no_role
  if (name === 'kind') return t['pilot_kind_' + value]
  if (name === 'by') return value === 0 ? t.pilot_by_admins : props.names[value] ?? '#' + value
  if (name === 'direct' || name === 'denied') return value.map(id => folders.value.get(id) ?? '#' + id).join(', ') || t.pilot_none
  return value ? t.pilot_yes : t.pilot_no
}
const labels = { roles: t.pilot_roles, kind: t.pilot_kind, by: t.pilot_by, root: t.pilot_root, own: t.pilot_own, direct: t.pilot_folders_direct, denied: t.pilot_folders_denied }
const apply = async () => {
  const answer = await flow.changePeople(changing.value.map(({ person }) => person.id), rights.value)
  if (!answer) return
  props.done(count(t, 'pilot_did_copy', changing.value.length), answer.batch)
  emit('close')
}
</script>

<template>
  <div class="space-y-5">
    <UFormField :label="t.pilot_copy_from"><USelectMenu id="copy-from" v-model="from" value-key="value" :items="sources" virtualize size="xl" class="w-full" :placeholder="t.pilot_copy_choose" :search-input="{ placeholder: t.pilot_find_person }" /></UFormField>
    <p class="flex gap-3 rounded-xl bg-warning/12 p-4 text-highlighted"><UIcon name="i-lucide-triangle-alert" class="size-5 shrink-0 mt-0.5" />{{ t.pilot_copy_help }}</p>
    <ul v-if="rights" id="copy-plan" class="space-y-3">
      <li v-for="{ person, lines } in plans.slice(0, MOST)" :key="person.id" class="rounded-xl border border-default overflow-clip">
        <h3 class="bg-elevated px-4 py-2 font-semibold text-highlighted">{{ person.name }}</h3>
        <dl class="divide-y divide-default"><div v-for="line in lines" :key="line.name" class="px-4 py-2"><dt class="text-sm text-muted">{{ labels[line.name] }}</dt><dd class="flex flex-wrap items-center gap-2"><span class="line-through text-muted">{{ word(line.name, line.old) }}</span><UIcon name="i-lucide-arrow-right" class="size-4" /><span class="font-medium text-highlighted">{{ word(line.name, line.now) }}</span></dd></div></dl>
        <p v-if="!lines.length" class="px-4 py-2">{{ t.pilot_copy_same }}</p>
      </li>
    </ul>
    <p v-if="plans.length > MOST" class="text-muted">{{ fill(t.pilot_copy_more, { n: plans.length - MOST }) }}</p>
    <div class="flex flex-wrap gap-2">
      <UButton id="do-copy" size="xl" icon="i-lucide-check" :disabled="!changing.length" :loading="state.busy !== ''" @click="apply">{{ t.pilot_copy_do }}</UButton>
      <UButton size="xl" color="neutral" variant="ghost" @click="emit('close')">{{ t.pilot_draft_cancel }}</UButton>
    </div>
  </div>
</template>
