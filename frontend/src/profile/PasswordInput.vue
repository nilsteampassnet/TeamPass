<script setup>
import { ref } from 'vue'

defineProps({
  id: { type: String, required: true },
  label: { type: String, required: true },
  autocomplete: { type: String, required: true },
  texts: { type: Object, required: true }
})
const value = defineModel({ type: String, required: true })
const shown = ref(false)
</script>

<template>
  <UFormField :label="label">
    <UInput :id="id" v-model="value" size="xl" class="w-full" :type="shown ? 'text' : 'password'" :autocomplete="autocomplete" spellcheck="false" autocapitalize="off" :ui="{ base: 'pe-13', trailing: 'pe-1' }">
      <template #trailing>
        <UButton :icon="shown ? 'i-lucide-eye-off' : 'i-lucide-eye'" color="neutral" variant="ghost" class="size-10 justify-center" :aria-label="(shown ? texts.vault_hide : texts.vault_show).replace('#what#', label)" @click="shown = !shown" />
      </template>
    </UInput>
  </UFormField>
</template>
