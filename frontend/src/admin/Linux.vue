<script setup>
// Passwords of the Linux accounts: an administrator settles, the people named here act.
import { computed, ref } from 'vue'
import Box from './Box.vue'
import Fields from './Fields.vue'
import Former from './Former.vue'
import Rotations from './Rotations.vue'
import Rules from './Rules.vue'
import { fill } from './flow.js'
import { changedFields, count, fieldsOf, plain } from './pages.js'
import SearchInput from '../frame/SearchInput.vue'

const props = defineProps({
  config: { type: Object, required: true },
  state: { type: Object, required: true },
  flow: { type: Object, required: true },
  done: { type: Function, required: true }
})
const { state, flow } = props
const t = props.config.texts
const VIEW = 'linux'
const language = document.documentElement.lang || undefined
const when = seconds => new Date(seconds * 1000).toLocaleString(language, { dateStyle: 'medium', timeStyle: 'short' })

const page = computed(() => state.pages[VIEW])
const STATES_OF = { active: ['i-lucide-check', 'text-success'], disabled: ['i-lucide-pause', 'text-muted'], error: ['i-lucide-triangle-alert', 'text-error'], unreachable: ['i-lucide-x', 'text-error'] }

const term = ref('')
const crew = computed(() => page.value.people.filter(({ on }) => on))
// Without a search, only the ones who can: everybody else is found by name
const found = computed(() => term.value.trim() === '' ? crew.value : page.value.people.filter(({ name }) => plain(name).includes(plain(term.value.trim()))).slice(0, 20))
const turn = async (person, on) => {
  const answer = await flow.changeAccounts([person.id], 'lapr', { on })
  if (answer) props.done(fill(on ? t.pilot_did_lapr_on : t.pilot_did_lapr_off, { who: person.name }), answer.batch)
}

const draft = computed({ get: () => state.fields[VIEW], set: value => { state.fields[VIEW] = value } })
const changed = computed(() => changedFields(fieldsOf(page.value), draft.value))
const save = async () => {
  const answer = await flow.writeFields(VIEW, changed.value)
  if (answer) props.done(t.pilot_fields_saved, answer.batch)
}
</script>

<template>
  <div class="space-y-5">
    <Box :title="t.pilot_hosts" :note="page.hosts.length ? count(t, 'pilot_hosts_accounts', page.hosts.reduce((sum, { accounts }) => sum + accounts, 0)) : ''">
      <p v-if="!page.hosts.length" id="no-host">{{ page.on ? t.pilot_hosts_none : t.pilot_hosts_off }}</p>
      <ul v-else id="hosts" class="grid grid-cols-1 @2xl:grid-cols-2 @5xl:grid-cols-4 gap-3">
        <li v-for="host in page.hosts" :key="host.id" class="rounded-xl bg-(--tint) p-4 min-w-0">
          <p class="flex items-center gap-2 font-semibold text-highlighted"><UIcon name="i-lucide-server" class="size-5 shrink-0 text-primary" /><span class="flex-1 truncate">{{ host.name }}</span><UIcon :name="STATES_OF[host.state][0]" class="size-5 shrink-0" :class="STATES_OF[host.state][1]" role="img" :aria-label="t['pilot_host_' + host.state]" :title="t['pilot_host_' + host.state]" /></p>
          <p class="text-sm text-muted break-all">{{ host.address }}</p>
          <p class="mt-2">{{ count(t, 'pilot_hosts_accounts', host.accounts) }}<template v-if="host.next">{{ fill(t.pilot_host_next, { at: when(host.next) }) }}</template></p>
          <p v-if="host.failed" class="text-error">{{ count(t, 'pilot_host_failed', host.failed) }}</p>
          <p v-if="host.why && host.state !== 'active'" class="text-sm break-words">{{ host.why }}</p>
        </li>
      </ul>
    </Box>
    <Rotations v-if="page.oldest" :texts="t" :flow="flow" :today="page.today" :oldest="page.oldest" />
    <div class="grid grid-cols-1 @4xl:grid-cols-[minmax(0,1.5fr)_minmax(0,1fr)] gap-5 items-start">
      <div class="space-y-5 min-w-0">
        <Rules :view="VIEW" :config="config" :state="state" :flow="flow" :done="done" />
        <Box :title="t.pilot_linux_fields"><Fields v-model="draft" :texts="t" :fields="page.fields.linux" :changed="Object.keys(changed).length > 0" :busy="state.busy === 'pilot_fields'" @save="save" @cancel="draft = {}" /></Box>
      </div>
      <Box :title="t.pilot_crew">
        <p class="text-sm text-muted">{{ t.pilot_crew_help }}</p>
        <SearchInput id="page-search" v-model="term" size="lg" class="mt-3 w-full" :placeholder="t.pilot_crew_find" :clear-label="t.vault_clear_search" :aria-label="t.pilot_crew_find" />
        <ul id="crew" class="mt-1 divide-y divide-default"><li v-for="person in found" :key="person.id" class="py-3"><USwitch :id="'crew-' + person.id" :model-value="person.on" size="lg" :label="person.name" :ui="{ label: 'cursor-pointer' }" :disabled="state.busy !== ''" @update:model-value="on => turn(person, on)" /></li></ul>
        <p v-if="!found.length" class="py-3 text-muted">{{ term.trim() ? t.pilot_nobody : t.pilot_crew_none }}</p>
      </Box>
    </div>
    <Former page="admin_lapr" :name="t.pilot_former_lapr">{{ t.pilot_former_lapr_help }}</Former>
  </div>
</template>
