<script setup>
// Who uses its access, who has one for nothing, and what each one can do with it.
import { computed, ref, watch } from 'vue'
import { fill } from './flow.js'
import { API_RIGHTS, sayAccess } from './access.js'
import { ACCESS_TESTS, count, plain } from './pages.js'
import SearchInput from '../frame/SearchInput.vue'
import PinnedList from './PinnedList.vue'

const props = defineProps({
  config: { type: Object, required: true },
  state: { type: Object, required: true },
  flow: { type: Object, required: true },
  done: { type: Function, required: true },
  // Group shown first, '' to choose the most useful one
  group: { type: String, default: '' }
})
const { state, flow } = props
const t = props.config.texts
const STEP = 30
const ICONS = { used: 'i-lucide-puzzle', idle: 'i-lucide-moon', closed: 'i-lucide-lock' }
const language = document.documentElement.lang || undefined

const page = computed(() => state.pages.api)
const names = computed(() => Object.fromEntries(page.value.roles.map(({ id, name }) => [id, name])))
const people = id => page.value.people.filter(ACCESS_TESTS[id])
const groups = computed(() => Object.keys(ACCESS_TESTS).map(id => ({ id, icon: ICONS[id], count: people(id).length })))
const chosen = ref(props.group || (people('idle').length ? 'idle' : 'used'))
const term = ref('')
const most = ref(STEP)
const picked = ref(new Set())
// Person whose rights are open
const shown = ref(0)
const isMany = ref(false)
// Whose access was just opened or closed here: they stay in the list until another one is asked
const touched = ref(new Set())
watch([chosen, term], () => {
  most.value = STEP
  picked.value = new Set()
  isMany.value = false
  touched.value = new Set()
})
const roles = person => person.roles.map(id => names.value[id]).join(', ') || t.pilot_no_role
const found = computed(() => page.value.people.filter(person => (ACCESS_TESTS[chosen.value](person) || touched.value.has(person.id)) && plain([person.name, person.login, roles(person)].join(' ')).includes(plain(term.value.trim()))))
// No key can be made for some accounts yet
const ready = computed(() => found.value.filter(({ rights }) => rights !== null))
const isAll = computed(() => ready.value.length > 0 && picked.value.size === ready.value.length)
const pick = (list, on) => {
  const next = new Set(picked.value)
  for (const { id } of list) on ? next.add(id) : next.delete(id)
  picked.value = next
}

const NAMES = { api: more => more.on ? t.pilot_did_api_on : t.pilot_did_api_off, rights: () => t.pilot_did_rights }
const change = async (list, act, more) => {
  // Before the answer, which already moves them to another group
  if (act === 'api') touched.value = new Set([...touched.value, ...list.map(({ id }) => id)])
  const answer = await flow.changeAccounts(list.map(({ id }) => id), act, more)
  if (!answer) return false
  props.done(fill(NAMES[act](more), { who: list.length > 3 ? count(t, 'pilot_people', list.length) : list.map(({ name }) => name).join(', ') }), answer.batch)
  return true
}
const chosenOnes = computed(() => ready.value.filter(({ id }) => picked.value.has(id)))
const changePicked = async (act, more) => {
  if (!await change(chosenOnes.value, act, more)) return
  // The rights come right after the access
  if (act === 'api' && more.on) {
    openMany(true)
    return
  }
  picked.value = new Set()
  isMany.value = false
}
const turn = async (person, on) => {
  if (await change([person], 'api', { on })) shown.value = on ? person.id : 0
}
// ---- rights of the people chosen: only what is answered changes
const KEEP = 'keep'
const many = ref({})
const answers = [{ id: KEEP, name: t.pilot_may_keep }, { id: 'yes', name: t.pilot_yes }, { id: 'no', name: t.pilot_no }]
const asked = computed(() => Object.fromEntries(Object.entries(many.value).filter(([, value]) => value !== KEEP).map(([right, value]) => [right, value === 'yes'])))
const openMany = on => {
  many.value = Object.fromEntries(API_RIGHTS.map(right => [right, KEEP]))
  isMany.value = on
}
</script>

