<script setup>
import { ref } from 'vue'
import ItemIcon from './ItemIcon.vue'
import { tint } from './folders.js'

// `icon` is a FontAwesome class, '' for the default one
const props = defineProps({
  id: { type: String, required: true },
  texts: { type: Object, required: true },
  fallback: { type: String, required: true },
  // Colour of the folder that will have the icon
  color: { type: String, default: '' }
})
const icon = defineModel({ type: String, required: true })
const t = props.texts

const ICONS = [
  'key', 'lock', 'user', 'users', 'server', 'database', 'globe', 'cloud', 'envelope', 'wifi', 'network-wired', 'terminal',
  'code', 'laptop', 'mobile-screen', 'print', 'camera', 'credit-card', 'building-columns', 'building', 'cart-shopping', 'file-lines', 'shield-halved', 'star'
].map(name => ({ name: name.replaceAll('-', ' '), value: 'fa-solid fa-' + name }))
const picking = ref(false)
const pick = value => {
  icon.value = value
  picking.value = false
}
</script>

<template>
  <UPopover v-model:open="picking" :content="{ align: 'start' }">
    <UButton :id="id" color="neutral" variant="outline" size="xl" class="w-11 justify-center" :aria-label="t.vault_icon_choose"><ItemIcon :icon="icon" :fallback="fallback" v-bind="tint(color)" /></UButton>
    <template #content>
      <div class="grid grid-cols-6 gap-1 p-2">
        <UButton v-for="choice in ICONS" :key="choice.value" :color="icon === choice.value ? 'primary' : 'neutral'" :variant="icon === choice.value ? 'soft' : 'ghost'" class="size-11 justify-center" :aria-label="t.vault_icon.replace('#name#', choice.name)" :title="choice.name" @click="pick(choice.value)"><ItemIcon :icon="choice.value" :fallback="fallback" /></UButton>
        <UButton color="neutral" variant="ghost" class="col-span-6 min-h-11 justify-center" @click="pick('')">{{ t.vault_icon_default }}</UButton>
      </div>
    </template>
  </UPopover>
</template>
