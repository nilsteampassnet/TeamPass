<script setup>
import { computed, ref, watch } from 'vue'
import { find, pieces } from './find.js'

const props = defineProps({
  texts: { type: Object, required: true },
  // Groups for find()
  groups: { type: Array, required: true },
  // What the server knows is on its way
  loading: Boolean
})
const open = defineModel('open', { type: Boolean, required: true })
const term = ref('')
watch(open, on => { if (on) term.value = '' })
const found = computed(() => find(props.groups, term.value))
</script>

<template>
  <UModal v-model:open="open" :title="texts.pilot_go_to" :description="texts.pilot_go_to_help" :ui="{ content: 'max-w-2xl' }">
    <template #content>
      <UCommandPalette v-model:search-term="term" :groups="found" ignore-filter preserve-group-order :fuse="{ resultLimit: 100 }" :loading="loading" :placeholder="texts.pilot_go_to_help" :ui="{ itemLabel: 'flex items-baseline gap-2', itemDescription: 'text-muted' }" class="h-[min(34rem,75dvh)]">
        <template #item-label="{ item }">
          <span class="truncate text-highlighted"><template v-for="(part, index) in pieces(item.label, term)" :key="index"><mark v-if="part.hit" class="bg-transparent text-primary font-semibold">{{ part.text }}</mark><template v-else>{{ part.text }}</template></template></span>
          <span v-if="item.suffix" class="shrink-0 max-w-1/2 truncate text-muted">{{ item.suffix }}</span>
        </template>
        <template #empty>{{ loading ? texts.loading : texts.frame_nothing }}</template>
      </UCommandPalette>
    </template>
  </UModal>
</template>
