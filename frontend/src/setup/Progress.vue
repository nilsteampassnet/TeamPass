<script setup>
// Percentage, bar and lines of an operation made of several requests
import { computed } from 'vue'
import Rows from './Rows.vue'

const props = defineProps({
  // { rows: [{ name, size, done, status }], done, total }
  bar: { type: Object, required: true },
  name: { type: String, required: true },
  stopped: { type: Boolean, required: true },
  doing: { type: String, default: '' }
})
const percent = computed(() => Math.floor(props.bar.done / props.bar.total * 100))
const rows = computed(() => props.bar.rows.map(row => ({ ...row, text: row.status === 'current' && row.size > 1 ? `${row.done} of ${row.size}` : undefined })))
</script>

<template>
  <div>
    <div class="flex items-baseline justify-between gap-3"><strong class="text-5xl text-highlighted tabular-nums">{{ percent }}%</strong><span>{{ bar.done }} of {{ bar.total }} operations</span></div>
    <UProgress class="mt-3" size="xl" :model-value="percent" :color="stopped ? 'error' : 'primary'" :aria-label="name" />
    <p v-if="doing" class="mt-2 text-sm text-muted break-words" role="status">{{ doing }}</p>
  </div>
  <slot />
  <Rows :rows="rows" />
</template>
