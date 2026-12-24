<script setup>
// Strength of a password, from 1 to 5
defineProps({
  strength: { type: Number, required: true },
  texts: { type: Object, required: true }
})
const COLORS = ['bg-error', 'bg-error', 'bg-warning', 'bg-success', 'bg-success']
const names = t => [t.complex_level1, t.complex_level2, t.complex_level3, t.complex_level4, t.complex_level5]
</script>

<template>
  <span data-strength role="img" class="block h-1.5 rounded-full bg-accented overflow-hidden" :aria-label="`${texts.vault_strength} : ${names(texts)[strength - 1]}`" :title="`${texts.vault_strength} : ${names(texts)[strength - 1]}`">
    <span class="block h-full rounded-full" :class="COLORS[strength - 1]" :style="{ width: strength * 20 + '%' }" />
  </span>
</template>
