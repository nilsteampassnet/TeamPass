<script setup>
// Lines of an operation, each with its state
defineProps({
  // [{ name, status, text }]: text replaces the usual word of the status
  rows: { type: Array, required: true }
})
const LOOK = {
  done: { icon: 'i-lucide-circle-check', color: 'text-success', text: 'Done' },
  current: { icon: 'i-lucide-loader-circle', color: 'text-primary', text: 'Running' },
  stopped: { icon: 'i-lucide-circle-x', color: 'text-error', text: 'Stopped' },
  skipped: { icon: 'i-lucide-triangle-alert', color: 'text-warning', text: 'Not done' },
  waiting: { icon: 'i-lucide-circle', color: 'text-dimmed', text: '' }
}
</script>

<template>
  <UCard as="section" :ui="{ body: 'py-2 sm:py-2' }">
    <ol class="divide-y divide-default">
      <li v-for="row in rows" :key="row.name" class="flex items-center gap-3 py-3">
        <UIcon :name="LOOK[row.status].icon" class="size-5 shrink-0" :class="[LOOK[row.status].color, row.status === 'current' && 'animate-spin']" />
        <span class="flex-1" :class="row.status === 'waiting' ? 'text-muted' : 'font-medium text-highlighted'">{{ row.name }}</span>
        <span class="text-sm text-muted tabular-nums text-end">{{ row.text ?? LOOK[row.status].text }}</span>
      </li>
    </ol>
  </UCard>
</template>
