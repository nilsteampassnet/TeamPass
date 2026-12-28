<script setup>
// Accounts thrown away: brought back, or erased for good with what only they could read.
import { computed, ref } from 'vue'
import DialogTitle from '../frame/DialogTitle.vue'
import { fill } from './flow.js'
import { count } from './pages.js'
import { daysInTrash } from './people.js'
import Knob from './Knob.vue'

const props = defineProps({
  config: { type: Object, required: true },
  state: { type: Object, required: true },
  flow: { type: Object, required: true },
  page: { type: Object, required: true },
  change: { type: Function, required: true },
  done: { type: Function, required: true }
})
const { state, flow } = props
const t = props.config.texts
const language = document.documentElement.lang || undefined
const now = props.config.serverTime

const people = computed(() => props.page.people.filter(({ state: is }) => is === 'trash').map(person => ({ ...person, days: daysInTrash(person, now) })).sort((one, other) => other.days - one.days))
const delay = ref(90)
const old = computed(() => people.value.filter(({ days }) => days > delay.value))

const picked = ref(new Set())
const chosen = computed(() => people.value.filter(({ id }) => picked.value.has(id)))
const pick = (list, on) => {
  const next = new Set(picked.value)
  for (const { id } of list) next[on ? 'add' : 'delete'](id)
  picked.value = next
}

// ---- for good
const erasing = ref([])
const typed = ref('')
const isErasing = computed({ get: () => erasing.value.length > 0, set: on => { if (!on) erasing.value = [] } })
const start = list => {
  typed.value = ''
  erasing.value = list
}
const isSure = computed(() => typed.value.trim().toUpperCase() === t.pilot_erase_word.toUpperCase())
const erase = async () => {
  const answer = await flow.askFormer('purge_users_batch', { days_retention: delay.value, user_ids: erasing.value.map(({ id }) => id) }, {}, 'sources/users.queries.php')
  if (!answer) return
  erasing.value = []
  picked.value = new Set()
  props.done(count(t, 'pilot_did_erase', answer.purged_count), null, (answer.errors ?? []).join('\n'))
}
</script>

<template>
  <div class="space-y-5">
    <p v-if="!people.length" id="no-trash" class="rounded-2xl border border-default bg-default p-10 text-center">{{ t.pilot_accounts_trash_empty }}</p>
    <template v-else>
      <section class="rounded-2xl border border-default bg-default px-5 py-4 flex flex-wrap items-center gap-3">
        <p class="flex-1 basis-72 text-lg text-highlighted">{{ count(t, 'pilot_trash_older', old.length) }} <Knob id="trash-delay" v-model="delay" :texts="t" :label="t.pilot_trash_delay" :choices="[30, 90, 180, 365].map(id => ({ id, name: count(t, 'pilot_days', id) }))" /></p>
        <UButton v-if="old.length" id="erase-old" size="xl" color="error" variant="outline" icon="i-lucide-trash-2" @click="start(old)">{{ count(t, 'pilot_erase_accounts', old.length) }}</UButton>
      </section>
      <section class="rounded-2xl border border-default bg-default overflow-clip">
        <div class="sticky top-0 z-10 flex flex-wrap items-center gap-2 px-5 py-2 min-h-14 border-b border-default" :class="chosen.length ? 'bg-[color-mix(in_oklab,var(--ui-primary)_12%,var(--ui-bg))]' : 'bg-default'">
          <UCheckbox id="pick-trash" :model-value="chosen.length === people.length ? true : chosen.length ? 'indeterminate' : false" size="xl" class="py-2 me-2" :label="chosen.length ? count(t, 'pilot_picked', chosen.length) : count(t, 'pilot_people', people.length)" @update:model-value="on => pick(people, on === true)" />
          <template v-if="chosen.length">
            <UButton id="restore-many" size="lg" color="neutral" variant="outline" icon="i-lucide-undo-2" :disabled="state.busy !== ''" @click="change(chosen, 'open')">{{ t.pilot_restore }}</UButton>
            <UButton id="erase-many" size="lg" color="error" variant="outline" icon="i-lucide-trash-2" @click="start(chosen)">{{ t.pilot_erase }}</UButton>
          </template>
        </div>
        <ul id="trashed" class="divide-y divide-default">
          <li v-for="person in people" :key="person.id" class="flex flex-wrap items-center gap-x-4 gap-y-2 px-5 py-2">
            <UCheckbox :id="'trash-' + person.id" :model-value="picked.has(person.id)" size="xl" class="flex-1 basis-60 min-w-0" :label="person.name" :description="[person.login, person.mail].filter(Boolean).join(', ')" :ui="{ description: 'break-words' }" @update:model-value="on => pick([person], on === true)" />
            <span class="basis-44"><span class="block" :class="person.days > delay ? 'font-semibold text-warning' : 'text-highlighted'">{{ count(t, 'pilot_trash_since', person.days) }}</span><span class="block text-sm text-muted">{{ new Date(person.left * 1000).toLocaleDateString(language, { dateStyle: 'medium' }) }}</span></span>
            <UButton size="lg" color="neutral" variant="outline" icon="i-lucide-undo-2" :disabled="state.busy !== ''" @click="change([person], 'open')">{{ t.pilot_restore }}</UButton>
            <UButton size="lg" color="error" variant="ghost" icon="i-lucide-trash-2" :aria-label="fill(t.pilot_erase_who, { who: person.name })" :title="fill(t.pilot_erase_who, { who: person.name })" @click="start([person])" />
          </li>
        </ul>
      </section>
    </template>
    <UModal v-model:open="isErasing" :description="t.pilot_erase_help">
      <template #title><DialogTitle icon="i-lucide-trash-2" tone="error">{{ count(t, 'pilot_erase_accounts', erasing.length) }}</DialogTitle></template>
      <template #body>
        <form class="space-y-5" @submit.prevent="isSure && erase()">
          <p class="text-highlighted">{{ erasing.length > 6 ? count(t, 'pilot_people', erasing.length) : erasing.map(({ name }) => name).join(', ') }}. {{ t.pilot_erase_what }}</p>
          <UFormField :label="fill(t.pilot_erase_type, { word: t.pilot_erase_word })"><UInput id="erase-word" v-model="typed" size="xl" class="w-full" autocomplete="off" /></UFormField>
          <div class="flex flex-wrap gap-2"><UButton id="do-erase" type="submit" size="xl" color="error" icon="i-lucide-trash-2" :disabled="!isSure" :loading="state.busy !== ''">{{ t.pilot_erase }}</UButton><UButton size="xl" color="neutral" variant="ghost" @click="erasing = []">{{ t.pilot_draft_cancel }}</UButton></div>
        </form>
      </template>
    </UModal>
  </div>
</template>
