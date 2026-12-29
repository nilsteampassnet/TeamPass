<script setup>
// A page that does nothing until its rule is on
defineProps({
  texts: { type: Object, required: true },
  text: { type: String, required: true },
  icon: { type: String, required: true },
  busy: Boolean
})
defineEmits(['on'])
</script>

<template>
  <section class="rounded-2xl border border-default bg-default px-6 py-12 flex flex-col items-center text-center gap-4">
    <UIcon :name="icon" class="size-10 text-primary" />
    <p class="max-w-xl text-lg text-highlighted">{{ text }}</p>
    <UButton id="turn-on" size="xl" icon="i-lucide-power" :loading="busy" @click="$emit('on')">{{ texts.pilot_turn_it_on }}</UButton>
  </section>
</template>
