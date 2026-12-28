<script setup>
// An indicator as a tile: the figure, where it goes, and what is expected of it.
import Spark from './Spark.vue'
import Trend from './Trend.vue'
import { STATES, fill, figureOf } from './flow.js'

defineProps({
  texts: { type: Object, required: true },
  gauge: { type: Object, required: true }
})
const emit = defineEmits(['open'])
</script>

<template>
  <button :id="'gauge-' + gauge.id" type="button" class="w-full h-full rounded-2xl border border-default bg-default p-4 text-start cursor-pointer hover:border-primary flex flex-col" @click="emit('open', gauge.id)">
    <span class="flex items-start gap-2 w-full">
      <UIcon :name="gauge.icon" class="size-5 mt-0.5 shrink-0 text-primary" /><span class="flex-1 font-medium text-highlighted leading-snug">{{ gauge.name }}</span>
      <span class="grid place-items-center size-6 rounded-full shrink-0 text-inverted" :class="STATES[gauge.state].dot" :title="texts['pilot_state_' + gauge.state]"><UIcon :name="STATES[gauge.state].icon" class="size-4" /><span class="sr-only">{{ texts['pilot_state_' + gauge.state] }}</span></span>
    </span>
    <span class="mt-2 mb-1 flex items-end justify-between gap-3 w-full">
      <span class="whitespace-nowrap"><b class="text-4xl font-bold text-highlighted tabular-nums">{{ figureOf(gauge.value) }}</b><span class="ms-1.5 text-muted">{{ gauge.of !== null ? '/ ' + figureOf(gauge.of) : gauge.value === null ? '' : gauge.unit }}</span></span>
      <Spark :texts="texts" :gauge="gauge" class="w-24 shrink min-w-0" />
    </span>
    <Trend :texts="texts" :gauge="gauge" class="mt-auto pt-1 text-sm" />
    <span class="text-sm text-muted">{{ fill(texts.pilot_goal, { goal: gauge.goal }) }}</span>
  </button>
</template>