<template>
  <div class="grid grid-cols-1 @lg:grid-cols-3 gap-3" role="group" :aria-label="t.pilot_lists">
    <button v-for="entry in groups" :id="'use-' + entry.id" :key="entry.id" type="button" class="rounded-2xl border-2 bg-default p-4 text-start cursor-pointer" :class="chosen === entry.id ? 'border-primary' : 'border-default hover:border-primary'" :aria-pressed="chosen === entry.id" @click="chosen = entry.id"><span class="flex items-center gap-2 font-semibold text-highlighted"><UIcon :name="entry.icon" class="size-6 shrink-0 text-primary" />{{ t['pilot_use_' + entry.id] }}</span><b class="mt-1 block text-4xl text-highlighted tabular-nums">{{ entry.count }}</b></button>
  </div>
  <section class="rounded-2xl border border-default bg-default p-5">
    <PinnedList :asked="[chosen, term]" bar-class="bg-default -mx-5 -mt-3 px-5 py-3">
      <template #bar>
        <div class="flex flex-wrap items-center gap-x-5 gap-y-2">
          <SearchInput id="page-search" v-model="term" size="lg" class="flex-1 min-w-52" :placeholder="t.pilot_find_person" :clear-label="t.vault_clear_search" :aria-label="t.pilot_find_person" />
          <UCheckbox v-if="ready.length" id="pick-all" :model-value="isAll ? true : picked.size ? 'indeterminate' : false" size="xl" class="py-2" :label="fill(t.pilot_pick_all, { n: ready.length })" :ui="{ label: 'cursor-pointer', base: 'cursor-pointer' }" @update:model-value="pick(ready, !isAll)" />
        </div>
        <div v-if="picked.size" id="picked" class="mt-3 rounded-xl bg-(--tint) p-4">
          <div class="flex flex-wrap items-center gap-2">
            <b class="flex-1 basis-40 text-highlighted" role="status">{{ count(t, 'pilot_picked', picked.size) }}</b>
            <UButton v-if="chosenOnes.some(({ open }) => !open)" id="open-picked" size="lg" color="neutral" variant="outline" icon="i-lucide-lock-open" :disabled="state.busy !== ''" @click="changePicked('api', { on: true })">{{ t.pilot_access_open }}</UButton>
            <UButton v-if="chosenOnes.some(({ open }) => open)" id="close-picked" size="lg" color="neutral" variant="outline" icon="i-lucide-lock" :disabled="state.busy !== ''" @click="changePicked('api', { on: false })">{{ t.pilot_access_close }}</UButton>
            <UButton id="rights-picked" size="lg" color="neutral" variant="outline" icon="i-lucide-sliders-horizontal" :aria-expanded="isMany" @click="openMany(!isMany)">{{ t.pilot_may_change }}</UButton>
          </div>
          <div v-if="isMany" class="mt-4">
            <div class="grid grid-cols-1 @lg:grid-cols-2 @3xl:grid-cols-5 gap-3">
              <UFormField v-for="right in API_RIGHTS" :key="right" :label="t['pilot_may_' + right + '_short']"><USelect :id="'many-' + right" v-model="many[right]" value-key="id" label-key="name" :items="answers" size="lg" class="w-full" /></UFormField>
            </div>
            <UButton id="apply-many" class="mt-4" size="lg" icon="i-lucide-check" :disabled="!Object.keys(asked).length || state.busy !== ''" @click="changePicked('rights', { rights: asked })">{{ t.pilot_apply }}</UButton>
          </div>
        </div>
      </template>
      <p class="text-sm text-muted">{{ t.pilot_use_help }}</p>
      <ul id="access" class="mt-1 divide-y divide-default">
        <li v-for="person in found.slice(0, most)" :key="person.id" class="py-2">
          <div class="flex flex-wrap items-center gap-x-4 gap-y-1">
            <UCheckbox :id="'pick-' + person.id" :model-value="picked.has(person.id)" size="xl" class="py-2" :disabled="person.rights === null" :aria-label="fill(t.pilot_pick, { who: person.name })" :ui="{ base: 'cursor-pointer' }" @update:model-value="on => pick([person], on === true)" />
            <span class="flex-1 basis-40 min-w-0"><b class="block text-highlighted break-words">{{ person.name }}</b><span class="block text-sm text-muted">{{ roles(person) }}</span></span>
            <span :id="'may-' + person.id" class="flex-1 basis-52 min-w-0">{{ sayAccess(t, person, language) }}</span>
            <UButton v-if="person.open && person.rights !== null" :id="'rights-' + person.id" size="lg" color="neutral" variant="ghost" :aria-expanded="shown === person.id" :aria-label="fill(t.pilot_may_of, { who: person.name })" @click="shown = shown === person.id ? 0 : person.id">{{ t.pilot_may_rights }}</UButton>
            <USwitch :id="'access-' + person.id" :model-value="person.open" size="lg" :disabled="state.busy !== '' || person.rights === null" :aria-label="fill(t.pilot_access_of, { who: person.name })" @update:model-value="on => turn(person, on)" />
          </div>
          <div v-if="person.open && shown === person.id" :id="'rights-of-' + person.id" class="my-2 rounded-xl bg-muted px-4 py-2">
            <div class="flex flex-wrap gap-x-7">
              <UCheckbox v-for="(right, at) in API_RIGHTS" :id="`${right}-${person.id}`" :key="right" :model-value="person.rights[at] === '1'" size="xl" class="py-2" :disabled="state.busy !== ''" :label="t['pilot_may_' + right + '_short']" :ui="{ label: 'cursor-pointer', base: 'cursor-pointer' }" @update:model-value="on => change([person], 'rights', { rights: { [right]: on === true } })" />
            </div>
            <p class="pb-1 text-sm text-muted">{{ t.pilot_may_help }}</p>
          </div>
        </li>
      </ul>
      <p v-if="!found.length" class="py-4 text-muted">{{ t.pilot_nobody }}</p>
      <button v-if="found.length > most" id="more-access" type="button" class="mt-2 min-h-11 font-medium text-primary cursor-pointer" @click="most += STEP * 4">{{ fill(t.pilot_see_all, { n: found.length - most }) }}</button>
    </PinnedList>
  </section>
</template>
