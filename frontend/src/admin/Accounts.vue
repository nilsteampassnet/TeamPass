<script setup>
// The accounts: found by what is wrong with them, changed one by one or together, compared with the directory.
import { computed, nextTick, onMounted, ref, watch } from 'vue'
import AccountRecord from './AccountRecord.vue'
import AccountsTrash from './AccountsTrash.vue'
import Arrival from './Arrival.vue'
import CopyRights from './CopyRights.vue'
import DirectoryCheck from './DirectoryCheck.vue'
import PinnedList from './PinnedList.vue'
import RolePicker from './RolePicker.vue'
import Rules from './Rules.vue'
import DialogTitle from '../frame/DialogTitle.vue'
import { fill } from './flow.js'
import { ACCOUNT_TESTS, accountSigns, count, findAccounts } from './pages.js'
import { capital, isAsleep } from './people.js'
import SearchInput from '../frame/SearchInput.vue'

const props = defineProps({
  config: { type: Object, required: true },
  state: { type: Object, required: true },
  flow: { type: Object, required: true },
  done: { type: Function, required: true }
})
const { state, flow } = props
const t = props.config.texts
const STEP = 50
const language = document.documentElement.lang || undefined

const page = computed(() => state.pages.accounts)
const can = computed(() => page.value.can)
const names = computed(() => Object.fromEntries(page.value.roles.map(({ id, name }) => [id, name])))

// Folders and rights are long to send: read when somebody is opened
const access = ref(null)
let isAsking = false
const readAccess = async () => {
  if (access.value || isAsking) return
  isAsking = true
  access.value = await flow.readAccess()
  isAsking = false
}

// ---- what is written on a record is not lost by a click
const free = () => {
  if (!state.writing) return true
  props.done(t.pilot_finish_first, null, '')
  return false
}
const view = ref('people')
const trashed = computed(() => page.value.people.filter(ACCOUNT_TESTS.trash).length)
const views = computed(() => [
  { id: 'people', name: t.pilot_view_people, icon: 'i-lucide-users' },
  can.value.origin && (page.value.directory.ldap || page.value.directory.oauth) && { id: 'directory', name: t.pilot_view_directory, icon: 'i-lucide-book-user' },
  can.value.trash && { id: 'trash', name: t.pilot_view_trash, icon: 'i-lucide-trash-2', count: trashed.value }
].filter(Boolean))
const see = id => {
  if (!free()) return
  view.value = id
  open.value = 0
}

// ---- list
const test = ref('all')
const role = ref(0)
const kind = ref('all')
const term = ref('')
const since = ref('30')
const lists = computed(() => Object.keys(ACCOUNT_TESTS).filter(id => id !== 'trash' && (id !== 'factor' || page.value.hasFactor)).map(id => ({ id, name: t['pilot_list_' + id], count: page.value.people.filter(ACCOUNT_TESTS[id]).length })).filter(({ id, count: n }) => n > 0 || id === 'all' || id === test.value))
const delays = ['30', '90', '180', '365', 'never'].map(id => ({ value: id, label: id === 'never' ? t.pilot_seen_never : count(t, 'pilot_asleep_since', Number(id)) }))
const roleItems = computed(() => [{ value: 0, label: t.pilot_any_role }, ...page.value.roles.map(({ id, name }) => ({ value: id, label: name }))])
const kindItems = computed(() => [{ value: 'all', label: t.pilot_any_kind }, ...['admin', 'hr', 'manager', 'user', 'reader'].filter(id => page.value.people.some(person => person.kind === id)).map(id => ({ value: id, label: capital(t['pilot_kind_' + id]) }))])
const asleep = computed(() => test.value === 'asleep' && since.value !== '30')
const found = computed(() => findAccounts(page.value.people, { test: asleep.value ? 'all' : test.value, role: role.value, kind: kind.value === 'all' ? '' : kind.value, term: term.value }, names.value).filter(person => !asleep.value || isAsleep(person, since.value)))
const most = ref(STEP)
watch([test, role, kind, term, since], () => {
  most.value = STEP
  picked.value = new Set()
})
const shown = computed(() => found.value.slice(0, most.value))
const seen = ({ came, away }) => !came ? t.pilot_seen_never : away === 0 ? t.pilot_seen_today : count(t, 'pilot_seen', away)
const initials = ({ name }) => name.split(/\s+/).filter(Boolean).map(word => word[0]).slice(0, 2).join('').toUpperCase()
const rolesOf = person => person.admin ? t.pilot_admin : person.roles.map(id => names.value[id]).join(', ') || t.pilot_no_role
const managed = ({ by }) => by === 0 ? t.pilot_by_admins : names.value[by] ?? '#' + by
const day = seconds => seconds ? new Date(seconds * 1000).toLocaleDateString(language, { dateStyle: 'medium' }) : t.pilot_unknown
const wide = ref(false)
const mailless = computed(() => page.value.people.filter(({ state: is, mail }) => is === 'open' && !mail).length)

