<script setup>
// Who, or what, comes first. A line that has a page of its own opens it.
import { computed, ref, watch } from 'vue'
import { fill } from './flow.js'
import { FIRST } from './usage.js'

const props = defineProps({
  texts: { type: Object, required: true },
  // {id, name, more, n, open}
  lines: { type: Array, required: true },
  // What a line opens, in words
  goes: { type: String, default: '' },
  prefix: { type: String, required: true }
})
const emit = defineEmits(['open'])
const language = document.documentElement.lang || undefined
const all = ref(false)
watch(() => props.lines, () => { all.value = false })
const top = computed(() => Math.max(1, ...props.lines.map(({ n }) => n)))
const shown = computed(() => all.value ? props.lines : props.lines.slice(0, FIRST))
</script>

<template>
  <p v-if="!lines.length" class="text-muted">{{ texts.pilot_logs_none }}</p>
  <ul v-else :id="prefix" class="space-y-1">
    <li v-for="line in shown" :key="line.id">
      <component :is="line.open ? 'button' : 'div'" :type="line.open ? 'button' : undefined" :title="line.open ? goes : undefined" class="block w-[calc(100%+1rem)] rounded-lg px-2 py-1.5 -mx-2 text-start" :class="line.open && 'cursor-pointer hover:bg-elevated'" @click="line.open && emit('open', line)">
        <span class="flex justify-between gap-3"><span class="min-w-0 break-words"><span class="font-medium text-highlighted">{{ line.name }}</span><span v-if="line.more" class="text-muted">, {{ line.more }}</span></span><b class="tabular-nums text-highlighted">{{ line.n.toLocaleString(language) }}</b></span>
        <span class="block h-2 mt-1 rounded-full bg-elevated"><span class="block h-full rounded-full" :class="line.id === 0 ? 'bg-(--ui-text-dimmed)' : 'bg-primary'" :style="{ width: line.n / top * 100 + '%' }" /></span>
      </component>
    </li>
  </ul>
  <UButton v-if="lines.length > shown.length" :id="prefix + '-all'" class="mt-2" size="lg" color="neutral" variant="ghost" icon="i-lucide-chevron-down" @click="all = true">{{ fill(texts.pilot_see_all, { n: lines.length - shown.length }) }}</UButton>
</template>
