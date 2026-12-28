<script setup>
// Folders opened or closed for one person only, whatever its roles say
import { computed, ref } from 'vue'
import { fill } from './flow.js'
import { isWithin } from './pages.js'

const props = defineProps({
  texts: { type: Object, required: true },
  // Folders that can be chosen, in the order of the tree
  folders: { type: Array, required: true },
  id: { type: String, required: true }
})
const card = defineModel({ type: Object, required: true })
const t = props.texts

const names = computed(() => new Map(props.folders.map(({ id, name }) => [id, name])))
const lines = computed(() => ['direct', 'denied'].flatMap(list => card.value[list].filter(id => names.value.has(id)).map(id => ({ id, list, name: names.value.get(id) }))))
const items = computed(() => props.folders.filter(({ id }) => !card.value.direct.includes(id) && !card.value.denied.includes(id)).map(({ id, name, depth }) => ({ value: id, label: name, class: ['', 'ps-6', 'ps-10', 'ps-14'][Math.min(depth, 3)] })))
const chosen = ref()
// Opened here, a folder is given in full: nobody gives more than their own right
const mayOpen = computed(() => isWithin('W', props.folders.find(({ id }) => id === chosen.value)?.own))
const add = list => {
  card.value = { ...card.value, [list]: [...card.value[list], chosen.value] }
  chosen.value = undefined
}
const drop = ({ id, list }) => { card.value = { ...card.value, [list]: card.value[list].filter(other => other !== id) } }
</script>

<template>
  <div>
    <ul :id="id + '-exceptions'">
      <li v-for="line in lines" :key="line.list + line.id" class="flex items-center gap-2 min-h-11">
        <UBadge :color="line.list === 'direct' ? 'success' : 'error'" variant="soft" size="lg">{{ line.list === 'direct' ? t.pilot_exception_open : t.pilot_exception_closed }}</UBadge>
        <span class="flex-1 min-w-0 break-words text-highlighted">{{ line.name }}</span>
        <UButton icon="i-lucide-x" color="neutral" variant="ghost" size="lg" :aria-label="fill(t.pilot_exception_drop, { folder: line.name })" :title="fill(t.pilot_exception_drop, { folder: line.name })" @click="drop(line)" />
      </li>
    </ul>
    <USelectMenu :id="id + '-exception'" v-model="chosen" value-key="value" :items="items" virtualize size="lg" class="w-full mt-1" :placeholder="t.pilot_exception_add" :aria-label="t.pilot_exception_add" :search-input="{ placeholder: t.pilot_find_folder }" />
    <div v-if="chosen" class="mt-2 flex flex-wrap gap-2">
      <UButton v-if="mayOpen" :id="id + '-open'" size="lg" color="neutral" variant="outline" icon="i-lucide-folder-open" @click="add('direct')">{{ t.pilot_exception_do_open }}</UButton>
      <UButton :id="id + '-close'" size="lg" color="neutral" variant="outline" icon="i-lucide-ban" @click="add('denied')">{{ t.pilot_exception_do_close }}</UButton>
      <p v-if="!mayOpen" class="basis-full text-sm text-muted">{{ t.pilot_right_beyond }}</p>
    </div>
  </div>
</template>
