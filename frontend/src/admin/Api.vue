<script setup>
// The other ways in: who uses its access, who has one for nothing.
import { computed, ref, watch } from 'vue'
import Former from './Former.vue'
import Rules from './Rules.vue'
import Seats from './Seats.vue'
import { fill } from './flow.js'
import { ACCESS_TESTS, count, plain } from './pages.js'
import SearchInput from '../frame/SearchInput.vue'

const props = defineProps({
  config: { type: Object, required: true },
  state: { type: Object, required: true },
  flow: { type: Object, required: true },
  done: { type: Function, required: true }
})
const { state, flow } = props
const t = props.config.texts
const VIEW = 'api'
const STEP = 30
const ICONS = { used: 'i-lucide-puzzle', idle: 'i-lucide-moon', phone: 'i-lucide-smartphone', closed: 'i-lucide-lock' }

const page = computed(() => state.pages[VIEW])
const names = computed(() => Object.fromEntries(page.value.roles.map(({ id, name }) => [id, name])))
const people = id => page.value.people.filter(ACCESS_TESTS[id])
const groups = computed(() => Object.keys(ACCESS_TESTS).map(id => ({ id, icon: ICONS[id], count: people(id).length })))
const chosen = ref(people('idle').length ? 'idle' : 'used')
const term = ref('')
const most = ref(STEP)
watch([chosen, term], () => { most.value = STEP })
const roles = person => person.roles.map(id => names.value[id]).join(', ') || t.pilot_no_role
const found = computed(() => people(chosen.value).filter(person => plain([person.name, person.login, roles(person)].join(' ')).includes(plain(term.value.trim()))))
const idle = computed(() => people('idle'))
const change = async (list, on) => {
  const answer = await flow.changeAccounts(list.map(({ id }) => id), 'api', { on })
  if (answer) props.done(fill(on ? t.pilot_did_api_on : t.pilot_did_api_off, { who: list.length > 3 ? count(t, 'pilot_people', list.length) : list.map(({ name }) => name).join(', ') }), answer.batch)
}
</script>

<template>
  <div class="space-y-5">
    <p v-if="!page.on" id="api-off" class="rounded-xl bg-warning/15 p-4 text-highlighted flex gap-3"><UIcon name="i-lucide-triangle-alert" class="size-6 shrink-0 text-warning" />{{ t.pilot_api_is_off }}</p>
    <div class="grid grid-cols-2 @4xl:grid-cols-4 gap-3" role="group" :aria-label="t.pilot_lists">
      <button v-for="group in groups" :id="'use-' + group.id" :key="group.id" type="button" class="rounded-2xl border-2 bg-default p-4 text-start cursor-pointer" :class="chosen === group.id ? 'border-primary' : 'border-default hover:border-primary'" :aria-pressed="chosen === group.id" @click="chosen = group.id"><span class="flex items-center gap-2 font-semibold text-highlighted"><UIcon :name="group.icon" class="size-6 shrink-0 text-primary" />{{ t['pilot_use_' + group.id] }}</span><b class="mt-1 block text-4xl text-highlighted tabular-nums">{{ group.count }}</b></button>
    </div>
    <section class="rounded-2xl border border-default bg-default p-5">
      <div class="flex flex-wrap items-center gap-3">
        <SearchInput id="page-search" v-model="term" size="lg" class="flex-1 min-w-52" :placeholder="t.pilot_find_person" :clear-label="t.vault_clear_search" :aria-label="t.pilot_find_person" />
        <UButton v-if="chosen === 'idle' && idle.length" id="close-idle" size="lg" icon="i-lucide-lock" :disabled="state.busy !== ''" @click="change(idle, false)">{{ count(t, 'pilot_close_idle', idle.length) }}</UButton>
      </div>
      <p class="mt-2 text-sm text-muted">{{ chosen === 'phone' ? t.pilot_use_phone_help : t.pilot_use_help }}</p>
      <ul id="access" class="mt-2 grid grid-cols-1 @4xl:grid-cols-2 gap-x-8">
        <li v-for="person in found.slice(0, most)" :key="person.id" class="py-2 flex items-center gap-3 border-b border-default">
          <span class="flex-1 min-w-0"><b class="block text-highlighted truncate">{{ person.name }}</b><span class="block text-sm text-muted">{{ roles(person) }}</span></span>
          <USwitch :id="'access-' + person.id" :model-value="person.open" size="lg" :disabled="state.busy !== ''" :aria-label="fill(t.pilot_access_of, { who: person.name })" @update:model-value="on => change([person], on)" />
        </li>
      </ul>
      <p v-if="!found.length" class="py-4 text-muted">{{ t.pilot_nobody }}</p>
      <button v-if="found.length > most" id="more-access" type="button" class="mt-2 min-h-11 font-medium text-primary cursor-pointer" @click="most += STEP * 4">{{ fill(t.pilot_see_all, { n: found.length - most }) }}</button>
    </section>
    <Seats :texts="t" :flow="flow" />
    <Rules :view="VIEW" :config="config" :state="state" :flow="flow" :done="done" />
    <Former page="api" :name="t.pilot_former_api">{{ t.pilot_former_api_help }}</Former>
  </div>
</template>
