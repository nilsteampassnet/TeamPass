<script setup>
// Says that nothing is applied yet, and what applying would do
defineProps({ texts: { type: Object, required: true }, id: { type: String, required: true }, title: { type: String, required: true }, busy: Boolean })
defineEmits(['cancel', 'apply'])
</script>

<template>
  <div class="sticky bottom-0 z-20 border-t border-default bg-default px-5 py-3 flex flex-wrap items-center gap-3 shadow-[0_-6px_16px_-10px_rgb(0_0_0/.35)]">
    <div class="flex-1 basis-60" role="status">
      <p class="font-semibold text-highlighted">{{ title }}</p>
      <p class="text-sm"><slot>{{ texts.pilot_draft }}</slot></p>
    </div>
    <UButton :id="'cancel-' + id" size="xl" color="neutral" variant="ghost" :disabled="busy" @click="$emit('cancel')">{{ texts.pilot_draft_cancel }}</UButton>
    <UButton :id="'apply-' + id" size="xl" icon="i-lucide-check" :loading="busy" @click="$emit('apply')">{{ texts.pilot_apply }}</UButton>
  </div>
</template>
