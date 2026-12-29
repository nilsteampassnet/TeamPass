<script setup>
// What the use says, drawn as simply as it can be.
import { computed } from 'vue'

const props = defineProps({ chart: { type: Object, required: true } })
const top = computed(() => Math.max(1, ...props.chart.rows.map(row => row.value ?? row[1])))
</script>

<template>
  <figure>
    <div v-if="chart.type === 'bars'" class="flex items-end gap-2 h-36">
      <div v-for="row in chart.rows" :key="row.label" class="flex-1 min-w-0 h-full flex flex-col justify-end text-center text-sm">
        <span class="font-semibold text-highlighted">{{ row.value }}</span>
        <span class="rounded-t-md min-h-1" :class="row.late ? 'bg-warning/45' : 'bg-primary'" :style="{ height: row.value / top * 74 + '%' }" />
        <span class="pt-1 text-muted border-t border-default whitespace-nowrap">{{ row.label }}</span>
      </div>
    </div>
    <div v-else class="space-y-2.5">
      <div v-for="(row, index) in chart.rows" :key="row[0]" class="grid grid-cols-[minmax(6rem,11rem)_minmax(0,1fr)_3rem] items-center gap-3">
        <span>{{ row[0] }}</span>
        <span class="h-4 rounded-full" :class="index === 0 || chart.type === 'lines' ? 'bg-primary' : 'bg-primary/40'" :style="{ width: Math.max(1.5, row[1] / top * 100) + '%' }" />
        <span class="text-end font-semibold text-highlighted">{{ row[1] }}</span>
      </div>
    </div>
    <figcaption class="mt-2 text-sm text-muted first-letter:uppercase">{{ chart.unit }}</figcaption>
  </figure>
</template>
