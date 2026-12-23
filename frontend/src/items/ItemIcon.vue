<script setup>
import { computed } from 'vue'

// The icon chosen for an item or a folder is a FontAwesome class, typed by a user
const props = defineProps({ icon: { type: String, default: '' }, fallback: { type: String, required: true } })
const known = computed(() => /^fa[a-z0-9 -]+$/i.test(props.icon) && /\bfa-[a-z0-9]/i.test(props.icon))
</script>

<template>
  <i v-if="known" :class="icon" class="text-center" aria-hidden="true" />
  <UIcon v-else :name="fallback" class="size-5" />
</template>
