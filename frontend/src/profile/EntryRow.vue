<script setup>
defineProps({ details: { type: String, default: '' } })
</script>

<template>
  <li class="px-4 sm:px-6 py-3 sm:flex items-center gap-4">
    <div class="flex-1 min-w-0">
      <p class="flex flex-wrap items-center gap-x-2 gap-y-1 font-medium text-highlighted break-words"><slot name="title" /></p>
      <p class="text-sm text-muted break-words">{{ details }}</p>
      <slot />
    </div>
    <div class="flex flex-wrap gap-1 max-sm:mt-2 max-sm:-ms-3 shrink-0"><slot name="actions" /></div>
  </li>
</template>
