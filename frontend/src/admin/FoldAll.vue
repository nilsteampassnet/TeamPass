<script setup>
// Unfolds the whole tree of the folders, or folds it as soon as one is unfolded
import { computed } from 'vue'

const props = defineProps({
  texts: { type: Object, required: true },
  // Folders that hold others
  parents: { type: Array, required: true }
})
const opened = defineModel('opened', { type: Set, required: true })
const isOpen = computed(() => props.parents.some(id => opened.value.has(id)))
const turn = () => { opened.value = new Set(isOpen.value ? [] : props.parents) }
</script>

<template>
  <UButton id="fold-all" size="lg" color="neutral" variant="outline" :icon="isOpen ? 'i-lucide-chevrons-down-up' : 'i-lucide-chevrons-up-down'" @click="turn">{{ isOpen ? texts.pilot_fold_all : texts.pilot_unfold_all }}</UButton>
</template>