// ---- several at once
const picked = ref(new Set())
const chosen = computed(() => page.value.people.filter(({ id }) => picked.value.has(id)))
const pick = (people, on) => {
  const next = new Set(picked.value)
  for (const { id } of people) next[on ? 'add' : 'delete'](id)
  picked.value = next
}
const allPicked = computed(() => found.value.length > 0 && found.value.every(({ id }) => picked.value.has(id)))
const states = computed(() => new Set(chosen.value.map(({ state: is }) => is)))
const rolesOpen = ref(false)
const copying = ref(false)
const startCopy = () => {
  readAccess()
  copying.value = true
}
const givable = computed(() => page.value.roles.filter(({ id }) => page.value.givable.includes(id)))
const who = people => people.length > 3 ? count(t, 'pilot_people', people.length) : people.map(({ name }) => name).join(', ')
// Oneself cannot be closed: the others of the selection still can
const change = async (people, act, more = {}) => {
  const list = ['off', 'trash'].includes(act) ? people.filter(({ id }) => id !== props.config.user.id) : people
  if (list.length === 0) return props.done(t.pilot_not_yourself, null, '')
  const key = act === 'factor' ? (more.on ? 'factor_on' : 'factor_off') : act === 'api' ? (more.on ? 'api_on' : 'api_off') : act
  const answer = await flow.changeAccounts(list.map(({ id }) => id), act, more)
  if (!answer) return
  picked.value = new Set()
  rolesOpen.value = false
  props.done(fill(t['pilot_did_' + key], { who: who(list) }), answer.batch, answer.marked ? count(t, 'pilot_marked', answer.marked) : answer.batch ? undefined : '')
}

// ---- one person, or somebody who arrives
const open = ref(0)
const tab = ref('access')
const person = computed(() => page.value.people.find(({ id, state: is }) => id === open.value && is !== 'trash'))
const show = async (id, wished) => {
  if (id === open.value || !free()) return
  readAccess()
  view.value = 'people'
  if (wished) tab.value = wished
  open.value = id
  await nextTick()
  document.getElementById('record-name')?.focus({ preventScroll: true })
}
const back = async () => {
  if (!free()) return
  const id = open.value
  open.value = 0
  tab.value = 'access'
  await nextTick()
  document.getElementById('person-' + id)?.focus()
}
const adding = ref(false)
const add = () => {
  readAccess()
  adding.value = true
}
const wish = () => {
  const asked = state.wish
  if (!asked) return
  state.wish = null
  if (asked.test === 'trash') see(can.value.trash ? 'trash' : 'people')
  else if (asked.test) test.value = asked.test
  if (asked.person) show(asked.person, asked.leave ? 'leave' : undefined)
  if (asked.add) add()
}
watch(() => state.wish, wish)
onMounted(wish)
</script>

