<script setup>
import { computed, ref, shallowRef, watch } from 'vue'
import LoadingBones from '../frame/LoadingBones.vue'
import ItemIcon from './ItemIcon.vue'
import { tint } from './look.js'

// `icon` is a FontAwesome class, '' for the default one
const props = defineProps({
  id: { type: String, required: true },
  texts: { type: Object, required: true },
  // Every other icon, from createIconList()
  list: { type: Object, required: true },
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

// The whole catalogue, shown instead of the quick choices
const all = ref(false)
const entries = shallowRef(null)
const failed = ref(false)
const search = ref('')
const groups = computed(() => entries.value ? props.list.search(entries.value, search.value) : [])
const selected = computed(() => entries.value ? props.list.normalize(icon.value) : '')
watch(picking, open => {
  if (open) {
    all.value = false
    search.value = ''
  }
})
const showAll = async () => {
  all.value = true
  failed.value = false
  try {
    entries.value = await props.list.load()
  } catch (error) {
    failed.value = true
  }
}
// One handler for the thousands of icons
const pickTile = event => {
  const tile = event.target.closest('[data-icon]')
  if (tile) pick(tile.dataset.icon)
}
</script>

<template>
  <UPopover v-model:open="picking" :content="{ align: 'start' }">
    <UButton :id="id" color="neutral" variant="outline" size="xl" class="w-11 justify-center" :aria-label="t.vault_icon_choose"><ItemIcon :icon="icon" :fallback="fallback" v-bind="tint(color)" /></UButton>
    <template #content>
      <div v-if="!all" class="grid grid-cols-6 gap-1 p-2">
        <UButton v-for="choice in ICONS" :key="choice.value" :color="icon === choice.value ? 'primary' : 'neutral'" :variant="icon === choice.value ? 'soft' : 'ghost'" class="size-11 justify-center" :aria-label="t.vault_icon.replace('#name#', choice.name)" :title="choice.name" @click="pick(choice.value)"><ItemIcon :icon="choice.value" :fallback="fallback" /></UButton>
        <UButton :id="id + '-all'" color="neutral" variant="soft" icon="i-lucide-search" class="col-span-6 min-h-11 justify-center" @click="showAll">{{ t.icon_picker_all }}</UButton>
        <UButton color="neutral" variant="ghost" class="col-span-6 min-h-11 justify-center" @click="pick('')">{{ t.vault_icon_default }}</UButton>
      </div>
      <div v-else class="w-80 max-w-full p-2 space-y-2">
        <UInput :id="id + '-search'" v-model="search" type="search" icon="i-lucide-search" class="w-full" autocomplete="off" spellcheck="false" autofocus :aria-label="t.icon_picker_search" :placeholder="t.icon_picker_search_placeholder" @keydown.enter.prevent="groups.length && search.trim() && pick(groups[0].icons[0].classes)" />
        <div :id="id + '-results'" class="h-72 overflow-y-auto overscroll-contain" @click="pickTile">
          <p v-if="failed" role="alert" class="p-3 text-sm text-error">{{ t.server_answer_error }}</p>
          <LoadingBones v-else-if="!entries" shape="lines" :label="t.loading" />
          <p v-else-if="!groups.length" role="status" class="p-3 text-sm text-muted">{{ t.icon_picker_no_result }}</p>
          <template v-for="group in groups" v-else :key="group.title">
            <p v-if="group.title" class="px-1 py-1 text-xs font-semibold text-muted">{{ group.title === 'icon_picker_brands' ? t.icon_picker_brands : t.icon_picker_all }}</p>
            <div class="grid grid-cols-6 gap-1">
              <button
                v-for="entry in group.icons" :key="entry.classes" type="button" :data-icon="entry.classes" :title="entry.name" :aria-label="entry.name" :aria-pressed="selected === entry.classes"
                class="size-11 grid place-items-center rounded-md cursor-pointer hover:bg-elevated focus-visible:outline-2 focus-visible:outline-primary" :class="selected === entry.classes && 'bg-primary/10 text-primary'"
              >
                <i :class="entry.classes" aria-hidden="true" />
              </button>
            </div>
          </template>
        </div>
        <UButton color="neutral" variant="ghost" class="w-full min-h-11 justify-center" @click="pick('')">{{ t.vault_icon_default }}</UButton>
      </div>
    </template>
  </UPopover>
</template>
