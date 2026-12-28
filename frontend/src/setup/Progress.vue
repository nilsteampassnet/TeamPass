<script setup>
// Percentage, bar and lines of an operation made of several requests
import { computed } from 'vue'

const props = defineProps({
  // { rows: [{ name, size, done, status }], done, total }
  bar: { type: Object, required: true },
  name: { type: String, required: true },
  stopped: { type: Boolean, required: true },
  doing: { type: String, default: '' }
})
const LOOK = {
  done: { icon: 'i-lucide-circle-check', color: 'text-success', text: 'Done' },
  current: { icon: 'i-lucide-loader-circle', color: 'text-primary', text: 'Running' },
  stopped: { icon: 'i-lucide-circle-x', color: 'text-error', text: 'Stopped' },
  skipped: { icon: 'i-lucide-triangle-alert', color: 'text-warning', text: 'Not done' },
  waiting: { icon: 'i-lucide-circle', color: 'text-dimmed', text: '' }
}
const percent = computed(() => Math.floor(props.bar.done / props.bar.total * 100))
const rowText = row => row.status === 'current' && row.size > 1 ? `${row.done} of ${row.size}` : LOOK[row.status].text
</script>

<template>
  <div>
    <div class="flex items-baseline justify-between gap-3"><strong class="text-5xl text-highlighted tabular-nums">{{ percent }}%</strong><span>{{ bar.done }} of {{ bar.total }} operations</span></div>
    <UProgress class="mt-3" size="xl" :model-value="percent" :color="stopped ? 'error' : 'primary'" :aria-label="name" />
    <p v-if="doing" class="mt-2 text-sm text-muted break-words" role="status">{{ doing }}</p>
  </div>
  <slot />
  <UCard as="section" :ui="{ body: 'py-2 sm:py-2' }">
    <ol class="divide-y divide-default">
      <li v-for="row in bar.rows" :key="row.name" class="flex items-center gap-3 py-3">
        <UIcon :name="LOOK[row.status].icon" class="size-5 shrink-0" :class="[LOOK[row.status].color, row.status === 'current' && 'animate-spin']" />
        <span class="flex-1" :class="row.status === 'waiting' ? 'text-muted' : 'font-medium text-highlighted'">{{ row.name }}</span>
        <span class="text-sm text-muted tabular-nums">{{ rowText(row) }}</span>
      </li>
    </ol>
  </UCard>
</template>
