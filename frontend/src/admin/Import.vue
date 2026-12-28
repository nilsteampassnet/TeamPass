<script setup>
// The door through which passwords come in. The import itself has its own page.
import Box from './Box.vue'
import Rules from './Rules.vue'
import { pageAddress } from '../frame/panorama.js'
import { toText } from '../shared/text.js'
import { SOURCES } from './shape.js'

const props = defineProps({
  config: { type: Object, required: true },
  state: { type: Object, required: true },
  flow: { type: Object, required: true },
  done: { type: Function, required: true }
})
const t = props.config.texts
const names = { csv: t.csv, keepass: t.keepass, bitwarden: t.import_format_bitwarden, lastpass: t.import_format_lastpass, '1password': t.import_format_1password, keepassxc: t.import_format_keepassxc }
</script>

<template>
  <div class="space-y-5">
    <Box :title="t.pilot_import_from" :note="t.pilot_import_help">
      <template #tools><UButton id="import-go" :to="pageAddress('import')" external target="_self" size="xl" icon="i-lucide-file-input">{{ t.pilot_import_go }}</UButton></template>
      <ul id="import-sources" class="grid grid-cols-1 @xl:grid-cols-2 @4xl:grid-cols-3 gap-3">
        <li v-for="id in SOURCES" :key="id" class="rounded-xl bg-elevated p-4"><b class="block text-highlighted">{{ names[id] }}</b><span class="text-sm">{{ toText(t['import_hint_' + id]) }}</span></li>
      </ul>
    </Box>
    <Rules view="import" :config="config" :state="state" :flow="flow" :done="done" />
  </div>
</template>
