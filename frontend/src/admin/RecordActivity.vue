<script setup>
// Record of somebody: what they did, from the site or through the API
import { computed, onMounted, reactive, ref, watch } from 'vue'
import LoadingBones from '../frame/LoadingBones.vue'
import Chips from './Chips.vue'
import PinnedList from './PinnedList.vue'
import { fill } from './flow.js'
import SearchInput from '../frame/SearchInput.vue'

const props = defineProps({
  config: { type: Object, required: true },
  flow: { type: Object, required: true },
  person: { type: Object, required: true }
})
const t = props.config.texts

const asked = reactive({ period: '30', from: '', to: '', activity: 'all', channel: 'all', term: '' })
const periods = [{ value: '30', label: t.pilot_period_30 }, { value: '7', label: t.pilot_period_7 }, { value: 'custom', label: t.pilot_period_custom }, { value: 'all', label: t.pilot_period_all }]
const channels = [{ value: 'all', label: t.pilot_channel_all }, { value: 'web', label: t.pilot_channel_web }, { value: 'api', label: 'API' }]
const kinds = [
  { id: 'all', name: t.pilot_activity_all }, { id: 'connections', name: t.pilot_activity_connections }, { id: 'views', name: t.pilot_activity_views },
  { id: 'changes', name: t.pilot_activity_changes }, { id: 'passwords', name: t.pilot_activity_passwords }, { id: 'admin', name: t.pilot_activity_admin }
]
const lines = ref(null)
const total = ref(0)
const reading = ref(false)
// Only the last question asked is answered
let turn = 0
const read = async (more = false) => {
  if (asked.period === 'custom' && !(asked.from && asked.to && asked.from <= asked.to)) return
  const mine = ++turn
  reading.value = true
  const blank = value => value === 'all' ? '' : value
  const answer = await props.flow.readActivity(props.person.id, { ...asked, activity: blank(asked.activity), channel: blank(asked.channel), start: more ? lines.value.length : 0 })
  if (mine !== turn) return
  reading.value = false
  if (!answer) return
  lines.value = more ? [...lines.value, ...answer.lines] : answer.lines
  total.value = answer.total
}
onMounted(() => read())
watch(() => [asked.period, asked.from, asked.to, asked.activity, asked.channel], () => read())
let wait = 0
watch(() => asked.term, () => {
  clearTimeout(wait)
  wait = setTimeout(read, 350)
})
// The server writes the date before the hour
const days = computed(() => (lines.value ?? []).reduce((list, line) => {
  const [day, ...hour] = line.at.split(' ')
  if (list.at(-1)?.day !== day) list.push({ day, lines: [] })
  list.at(-1).lines.push({ ...line, hour: hour.join(' ') })
  return list
}, []))
</script>

<template>
  <PinnedList :asked="asked" bar-class="bg-muted pb-4 space-y-4">
    <template #bar>
      <div class="flex flex-wrap gap-3">
        <SearchInput id="find-activity" v-model="asked.term" size="xl" class="flex-1 min-w-52" :placeholder="t.pilot_find_activity" :clear-label="t.vault_clear_search" :aria-label="t.pilot_find_activity" />
        <USelect id="activity-period" v-model="asked.period" :items="periods" size="xl" class="w-48" :aria-label="t.pilot_period" />
        <USelect id="activity-channel" v-model="asked.channel" :items="channels" size="xl" class="w-40" :aria-label="t.pilot_channel" />
      </div>
      <div v-if="asked.period === 'custom'" class="flex flex-wrap gap-3">
        <UFormField :label="t.pilot_from"><UInput id="activity-from" v-model="asked.from" type="date" size="xl" /></UFormField>
        <UFormField :label="t.pilot_to"><UInput id="activity-to" v-model="asked.to" type="date" size="xl" /></UFormField>
      </div>
      <Chips v-model="asked.activity" prefix="activity" :label="t.pilot_activity" :items="kinds" />
    </template>
    <LoadingBones v-if="lines === null" class="rounded-2xl border border-default bg-default overflow-hidden" :label="t.loading" />
    <p v-else-if="!lines.length" id="no-activity" class="rounded-2xl border border-default bg-default p-8 text-center">{{ t.pilot_activity_none }}</p>
    <div v-else id="activity" class="space-y-4" :class="reading && 'opacity-60'" :aria-busy="reading">
      <section v-for="day in days" :key="day.day" class="rounded-2xl border border-default bg-default overflow-clip">
        <h3 class="sticky top-(--pinned) z-10 bg-elevated px-5 py-2.5 font-semibold text-highlighted">{{ day.day }}</h3>
        <ul class="divide-y divide-default">
          <li v-for="(line, index) in day.lines" :key="index" class="flex flex-wrap items-center gap-x-4 px-5 py-2.5"><span class="tabular-nums text-muted">{{ line.hour }}</span><span class="flex-1 basis-52"><span class="block text-highlighted">{{ line.what }}</span><span class="block text-sm text-muted break-words">{{ line.on }}</span><span v-if="line.from" class="block text-sm text-muted break-words">{{ fill(t.pilot_signed_from, { where: line.from }) }}</span></span><span class="text-sm text-muted">{{ line.api ? 'API' : t.pilot_channel_web }}</span></li>
        </ul>
      </section>
      <UButton v-if="lines.length < total" id="more-activity" size="xl" color="neutral" variant="outline" :loading="reading" @click="read(true)">{{ fill(t.pilot_see_all, { n: total - lines.length }) }}</UButton>
    </div>
  </PinnedList>
</template>
