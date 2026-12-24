<script setup>
// Folders that lead somewhere, each one opening its own. One without access is only named.
defineProps({
  folders: { type: Array, required: true },
  label: { type: String, required: true },
  open: { type: Function, required: true }
})
</script>

<template>
  <nav :aria-label="label" class="flex text-sm text-muted">
    <template v-for="(folder, index) in folders" :key="folder.id">
      <span v-if="index" class="px-1.5 shrink-0" aria-hidden="true">›</span>
      <span v-if="folder.blocked" class="truncate py-0.5">{{ folder.title }}</span>
      <button v-else type="button" :data-path="folder.id" class="min-w-0 truncate py-0.5 rounded-sm cursor-pointer hover:text-primary hover:underline focus-visible:outline-2 focus-visible:outline-primary" :title="folder.title" @click="open(folder.id)">{{ folder.title }}</button>
    </template>
  </nav>
</template>
