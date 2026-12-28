<script setup>
import { ref } from 'vue'

defineProps({ id: { type: String, required: true }, autocomplete: { type: String, required: true }, readonly: { type: Boolean, required: true } })
const value = defineModel({ type: String, required: true })
const shown = ref(false)
</script>

<template>
  <UInput :id="id" v-model="value" :name="id" size="xl" class="w-full" icon="i-lucide-lock" :type="shown ? 'text' : 'password'" :autocomplete="autocomplete" :readonly="readonly" :ui="{ trailing: 'pe-1' }">
    <template #trailing>
      <UButton color="neutral" variant="ghost" :icon="shown ? 'i-lucide-eye-off' : 'i-lucide-eye'" :aria-label="shown ? 'Hide the password' : 'Show the password'" @click="shown = !shown" />
    </template>
  </UInput>
</template>
