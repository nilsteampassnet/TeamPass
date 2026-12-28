<script setup>
// What became of the changes of passwords: when, how many failed, why and where.
import { computed, onMounted, ref, watch } from 'vue'
import Box from './Box.vue'
import Ranks from './Ranks.vue'
import Timeline from './Timeline.vue'
import { count } from './pages.js'
import { NONE, barsOf, isChosen, lengthOf, periodOf } from './timeline.js'
import { shareOf, totalOf } from './usage.js'

const props = defineProps({
  texts: { type: Object, required: true },
  flow: { type: Object, required: true },
  today: { type: String, required: true },
  oldest: { type: String, required: true }
})
const t = props.texts
const language = document.documentElement.lang || undefined
const read = n => n.toLocaleString(language)
const period = ref(periodOf('30', props.today, props.oldest))
const span = ref(NONE)
const found = ref(null)
const reading = ref(false)
// A slower answer never takes the place of the one asked after it
let asked = 0
const ask = async () => {
  const rank = ++asked
  const drawn = barsOf(period.value)
  const { from, to } = span.value.from ? span.value : period.value
  reading.value = true
  const answer = await props.flow.readRotations({ from, to, bars: drawn.map(bar => bar.from), until: period.value.to })
  if (rank !== asked) return
  reading.value = false
  if (answer) found.value = { ...answer, drawn, length: lengthOf(period.value) }
}
watch([period, span], ask)
onMounted(ask)

const counts = computed(() => found.value?.drawn.length === barsOf(period.value).length ? found.value.bars : [])
const chosen = computed(() => span.value.from ? found.value.bars.filter((_, at) => isChosen(found.value.drawn[at], span.value)) : found.value.bars)
const answer = computed(() => {
  const [all, failed] = [totalOf(chosen.value, 'n'), totalOf(chosen.value, 'bad')]
  if (!all) return t.pilot_turns_none
  return count(t, 'pilot_turns_done', all - failed, { n: read(all - failed) }) + ' ' + (failed ? count(t, 'pilot_turns_failed', failed, { n: read(failed), share: shareOf(failed, all) }) : t.pilot_turns_fine)
})
const hosts = computed(() => found.value.hosts.map(host => ({ ...host, name: host.name || t.pilot_unknown, more: count(t, 'pilot_turns_tries', host.all) })))
</script>

<template>
  <div class="space-y-5">
    <p v-if="found" id="turns-answer" class="text-xl font-bold text-highlighted text-pretty" aria-live="polite">{{ answer }}</p>
    <Timeline v-model:period="period" v-model:span="span" :texts="t" :title="t.pilot_turns" :today="today" :oldest="oldest" :counts="counts" :say="n => count(t, 'pilot_turns_tries', n, { n: read(n) })" :busy="reading" />
    <div v-if="found" class="grid grid-cols-1 @3xl:grid-cols-3 gap-5 items-start" :class="reading && 'opacity-70'">
      <template v-if="found.causes.length">
        <Box :title="t.pilot_turns_causes"><Ranks :texts="t" :lines="found.causes" prefix="turns-causes" /></Box>
        <Box :title="t.pilot_turns_hosts"><Ranks :texts="t" :lines="hosts" prefix="turns-hosts" /></Box>
      </template>
      <Box v-if="found.policies.length" :title="t.pilot_turns_policies" :note="t.pilot_as_of_now"><Ranks :texts="t" :lines="found.policies" prefix="turns-policies" /></Box>
    </div>
  </div>
</template>
