<script setup>
// Security score in the bar: from a red circle to a full green one.
import { computed } from 'vue'
import { scoreColor } from './panorama.js'

const props = defineProps({ score: { type: Number, required: true } })
const color = computed(() => scoreColor(props.score))
</script>

<template>
  <span id="pages-score" class="relative grid place-items-center size-8 shrink-0 rounded-full bg-white" aria-hidden="true">
    <svg viewBox="0 0 36 36" class="absolute inset-0 size-full -rotate-90" :style="{ color }">
      <circle cx="18" cy="18" r="15" fill="none" stroke="currentColor" stroke-width="4" :opacity="score > 0 ? 0.3 : 1" />
      <circle v-if="score > 0" cx="18" cy="18" r="15" fill="none" stroke="currentColor" stroke-width="4" pathLength="100" :stroke-dasharray="`${score} 100`" />
    </svg>
    <span class="relative text-[0.6875rem] leading-none font-bold text-zinc-900">{{ score }}</span>
  </span>
</template>
