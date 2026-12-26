<script setup>
// The accounts: found by what is wrong with them, changed one by one or together.
import { computed, onMounted, ref, watch } from 'vue'
import Arrival from './Arrival.vue'
import Person from './Person.vue'
import RolePicker from './RolePicker.vue'
import Rules from './Rules.vue'
import DialogTitle from '../frame/DialogTitle.vue'
import { fill } from './flow.js'
import { ACCOUNT_TESTS, accountSigns, count, findAccounts } from './pages.js'

const props = defineProps({
  config: { type: Object, required: true },
  state: { type: Object, required: true },
  flow: { type: Object, required: true },
  done: { type: Function, required: true }
})
const { state, flow } = props
const t = props.config.texts
const STEP = 50

const page = computed(() => state.pages.accounts)
const names = computed(() => Object.fromEntries(page.value.roles.map(({ id, name }) => [id, name])))
const test = ref('all')
const role = ref(0)
const term = ref('')
const lists = computed(() => Object.keys(ACCOUNT_TESTS).filter(id => id !== 'factor' || page.value.hasFactor).map(id => ({ id, name: t['pilot_list_' + id], count: page.value.people.filter(ACCOUNT_TESTS[id]).length })).filter(({ id, count: n }) => n > 0 || id === 'all' || id === test.value))
const roleItems = computed(() => [{ value: 0, label: t.pilot_any_role }, ...page.value.roles.map(({ id, name }) => ({ value: id, label: name }))])
const found = computed(() => findAccounts(page.value.people, { test: test.value, role: role.value, term: term.value }, names.value))
const most = ref(STEP)
watch([test, role, term], () => { most.value = STEP })
const shown = computed(() => found.value.slice(0, most.value))
const seen = ({ came, away }) => !came ? t.pilot_seen_never : away === 0 ? t.pilot_seen_today : count(t, 'pilot_seen', away)
const initials = ({ name }) => name.split(/\s+/).map(word => word[0]).slice(0, 2).join('').toUpperCase()
const rolesOf = person => person.admin ? t.pilot_admin : person.roles.map(id => names.value[id]).join(', ') || t.pilot_no_role

// ---- several at once
const picked = ref([])
const chosen = computed(() => page.value.people.filter(({ id }) => picked.value.includes(id)))
const isPicked = id => picked.value.includes(id)
const pick = (id, on) => { picked.value = on ? [...picked.value, id] : picked.value.filter(other => other !== id) }
const allPicked = computed(() => found.value.length > 0 && found.value.every(({ id }) => isPicked(id)))
const pickAll = on => { picked.value = on ? found.value.map(({ id }) => id) : [] }
const states = computed(() => new Set(chosen.value.map(({ state: is }) => is)))
const rolesOpen = ref(false)
const who = people => people.length > 3 ? count(t, 'pilot_people', people.length) : people.map(({ name }) => name).join(', ')
// Oneself cannot be closed: the others of the selection still can
const change = async (people, act, more = {}) => {
  const list = ['off', 'trash'].includes(act) ? people.filter(({ id }) => id !== props.config.user.id) : people
  if (list.length === 0) return props.done(t.pilot_not_yourself, null, '')
  const key = act === 'factor' ? (more.on ? 'factor_on' : 'factor_off') : act
  const answer = await flow.changeAccounts(list.map(({ id }) => id), act, more)
  if (!answer) return
  picked.value = []
  rolesOpen.value = false
  props.done(fill(t['pilot_did_' + key], { who: who(list) }), answer.batch, answer.marked ? count(t, 'pilot_marked', answer.marked) : undefined)
}

// ---- one person, or somebody who arrives
const open = ref(0)
const person = computed(() => page.value.people.find(({ id }) => id === open.value))
const adding = ref(false)
const wish = () => {
  const asked = state.wish
  if (!asked) return
  state.wish = null
  if (asked.test) test.value = asked.test
  if (asked.person) open.value = asked.person
  if (asked.add) adding.value = true
}
watch(() => state.wish, wish)
onMounted(wish)
</script>

