<script setup>
// Table of an answer. The name of a column sorts it.
import { computed, onBeforeUnmount, onMounted, ref, useTemplateRef } from 'vue'

const props = defineProps({
  // {id, name, isNumber, isDate}
  columns: { type: Array, required: true },
  rows: { type: Array, required: true },
  // (column, row) => cell as it is read
  cell: { type: Function, required: true },
  // The rows only make sense in their order
  fixed: Boolean
})
/** {by, down}, by being '' for the order of the server */
const sort = defineModel('sort', { type: Object, required: true })
const turn = by => { sort.value = { by, down: sort.value.by === by && !sort.value.down } }
// The rows of a same section stand under its name
const sections = computed(() => props.rows.map((row, index) => row.section && row.section !== props.rows[index - 1]?.section ? row.section : ''))
const orderOf = id => sort.value.by !== id ? 'none' : sort.value.down ? 'descending' : 'ascending'
// The names of the columns can only stay in sight when the table does not scroll by itself, sideways
const frame = useTemplateRef('frame')
const isWide = ref(false)
let watcher
onMounted(() => {
  watcher = new ResizeObserver(() => { isWide.value = frame.value.firstElementChild.offsetWidth > frame.value.clientWidth - 40 })
  for (const part of [frame.value, frame.value.firstElementChild]) watcher.observe(part)
})
onBeforeUnmount(() => watcher.disconnect())
</script>

<template>
  <div ref="frame" class="slim -mx-5 px-5" :class="isWide && 'overflow-x-auto'">
    <table id="report" class="w-full text-start">
      <thead :class="!isWide && 'sticky top-(--pinned,0px) z-10'"><tr class="ruled">
        <th v-for="column in columns" :key="column.id" scope="col" class="pe-4 text-sm text-muted font-medium" :class="column.isNumber ? 'text-end' : 'text-start'" :aria-sort="fixed ? undefined : orderOf(column.id)">
          <span v-if="fixed" class="inline-block py-2">{{ column.name }}</span>
          <button v-else :id="'sort-' + column.id" type="button" class="group min-h-11 inline-flex items-center gap-1 cursor-pointer hover:text-highlighted" :class="[sort.by === column.id && 'text-highlighted', column.isNumber ? 'text-end' : 'text-start']" @click="turn(column.id)">{{ column.name }}<UIcon :name="sort.by === column.id && sort.down ? 'i-lucide-arrow-down' : 'i-lucide-arrow-up'" class="size-4 shrink-0" :class="sort.by !== column.id && 'opacity-0 group-hover:opacity-50 group-focus-visible:opacity-50'" /></button>
        </th>
      </tr></thead>
      <tbody>
        <template v-for="(row, index) in rows" :key="index">
          <tr v-if="sections[index]"><th :colspan="columns.length" scope="rowgroup" class="pt-5 pb-1 text-start font-semibold text-primary">{{ sections[index] }}</th></tr>
          <tr class="border-b border-default hover:bg-elevated"><td v-for="(column, place) in columns" :key="column.id" class="py-2.5 pe-4 break-words" :class="[place === 0 && 'font-medium text-highlighted min-w-32', column.isNumber && 'text-end tabular-nums', column.isDate && 'whitespace-nowrap']">{{ cell(column.id, row) }}</td></tr>
        </template>
      </tbody>
    </table>
  </div>
</template>
