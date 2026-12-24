<script setup>
import { ref } from 'vue'
import { FOLDER_COLORS, tint } from './folders.js'

// `color` is a name of FOLDER_COLORS, '' for the usual one
const props = defineProps({
  id: { type: String, required: true },
  texts: { type: Object, required: true },
  // Texts of the frame, which names the colours of the themes
  names: { type: Object, required: true }
})
const color = defineModel({ type: String, required: true })
const t = props.texts

const picking = ref(false)
const pick = value => {
  color.value = value
  picking.value = false
}
</script>

<template>
  <UPopover v-model:open="picking" :content="{ align: 'start' }">
    <UButton :id="id" color="neutral" variant="outline" size="xl" class="w-11 justify-center" :aria-label="t.vault_folder_color + (color && ` (${names['theme_color_' + color]})`)" :title="t.vault_folder_color">
      <UIcon name="i-lucide-palette" class="size-5" v-bind="tint(color)" />
    </UButton>
    <template #content>
      <div class="grid grid-cols-6 gap-1 p-2">
        <button
          v-for="name in FOLDER_COLORS" :key="name" type="button" :data-color="name" class="size-11 grid place-items-center rounded-md hover:bg-elevated focus-visible:outline-2 focus-visible:outline-primary"
          :class="color === name && 'ring-2 ring-inset ring-primary'" :aria-pressed="color === name" :aria-label="names['theme_color_' + name]" :title="names['theme_color_' + name]" @click="pick(name)"
        >
          <span v-bind="tint(name)" class="size-6 rounded-full bg-current" />
        </button>
        <UButton data-color="" color="neutral" variant="ghost" class="col-span-6 min-h-11 justify-center" @click="pick('')">{{ t.vault_folder_color_default }}</UButton>
      </div>
    </template>
  </UPopover>
</template>
