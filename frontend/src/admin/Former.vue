<script setup>
// What stays on a former page, said where it would be looked for
import { pageAddress } from '../frame/panorama.js'

defineProps({ page: { type: String, required: true }, name: { type: String, required: true } })
</script>

<template>
  <p class="text-sm text-muted"><slot /> <a :href="pageAddress(page, { ui: 'classic-once' })" class="font-medium text-primary underline underline-offset-4 whitespace-nowrap">{{ name }}</a></p>
</template>
