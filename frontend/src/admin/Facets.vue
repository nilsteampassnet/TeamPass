<script setup>
// What a list can be narrowed by. Each filter says what it holds, and is emptied by its cross.
import { computed } from 'vue'

const props = defineProps({
  texts: { type: Object, required: true },
  // {id, name, items: [{value, label, description}]}
  facets: { type: Array, required: true }
})
/** Id of the filter => value */
const chosen = defineModel({ type: Object, required: true })
const t = props.texts
const LONG = 8
const set = (id, value) => { chosen.value = { ...chosen.value, [id]: value ?? undefined } }
const isAny = computed(() => props.facets.some(({ id }) => chosen.value[id] !== undefined))
</script>

<template>
  <div class="flex flex-wrap items-center gap-2" role="group" :aria-label="t.pilot_filters">
    <USelectMenu
      v-for="facet in facets" :id="'filter-' + facet.id" :key="facet.id" :model-value="chosen[facet.id]" value-key="value" :items="facet.items" :filter-fields="['label', 'description']" clear :virtualize="facet.items.length > 100"
      size="xl" :color="chosen[facet.id] === undefined ? 'neutral' : 'primary'" :variant="chosen[facet.id] === undefined ? 'outline' : 'subtle'" class="max-w-72" :placeholder="facet.name" :aria-label="facet.name" :title="facet.name"
      :search-input="facet.items.length > LONG && { placeholder: t.find, icon: 'i-lucide-search' }" :content="{ align: 'start' }" :ui="{ placeholder: 'text-highlighted', content: 'w-auto min-w-56 max-w-96' }" @update:model-value="value => set(facet.id, value)"
    ><template v-if="chosen[facet.id] !== undefined" #default><span class="truncate"><span class="font-normal opacity-75">{{ facet.name }}</span> {{ facet.items.find(({ value }) => value === chosen[facet.id])?.label }}</span></template><template #empty>{{ t.frame_nothing }}</template></USelectMenu>
    <UButton v-if="isAny" id="no-filter" size="lg" color="neutral" variant="ghost" icon="i-lucide-filter-x" @click="chosen = {}">{{ t.pilot_filters_none }}</UButton>
  </div>
</template>
