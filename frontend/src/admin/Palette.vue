<script setup>
defineProps({
  texts: { type: Object, required: true },
  groups: { type: Array, required: true }
})
const open = defineModel('open', { type: Boolean, required: true })
</script>

<template>
  <UModal v-model:open="open" :title="texts.pilot_go_to" :description="texts.pilot_go_to_help" :ui="{ content: 'max-w-xl' }">
    <template #content>
      <UCommandPalette :groups="groups" :placeholder="texts.pilot_go_to_help" class="h-96" @update:model-value="item => item?.onSelect?.()" />
    </template>
  </UModal>
</template>
