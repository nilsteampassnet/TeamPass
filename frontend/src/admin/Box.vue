<script setup>
// A part of a page, with its title and what can be done with it
defineProps({ title: { type: String, required: true }, note: { type: String, default: '' } })
</script>

<template>
  <section class="rounded-2xl border border-default bg-default p-5">
    <div class="flex flex-wrap items-center gap-x-3 gap-y-2 mb-3">
      <h2 class="text-lg font-semibold text-highlighted" :class="!note && 'flex-1'">{{ title }}</h2>
      <p v-if="note" class="flex-1 @max-2xl:basis-full text-sm text-muted">{{ note }}</p>
      <slot name="tools" />
    </div>
    <slot />
  </section>
</template>
