<script setup>
// Place of a sentence that is changed by choosing in a list. A long list can be searched.
import { computed } from 'vue'

const props = defineProps({
  texts: { type: Object, required: true },
  label: { type: String, required: true },
  choices: { type: Array, required: true },
  isNew: Boolean,
  disabled: Boolean
})
const value = defineModel({ type: [String, Number, Boolean], required: true })
// From this number of choices, reading them all takes longer than typing
const LONG = 6

// The place of a choice stands for it: an empty value is not accepted by the list
const items = computed(() => props.choices.map(({ name }, place) => ({ label: String(name), value: place })))
const place = computed({
  get: () => props.choices.findIndex(({ id }) => id === value.value),
  set: chosen => { value.value = props.choices[chosen].id }
})
</script>

<template>
  <USelectMenu
    v-model="place" value-key="value" :items="items" size="xl" variant="none" class="knob" :class="isNew && 'new'" :disabled="disabled" :aria-label="`${label}: ${items[place]?.label ?? ''}`"
    :search-input="items.length >= LONG && { placeholder: texts.find, icon: 'i-lucide-search' }" :content="{ align: 'start', sideOffset: 6 }"
    :ui="{ base: 'gap-1 align-baseline text-start text-[length:inherit] leading-7', value: 'whitespace-normal', trailing: 'static px-0', trailingIcon: 'size-4 text-current transition-transform group-data-[state=open]:rotate-180', content: 'w-auto min-w-48 max-w-80 max-h-80 rounded-xl', item: 'min-h-11 items-center', itemLabel: 'whitespace-normal', itemTrailingIcon: 'text-primary' }"
  >
    <template #empty>{{ texts.frame_nothing }}</template>
  </USelectMenu>
</template>
