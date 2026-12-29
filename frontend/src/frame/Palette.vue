<script setup>
import { computed, nextTick, ref, watch } from 'vue'
import LoadingBones from './LoadingBones.vue'
import SearchInput from './SearchInput.vue'

const props = defineProps({
  words: { type: Object, required: true },
  state: { type: Object, required: true },
  palette: { type: Object, required: true },
  // What the page does by itself, without being loaded again: openItem, openFolder
  local: { type: Object, required: true }
})
const w = props.words
const { state, palette } = props
const list = ref(null)
const nothing = computed(() => !state.searching && state.groups.length === 0)
const chosenRow = () => list.value?.querySelector(`[data-row="${state.chosen}"]`)

watch(() => state.chosen, () => nextTick(() => chosenRow()?.scrollIntoView({ block: 'nearest' })))

const follow = (event, row) => {
  // A click that opens a tab stays the browser's
  if (event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return
  const [name, value] = row.local ?? []
  if (props.local[name]) {
    event.preventDefault()
    props.local[name](value)
  }
  palette.close()
}
const onKey = event => {
  if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
    event.preventDefault()
    palette.move(event.key === 'ArrowDown' ? 1 : -1)
  } else if (event.key === 'Enter' && !event.isComposing) {
    event.preventDefault()
    chosenRow()?.click()
  }
}
</script>

<template>
  <UModal
    :open="state.open" :title="w.frame_keys_palette" :description="w.palette_placeholder"
    :ui="{ content: 'top-[8dvh] translate-y-0 max-w-2xl max-h-[80dvh] flex flex-col divide-y-0' }" @update:open="value => value || palette.close()"
  >
    <template #content>
      <SearchInput
        id="palette" :model-value="state.term" size="xl" variant="none" autofocus maxlength="100" class="w-full border-b border-default"
        :placeholder="w.palette_placeholder" :clear-label="w.vault_clear_search" :aria-label="w.palette_placeholder" role="combobox" aria-expanded="true" aria-controls="palette-list" :aria-activedescendant="state.groups.length ? 'palette-' + state.chosen : undefined"
        :ui="{ base: 'min-h-14 text-base' }" @update:model-value="palette.type" @keydown="onKey"
      />
      <div id="palette-list" ref="list" role="listbox" :aria-label="w.frame_keys_palette" class="flex-1 min-h-0 overflow-y-auto p-2">
        <div v-for="group in state.groups" :key="group.name" role="group" :aria-label="group.name">
          <p class="px-3 pt-2 pb-1 text-sm font-semibold text-muted" aria-hidden="true">{{ group.name }}</p>
          <a
            v-for="row in group.rows" :id="'palette-' + row.index" :key="row.address" :href="row.address" :data-row="row.index" role="option" tabindex="-1" :aria-selected="row.index === state.chosen"
            class="flex items-center gap-3 min-h-11 px-3 py-1.5 rounded-lg" :class="row.index === state.chosen && 'bg-primary/10'" @mousemove="state.chosen = row.index" @click="event => follow(event, row)"
          >
            <UIcon :name="row.icon" class="size-5 shrink-0 text-primary" />
            <span class="flex-1 min-w-0 sm:flex sm:items-baseline sm:gap-4 sm:justify-between"><span class="block truncate text-highlighted">{{ row.label }}</span><span v-if="row.detail" class="block truncate text-sm text-muted sm:max-w-[60%]">{{ row.detail }}</span></span>
          </a>
        </div>
        <LoadingBones v-if="state.searching" shape="lines" :count="3" :label="w.loading" />
        <p v-if="nothing" id="palette-none" class="px-3 py-4 text-muted" role="status">{{ w.frame_nothing }}</p>
      </div>
    </template>
  </UModal>
</template>
