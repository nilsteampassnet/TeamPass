<script setup>
// An indicator opened: its past, what it counts, and what can be decided about it.
import { computed } from 'vue'
import Decision from './Decision.vue'
import Spark from './Spark.vue'
import Trend from './Trend.vue'
import { STATES, fill, figureOf } from './flow.js'
import { pageAddress } from '../frame/panorama.js'

const props = defineProps({
  config: { type: Object, required: true },
  state: { type: Object, required: true },
  flow: { type: Object, required: true },
  settle: { type: Function, required: true },
  gauge: { type: Object, required: true }
})
const t = props.config.texts
const offer = computed(() => props.flow.waiting().filter(({ id }) => id === props.gauge.decision))
</script>

<template>
  <div class="space-y-5">
    <div>
      <p class="flex items-center gap-2 text-sm font-medium" :class="STATES[gauge.state].text"><UIcon :name="STATES[gauge.state].icon" class="size-5" />{{ t['pilot_state_' + gauge.state] }}</p>
      <p v-if="gauge.value !== null" id="gauge-value" class="mt-1"><b class="text-5xl font-bold text-highlighted tabular-nums">{{ figureOf(gauge.value) }}</b><span class="ms-2 text-lg text-muted">{{ gauge.of !== null ? fill(t.pilot_out_of, { n: figureOf(gauge.of) }) : gauge.unit }}</span></p>
      <Trend :texts="t" :gauge="gauge" class="mt-1" />
      <p>{{ fill(t.pilot_goal, { goal: gauge.goal }) }}</p>
    </div>
    <Spark :texts="t" :gauge="gauge" tall />
    <p class="text-highlighted">{{ gauge.what }}</p>
    <Decision v-if="offer.length" :config="config" :state="state" :flow="flow" :settle="settle" :list="offer" alone />
    <UButton v-if="gauge.pageTitle" id="gauge-page" size="lg" color="neutral" variant="outline" icon="i-lucide-arrow-up-right" :to="pageAddress(gauge.page)">{{ gauge.pageTitle }}</UButton>
    <p class="text-sm text-muted">{{ t['pilot_kept_' + gauge.kept] }}</p>
  </div>
</template>