<template>
  <div class="space-y-5">
    <div v-if="views.length > 1" id="views" class="flex gap-1 border-b border-default overflow-x-auto" role="group" :aria-label="t.pilot_topic_accounts">
      <button v-for="entry in views" :id="'view-' + entry.id" :key="entry.id" type="button" :aria-pressed="view === entry.id" class="min-h-12 px-4 flex items-center gap-2 border-b-3 text-lg font-semibold whitespace-nowrap cursor-pointer" :class="view === entry.id ? 'border-primary text-primary' : 'border-transparent text-muted hover:text-highlighted'" @click="see(entry.id)"><UIcon :name="entry.icon" class="size-5" />{{ entry.name }}<span v-if="entry.count" class="tabular-nums font-normal">{{ entry.count }}</span></button>
    </div>

    <DirectoryCheck v-if="view === 'directory'" :config="config" :state="state" :flow="flow" :page="page" :names="names" :done="done" @leave="id => show(id, 'leave')" />
    <AccountsTrash v-else-if="view === 'trash'" :config="config" :state="state" :flow="flow" :page="page" :change="change" :done="done" />

    <div v-else-if="person" class="grid @4xl:grid-cols-[17rem_minmax(0,1fr)] gap-5 items-start">
      <nav class="@max-4xl:hidden sticky top-0 rounded-2xl border border-default bg-default overflow-clip" :aria-label="t.pilot_topic_accounts">
        <div class="p-3 space-y-2 border-b border-default"><UButton id="back-all" icon="i-lucide-chevron-left" size="lg" color="neutral" variant="ghost" @click="back">{{ t.pilot_all_accounts }}</UButton><SearchInput id="page-search" v-model="term" size="lg" class="w-full" :placeholder="t.pilot_find_person" :clear-label="t.vault_clear_search" :aria-label="t.pilot_find_person" /></div>
        <ul id="rail" class="max-h-[calc(100dvh-15rem)] overflow-y-auto p-1.5">
          <li v-for="entry in shown" :key="entry.id"><button type="button" class="w-full min-h-12 px-3 py-1.5 rounded-lg text-start cursor-pointer" :class="entry.id === open ? 'bg-(--tint)' : 'hover:bg-elevated'" :aria-current="entry.id === open ? 'true' : undefined" @click="show(entry.id)"><span class="block font-medium text-highlighted truncate">{{ entry.name }}</span><span class="block text-sm truncate" :class="entry.locked ? 'text-error' : 'text-muted'">{{ entry.locked ? t.pilot_sign_locked : rolesOf(entry) }}</span></button></li>
          <li v-if="found.length > most"><button type="button" class="w-full min-h-12 px-3 text-start font-medium text-primary cursor-pointer" @click="most += STEP * 4">{{ fill(t.pilot_see_all, { n: found.length - most }) }}</button></li>
        </ul>
      </nav>
      <AccountRecord :key="person.id" v-model:tab="tab" :config="config" :state="state" :flow="flow" :page="page" :person="person" :names="names" :access="access" :seen="seen(person)" :initials="initials(person)" :change="change" :done="done" @back="back" />
    </div>

    <template v-else>
      <PinnedList :asked="[test, since, kind, role, term]" bar-class="bg-muted pb-4 space-y-4">
        <template #bar>
          <div class="flex flex-wrap gap-2" role="group" :aria-label="t.pilot_lists">
            <button v-for="entry in lists" :id="'list-' + entry.id" :key="entry.id" type="button" class="min-h-11 rounded-full border px-4 flex items-center gap-2 font-medium cursor-pointer" :class="test === entry.id ? 'bg-primary border-primary text-inverted' : 'bg-default border-accented hover:border-primary text-highlighted'" :aria-pressed="test === entry.id" @click="test = entry.id">{{ entry.name }}<span class="tabular-nums" :class="test !== entry.id && 'text-muted'">{{ entry.count }}</span></button>
          </div>
          <div class="flex flex-wrap gap-3">
            <SearchInput id="page-search" v-model="term" size="xl" :placeholder="t.pilot_find_person" :clear-label="t.vault_clear_search" :aria-label="t.pilot_find_person" class="flex-1 min-w-56" />
            <USelect v-if="test === 'asleep'" id="list-since" v-model="since" :items="delays" size="xl" class="w-56 max-sm:flex-1" :aria-label="t.pilot_list_asleep" />
            <USelect id="list-kind" v-model="kind" :items="kindItems" size="xl" class="w-48 max-sm:flex-1" :aria-label="t.pilot_kind" />
            <USelectMenu id="list-role" v-model="role" value-key="value" :items="roleItems" size="xl" class="w-52 max-sm:flex-1" :aria-label="t.pilot_role" :search-input="{ placeholder: t.pilot_find_role }" />
            <UButton v-if="!page.readOnly" id="add-person" size="xl" icon="i-lucide-user-plus" @click="add">{{ t.pilot_add_person }}</UButton>
          </div>
        </template>
        <p v-if="mailless" id="mailless" class="mb-5 flex items-center gap-3 rounded-xl bg-warning/12 px-4 py-3 text-highlighted"><UIcon name="i-lucide-mail-x" class="size-5 shrink-0" />{{ count(t, 'pilot_mailless', mailless) }}</p>

        <section class="rounded-2xl border border-default bg-default overflow-clip" :aria-label="t.pilot_topic_accounts">
          <div class="sticky top-(--pinned) z-10 border-b border-default px-4 py-2 min-h-14 flex flex-wrap items-center gap-2" :class="chosen.length ? 'bg-[color-mix(in_oklab,var(--ui-primary)_12%,var(--ui-bg))]' : 'bg-default'">
            <UCheckbox id="pick-all" :model-value="allPicked ? true : chosen.length ? 'indeterminate' : false" size="xl" class="py-2 me-2" :label="chosen.length ? count(t, 'pilot_picked', chosen.length) : count(t, 'pilot_people', found.length)" :ui="{ label: 'cursor-pointer', base: 'cursor-pointer' }" @update:model-value="on => pick(on === true ? found : chosen, on === true)" />
            <template v-if="chosen.length && !page.readOnly">
              <UPopover v-model:open="rolesOpen">
                <UButton id="many-roles" size="lg" color="neutral" variant="outline" icon="i-lucide-id-card" trailing-icon="i-lucide-chevron-down">{{ t.pilot_roles }}</UButton>
                <template #content><div class="p-4 w-80"><RolePicker :texts="t" :roles="givable" :people="chosen" :busy="state.busy !== ''" @apply="more => change(chosen, 'roles', more)" /></div></template>
              </UPopover>
              <UButton id="many-copy" size="lg" color="neutral" variant="outline" icon="i-lucide-copy" @click="startCopy">{{ t.pilot_copy_rights }}</UButton>
              <UButton v-if="page.hasFactor && states.has('open')" id="many-factor" size="lg" color="neutral" variant="outline" icon="i-lucide-smartphone" :disabled="state.busy !== ''" @click="change(chosen, 'factor', { on: true })">{{ t.pilot_ask_factor }}</UButton>
              <UButton v-if="chosen.some(({ locked }) => locked)" id="many-unlock" size="lg" color="neutral" variant="outline" icon="i-lucide-lock-open" :disabled="state.busy !== ''" @click="change(chosen.filter(({ locked }) => locked), 'unlock')">{{ t.pilot_unlock }}</UButton>
              <UButton v-if="can.close && states.has('open')" id="many-off" size="lg" color="neutral" variant="outline" icon="i-lucide-moon" :disabled="state.busy !== ''" @click="change(chosen.filter(({ state: is }) => is === 'open'), 'off')">{{ t.pilot_turn_off }}</UButton>
              <UButton v-if="can.close && states.has('off')" id="many-open" size="lg" color="neutral" variant="outline" icon="i-lucide-undo-2" :disabled="state.busy !== ''" @click="change(chosen.filter(({ state: is }) => is === 'off'), 'open')">{{ t.pilot_turn_on }}</UButton>
              <UButton id="many-trash" size="lg" color="neutral" variant="outline" icon="i-lucide-trash-2" :disabled="state.busy !== ''" @click="change(chosen, 'trash')">{{ t.pilot_to_trash }}</UButton>
            </template>
            <template v-else>
              <span class="flex-1" />
              <USwitch id="wide" v-model="wide" :label="t.pilot_more_columns" class="@max-4xl:hidden" />
            </template>
          </div>
          <ul id="people" class="divide-y divide-default">
            <li v-for="entry in shown" :key="entry.id" class="flex items-center ps-2" :class="picked.has(entry.id) ? 'bg-(--tint)' : 'hover:bg-elevated'">
              <UCheckbox :id="'pick-' + entry.id" :model-value="picked.has(entry.id)" size="xl" :aria-label="fill(t.pilot_pick, { who: entry.name })" class="p-2" :ui="{ base: 'cursor-pointer' }" @update:model-value="on => pick([entry], on === true)" />
              <button :id="'person-' + entry.id" type="button" class="flex-1 min-w-0 py-2.5 pe-4 flex items-center gap-3 text-start cursor-pointer" @click="show(entry.id)">
                <span class="grid place-items-center size-10 shrink-0 rounded-full bg-(--tint) text-primary font-bold text-sm" :class="entry.state !== 'open' && 'opacity-50'" aria-hidden="true">{{ initials(entry) }}</span>
                <span class="flex-1 min-w-0 @3xl:grid items-center gap-x-4" :class="wide ? '@3xl:grid-cols-[13rem_minmax(0,1fr)_minmax(0,1fr)_10rem_9rem]' : '@3xl:grid-cols-[13rem_minmax(0,1fr)_minmax(0,1fr)]'">
                  <span class="block min-w-0"><span class="block font-semibold text-highlighted truncate">{{ entry.name }}</span><span class="block text-sm text-muted truncate first-letter:uppercase">{{ t['pilot_kind_' + entry.kind] }}</span></span>
                  <span class="block min-w-0"><span class="block text-muted @3xl:line-clamp-2">{{ rolesOf(entry) }}</span><span class="block text-sm text-muted truncate @max-3xl:hidden">{{ fill(t.pilot_managed_by, { who: managed(entry) }) }}</span></span>
                  <span class="flex flex-wrap gap-1.5 @max-3xl:mt-1"><UBadge v-for="sign in accountSigns(entry, page.hasFactor)" :key="sign.id" :color="sign.color" variant="soft" size="lg">{{ sign.id === 'asleep' ? count(t, 'pilot_sign_asleep', entry.away) : t['pilot_sign_' + sign.id] }}</UBadge></span>
                  <template v-if="wide">
                    <span class="block text-sm @max-3xl:hidden"><span class="block text-muted">{{ t.pilot_created }}</span>{{ day(entry.created) }}</span>
                    <span class="block text-sm @max-3xl:hidden"><span class="block text-muted">{{ t.pilot_own }}</span>{{ entry.own ? t.pilot_yes : t.pilot_no }}</span>
                  </template>
                </span>
                <span class="text-sm text-muted text-end w-36 @max-2xl:hidden">{{ seen(entry) }}<span class="block">{{ entry.auth === 'local' ? '' : t['pilot_origin_' + entry.auth] ?? entry.auth }}</span><span v-if="wide" class="block">{{ entry.ip }}</span></span>
                <UIcon name="i-lucide-chevron-right" class="size-5 text-muted shrink-0" />
              </button>
            </li>
            <li v-if="!found.length" class="p-8 text-center text-muted">{{ t.pilot_nobody }}</li>
            <li v-if="found.length > most"><button id="more-people" type="button" class="w-full min-h-12 px-5 text-start font-medium text-primary cursor-pointer hover:bg-elevated" @click="most += STEP * 4">{{ fill(t.pilot_see_all, { n: found.length - most }) }}</button></li>
          </ul>
        </section>
      </PinnedList>
      <Rules v-if="page.rules.length" view="accounts" :config="config" :state="state" :flow="flow" :done="done" />
    </template>

    <USlideover v-model:open="adding" :description="t.pilot_add_help" :ui="{ content: 'max-w-2xl' }">
      <template #title><DialogTitle icon="i-lucide-user-plus">{{ t.pilot_add_person }}</DialogTitle></template>
      <template #body><Arrival :config="config" :state="state" :flow="flow" :access="access" :done="done" @close="adding = false" @directory="adding = false; see('directory')" /></template>
    </USlideover>
    <USlideover v-model:open="copying" :description="who(chosen)" :ui="{ content: 'max-w-2xl' }">
      <template #title><DialogTitle icon="i-lucide-copy">{{ t.pilot_copy_rights }}</DialogTitle></template>
      <template #body><CopyRights :config="config" :state="state" :flow="flow" :page="page" :names="names" :people="chosen" :access="access" :done="done" @close="copying = false" /></template>
    </USlideover>
  </div>
</template>
