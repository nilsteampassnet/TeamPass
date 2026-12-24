<script setup>
// Title of a window, with an icon that tells what it is about. To put in the `title` slot.
defineProps({
  icon: { type: String, required: true },
  // error for what destroys, warning for what may lose something
  tone: { type: String, default: 'primary' }
})
const TONES = { primary: 'bg-primary/10 text-primary', warning: 'bg-warning/15 text-warning', error: 'bg-error/10 text-error' }
</script>

<template>
  <span class="flex items-center gap-3">
    <span data-title-icon class="size-9 shrink-0 rounded-lg grid place-items-center" :class="TONES[tone]"><UIcon :name="icon" class="size-5" /></span>
    <span class="min-w-0 break-words"><slot /></span>
  </span>
</template>
