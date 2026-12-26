<script setup>
// One choice among a few, with what each one holds
defineProps({
  label: { type: String, required: true },
  // {id, name, count}
  items: { type: Array, required: true },
  prefix: { type: String, required: true }
})
const chosen = defineModel({ type: String, required: true })
</script>

<template>
  <div class="flex flex-wrap gap-2" role="group" :aria-label="label">
    <button v-for="item in items" :id="`${prefix}-${item.id || 'all'}`" :key="item.id" type="button" class="min-h-11 rounded-full border px-4 flex items-center gap-2 font-medium cursor-pointer" :class="chosen === item.id ? 'bg-primary border-primary text-inverted' : 'bg-default border-accented hover:border-primary text-highlighted'" :aria-pressed="chosen === item.id" @click="chosen = item.id">{{ item.name }}<span v-if="item.count !== undefined" class="tabular-nums" :class="chosen !== item.id && 'text-muted'">{{ item.count.toLocaleString() }}</span></button>
  </div>
</template>
