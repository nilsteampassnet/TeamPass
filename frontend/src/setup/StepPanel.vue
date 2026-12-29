<script setup>
import { computed } from 'vue'

const props = defineProps({
  name: { type: String, required: true },
  version: { type: String, required: true },
  steps: { type: Array, required: true },
  // Position in the steps, -1 before the first one
  current: { type: Number, required: true }
})
const position = computed(() => props.steps[props.current])
</script>

<template>
  <aside class="relative overflow-hidden bg-(--tp-bar) text-white px-5 py-4 lg:px-8 lg:py-10">
    <!-- One ring for each step: those already reached are lighter -->
    <svg class="hidden lg:block absolute left-0 bottom-0 w-full h-[26rem]" viewBox="0 0 340 416" preserveAspectRatio="xMinYMax meet" fill="none" stroke="#fff" stroke-width="28" aria-hidden="true">
      <circle v-for="(step, index) in steps" :key="step.id" cx="0" cy="416" :r="46 + index * 56" class="transition-[stroke-opacity] duration-500" :stroke-opacity="index <= current ? 0.28 : 0.08" />
    </svg>
    <div class="relative">
      <div class="flex items-baseline justify-between gap-3">
        <strong class="text-xl lg:text-2xl">TeamPass</strong>
        <span>{{ version }}</span>
      </div>
      <p v-if="position" class="lg:hidden mt-1"><strong>{{ position.name }}</strong>, step {{ current + 1 }} of {{ steps.length }}</p>
      <nav v-if="position" class="hidden lg:block mt-8" :aria-label="name">
        <p class="font-semibold">{{ name }}</p>
        <ol class="mt-4 space-y-4">
          <li v-for="(step, index) in steps" :key="step.id" class="flex items-center gap-3" :class="index === current && 'font-bold'" :aria-current="index === current ? 'step' : undefined">
            <span class="grid place-items-center size-7 shrink-0 rounded-full border-2 border-white text-sm font-semibold" :class="index < current ? 'bg-white text-(--tp-bar)' : index === current && 'bg-black/50'">
              <UIcon v-if="index < current" name="i-lucide-check" class="size-4" />
              <template v-else>{{ index + 1 }}</template>
            </span>
            {{ step.name }}
          </li>
        </ol>
      </nav>
    </div>
  </aside>
</template>
