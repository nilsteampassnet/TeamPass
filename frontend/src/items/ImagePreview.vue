<script setup>
import { ref, watch } from 'vue'
import DialogTitle from '../frame/DialogTitle.vue'

const props = defineProps({
  texts: { type: Object, required: true },
  preview: { type: Object, default: null },
  close: { type: Function, required: true }
})
// Kept while the window closes, so that the image does not vanish before it
const image = ref(null)
watch(() => props.preview, value => { image.value = value ?? image.value }, { immediate: true })
const forget = () => { image.value = props.preview }
</script>

<template>
  <UModal
    :open="preview !== null" :description="texts.vault_image" :close="false"
    :ui="{ content: 'sm:max-w-4xl', title: 'break-words', description: 'sr-only', footer: 'justify-end' }"
    @update:open="open => { if (!open) close() }" @after:leave="forget"
  >
    <template #title><DialogTitle icon="i-lucide-image">{{ image?.name }}</DialogTitle></template>
    <template #body>
      <img v-if="image?.source" id="preview" :src="image.source" :alt="image.name" class="mx-auto max-w-full">
      <div v-else role="status"><span class="sr-only">{{ texts.loading }}</span><USkeleton class="tp-late bg-accented h-64 w-full" aria-hidden="true" /></div>
    </template>
    <template #footer>
      <UButton id="preview-close" size="lg" color="neutral" variant="outline" class="min-h-11" @click="close()">{{ texts.close }}</UButton>
    </template>
  </UModal>
</template>
