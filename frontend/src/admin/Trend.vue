<script setup>
// The arrow follows the figure, its colour says whether that is good news.
import { computed } from 'vue'
import { moveOf } from './flow.js'

const props = defineProps({
  texts: { type: Object, required: true },
  gauge: { type: Object, required: true }
})
const ICONS = { up: 'i-lucide-trending-up', down: 'i-lucide-trending-down', flat: 'i-lucide-minus' }
// A goal still reached is not bad news, wherever the figure goes
const COLORS = { better: 'text-success', worse: 'text-error', flat: 'text-muted' }
const icon = computed(() => ICONS[props.gauge.way === 'flat' ? 'flat' : moveOf(props.gauge.past)])
</script>

<template>
  <span class="flex items-start gap-1.5 min-h-5"><template v-if="gauge.trend"><UIcon :name="icon" class="size-4 mt-0.5 shrink-0" :class="COLORS[gauge.state === 'good' && gauge.way === 'worse' ? 'flat' : gauge.way]" /><span class="sr-only">{{ texts['pilot_way_' + gauge.way] }}:</span>{{ gauge.trend }}</template></span>
</template>
