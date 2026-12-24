<script setup>
import { computed, ref, watch } from 'vue'
import DialogTitle from '../frame/DialogTitle.vue'
import CopyButton from '../shared/CopyButton.vue'
import ItemIcon from './ItemIcon.vue'
import { relativeTime } from './panels.js'
import LoadingBones from '../frame/LoadingBones.vue'

const props = defineProps({
  config: { type: Object, required: true },
  quick: { type: Object, required: true },
  flow: { type: Object, required: true }
})
const { config, flow } = props
const { panels } = flow
const t = config.texts

// A shorter list is read at a glance
const LONG = 8
const filter = ref('')
watch(() => [props.quick.scope, props.quick.open], () => { filter.value = '' })
const scopes = [
  { label: t.quick_access_recent, value: 'recent' },
  { label: t.quick_access_frequent, value: 'frequent' },
  ...(config.settings.favorites ? [{ label: t.vault_favorites, value: 'starred' }] : [])
]
const rows = computed(() => {
  const wanted = filter.value.trim().toLowerCase()
  return props.quick.rows.filter(row => [row.label, row.login, row.path].join('\n').toLowerCase().includes(wanted))
})
const empty = computed(() => props.quick.rows.length > 0
  ? t.quick_access_no_match
  : { recent: t.quick_access_empty_recent, frequent: t.quick_access_empty_frequent, starred: t.quick_access_empty_starred }[props.quick.scope])
const metric = row => ({
  recent: () => relativeTime(row.metric, Date.now() / 1000, document.documentElement.lang || undefined),
  frequent: () => t.quick_access_uses.replace('%d', row.metric),
  starred: () => ''
})[props.quick.scope]()
const openItem = async row => {
  if (await flow.goTo(row.id, row.folder) !== false) {
    panels.closeQuick()
  }
}
</script>

<template>
  <USlideover :open="quick.open" :close="{ size: 'xl', class: 'size-11 justify-center' }" :ui="{ title: 'text-lg', body: 'p-0 sm:p-0', description: 'sr-only' }" :description="t.vault_quick_help" @update:open="open => { if (!open) panels.closeQuick() }">
    <template #title><DialogTitle icon="i-lucide-zap">{{ t.quick_access_title }}</DialogTitle></template>
    <template #body>
      <div id="quick" class="sticky top-0 z-10 bg-default p-4 space-y-3 border-b border-default">
        <UTabs :model-value="quick.scope" :items="scopes" :content="false" size="lg" class="w-full" @update:model-value="panels.chooseScope" />
        <UInput v-if="quick.rows.length >= LONG" id="quick-filter" v-model="filter" size="xl" class="w-full" icon="i-lucide-search" autocomplete="off" :placeholder="t.quick_access_filter" :aria-label="t.quick_access_filter" />
      </div>
      <p v-if="quick.problem" class="p-6 text-center text-error" role="alert">{{ quick.problem }}</p>
      <LoadingBones v-else-if="quick.loading && !quick.rows.length" id="quick-bones" icon :label="t.loading" />
      <p v-else-if="!rows.length" class="p-8 text-center text-muted" role="status">{{ empty }}</p>
      <ul v-else class="divide-y divide-default">
        <li v-for="row in rows" :key="row.id" class="flex items-center pe-2 hover:bg-elevated/60">
          <button type="button" :data-quick="row.id" class="flex-1 min-w-0 flex items-center gap-3 ps-4 py-3 text-start cursor-pointer focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-primary" @click="openItem(row)">
            <span class="grid place-items-center size-10 rounded-lg bg-elevated text-toned shrink-0"><ItemIcon :icon="row.icon" fallback="i-lucide-key-round" /></span>
            <span class="flex-1 min-w-0">
              <span class="block truncate font-medium text-highlighted">{{ row.label }}</span>
              <span class="block truncate text-sm text-muted">{{ [row.path, row.login].filter(Boolean).join(', ') }}</span>
              <span v-if="metric(row)" class="block truncate text-sm text-muted">{{ metric(row) }}</span>
            </span>
          </button>
          <CopyButton v-if="row.login" :copy="() => flow.copy(row.login, t.vault_login)" :label="t.vault_copy.replace('#what#', t.vault_login)" icon="i-lucide-user-round" />
          <CopyButton :copy="() => flow.copyPassword(row.id, 'quick_access')" :label="t.vault_copy.replace('#what#', t.index_password)" icon="i-lucide-key-round" />
        </li>
      </ul>
    </template>
  </USlideover>
</template>