<template>
  <div class="space-y-5">
    <div class="flex flex-wrap gap-2" role="group" :aria-label="t.pilot_lists">
      <button v-for="entry in lists" :id="'list-' + entry.id" :key="entry.id" type="button" class="min-h-11 rounded-full border px-4 flex items-center gap-2 font-medium cursor-pointer" :class="test === entry.id ? 'bg-primary border-primary text-inverted' : 'bg-default border-accented hover:border-primary text-highlighted'" :aria-pressed="test === entry.id" @click="test = entry.id">{{ entry.name }}<span class="tabular-nums" :class="test !== entry.id && 'text-muted'">{{ entry.count }}</span></button>
    </div>
    <div class="flex flex-wrap gap-3">
      <UInput id="page-search" v-model="term" size="xl" icon="i-lucide-search" :placeholder="t.pilot_find_person" :aria-label="t.pilot_find_person" class="flex-1 min-w-56" />
      <USelectMenu id="list-role" v-model="role" value-key="value" :items="roleItems" size="xl" class="w-56 max-sm:flex-1" :aria-label="t.pilot_role" :search-input="{ placeholder: t.pilot_find_role }" />
      <UButton id="add-person" size="xl" icon="i-lucide-user-plus" @click="adding = true">{{ t.pilot_add_person }}</UButton>
    </div>

    <section class="rounded-2xl border border-default bg-default overflow-clip" :aria-label="t.pilot_topic_accounts">
      <div class="sticky top-0 z-10 border-b border-default px-4 py-2 min-h-14 flex flex-wrap items-center gap-2" :class="chosen.length ? 'bg-[color-mix(in_oklab,var(--ui-primary)_12%,var(--ui-bg))]' : 'bg-default'">
        <UCheckbox id="pick-all" :model-value="allPicked ? true : chosen.length ? 'indeterminate' : false" size="xl" class="py-2 me-2" :label="chosen.length ? count(t, 'pilot_picked', chosen.length) : count(t, 'pilot_people', found.length)" :ui="{ label: 'cursor-pointer', base: 'cursor-pointer' }" @update:model-value="on => pickAll(on === true)" />
        <template v-if="chosen.length">
          <UPopover v-if="states.has('open') || states.has('off')" v-model:open="rolesOpen">
            <UButton id="many-roles" size="lg" color="neutral" variant="outline" icon="i-lucide-id-card" trailing-icon="i-lucide-chevron-down">{{ t.pilot_roles }}</UButton>
            <template #content><div class="p-4 w-80"><RolePicker :texts="t" :roles="page.roles" :people="chosen" :busy="state.busy !== ''" @apply="more => change(chosen, 'roles', more)" /></div></template>
          </UPopover>
          <UButton v-if="page.hasFactor && states.has('open')" id="many-factor" size="lg" color="neutral" variant="outline" icon="i-lucide-smartphone" :disabled="state.busy !== ''" @click="change(chosen, 'factor', { on: true })">{{ t.pilot_ask_factor }}</UButton>
          <UButton v-if="chosen.some(({ locked }) => locked)" id="many-unlock" size="lg" color="neutral" variant="outline" icon="i-lucide-lock-open" :disabled="state.busy !== ''" @click="change(chosen.filter(({ locked }) => locked), 'unlock')">{{ t.pilot_unlock }}</UButton>
          <UButton v-if="states.has('open')" id="many-off" size="lg" color="neutral" variant="outline" icon="i-lucide-moon" :disabled="state.busy !== ''" @click="change(chosen.filter(({ state: is }) => is === 'open'), 'off')">{{ t.pilot_turn_off }}</UButton>
          <UButton v-if="states.has('off') || states.has('trash')" id="many-open" size="lg" color="neutral" variant="outline" icon="i-lucide-undo-2" :disabled="state.busy !== ''" @click="change(chosen.filter(({ state: is }) => is !== 'open'), 'open')">{{ t.pilot_turn_on }}</UButton>
          <UButton v-if="states.has('open') || states.has('off')" id="many-trash" size="lg" color="neutral" variant="outline" icon="i-lucide-trash-2" :disabled="state.busy !== ''" @click="change(chosen.filter(({ state: is }) => is !== 'trash'), 'trash')">{{ t.pilot_to_trash }}</UButton>
        </template>
      </div>
      <ul id="people" class="divide-y divide-default">
        <li v-for="entry in shown" :key="entry.id" class="flex items-center ps-2" :class="isPicked(entry.id) ? 'bg-(--tint)' : 'hover:bg-elevated'">
          <UCheckbox :id="'pick-' + entry.id" :model-value="isPicked(entry.id)" size="xl" :aria-label="fill(t.pilot_pick, { who: entry.name })" class="p-2" :ui="{ base: 'cursor-pointer' }" @update:model-value="on => pick(entry.id, on)" />
          <button :id="'person-' + entry.id" type="button" class="flex-1 min-w-0 py-2.5 pe-4 flex items-center gap-3 text-start cursor-pointer" @click="open = entry.id">
            <span class="grid place-items-center size-10 shrink-0 rounded-full bg-(--tint) text-primary font-bold text-sm" :class="entry.state !== 'open' && 'opacity-50'" aria-hidden="true">{{ initials(entry) }}</span>
            <span class="flex-1 min-w-0 @3xl:grid @3xl:grid-cols-[13rem_minmax(0,1fr)_minmax(0,1fr)] items-center gap-x-4">
              <span class="block font-semibold text-highlighted truncate">{{ entry.name }}</span>
              <span class="block text-muted @3xl:line-clamp-2">{{ rolesOf(entry) }}</span>
              <span class="flex flex-wrap gap-1.5 @max-3xl:mt-1"><UBadge v-for="sign in accountSigns(entry, page.hasFactor)" :key="sign.id" :color="sign.color" variant="soft" size="lg">{{ sign.id === 'asleep' ? count(t, 'pilot_sign_asleep', entry.away) : t['pilot_sign_' + sign.id] }}</UBadge></span>
            </span>
            <span class="text-sm text-muted text-end w-36 @max-2xl:hidden">{{ seen(entry) }}</span>
            <UIcon name="i-lucide-chevron-right" class="size-5 text-muted shrink-0" />
          </button>
        </li>
        <li v-if="!found.length" class="p-8 text-center text-muted">{{ t.pilot_nobody }}</li>
        <li v-if="found.length > most"><button id="more-people" type="button" class="w-full min-h-12 px-5 text-start font-medium text-primary cursor-pointer hover:bg-elevated" @click="most += STEP * 4">{{ fill(t.pilot_see_all, { n: found.length - most }) }}</button></li>
      </ul>
    </section>
    <Rules view="accounts" :config="config" :state="state" :flow="flow" :done="done" />

    <Person v-if="person" :key="person.id" :config="config" :state="state" :flow="flow" :person="person" :names="names" :seen="seen(person)" :change="change" :done="done" @close="open = 0" />
    <UModal v-model:open="adding" :description="t.pilot_add_help">
      <template #title><DialogTitle icon="i-lucide-user-plus">{{ t.pilot_add_person }}</DialogTitle></template>
      <template #body><Arrival :config="config" :state="state" :flow="flow" :done="done" @close="adding = false" /></template>
    </UModal>
  </div>
</template>
