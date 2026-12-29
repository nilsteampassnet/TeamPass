<script setup>
// The accounts found on a server, each with the item of the vault that would hold its password.
import { ref } from 'vue'
import { fill } from '../admin/flow.js'

const props = defineProps({
  config: { type: Object, required: true },
  state: { type: Object, required: true },
  flow: { type: Object, required: true },
  server: { type: Object, required: true }
})
const { state, flow } = props
const t = props.config.texts
const rules = [...state.rules.map(({ id, name }) => ({ value: id, label: name })), { value: 0, label: t.linux_rule_none }]
// The first one that came with TeamPass, the standard one unless it was deleted
const rule = ref(Math.min(...state.rules.map(({ id }) => id), Infinity))
if (!Number.isFinite(rule.value)) rule.value = 0
</script>

<template>
  <div id="found" class="rounded-xl bg-(--tint) p-4">
    <p class="font-semibold text-highlighted">{{ fill(t.linux_found, { name: server.name }) }}</p>
    <p class="text-sm">{{ t.linux_found_help }}</p>
    <p v-if="state.finding.loading" role="status" class="py-4 flex items-center gap-2"><UIcon name="i-lucide-loader-circle" class="size-5 animate-spin" />{{ t.linux_finding }}</p>
    <p v-else-if="state.finding.problem" id="found-problem" class="py-3 text-error">{{ state.finding.problem }}</p>
    <p v-else-if="!state.finding.rows.length" id="found-none" class="py-3">{{ t.linux_found_none }}</p>
    <template v-else>
      <UFormField :label="t.linux_rule" class="my-3 max-w-sm"><USelect id="found-rule" v-model="rule" value-key="value" :items="rules" size="xl" class="w-full" /></UFormField>
      <ul class="divide-y divide-accented">
        <li v-for="row in state.finding.rows" :id="'found-' + row.login" :key="row.login" class="py-3 flex flex-wrap items-center gap-3">
          <span class="flex-1 min-w-36"><b class="block text-highlighted break-all">{{ row.login }}</b><span class="block text-sm">{{ row.about }}</span></span>
          <template v-if="row.items.length">
            <USelectMenu v-model="row.item" value-key="value" :items="row.items" size="xl" class="flex-[2] min-w-52" :placeholder="fill(t.linux_found_choose, { n: row.items.length })" :aria-label="fill(t.linux_found_item, { login: row.login })" :search-input="row.items.length > 8 ? { placeholder: t.find } : false" />
            <UButton data-take size="xl" :disabled="!row.item || state.busy !== ''" @click="flow.take(server, row, rule)">{{ t.linux_take }}</UButton>
          </template>
          <span v-else class="flex-[2] min-w-52">{{ t.linux_found_no_item }} <a class="font-medium text-primary underline underline-offset-4" href="index.php?page=items">{{ t.linux_open_vault }}</a></span>
        </li>
      </ul>
    </template>
    <UButton id="found-close" size="lg" color="neutral" variant="ghost" class="mt-2" @click="flow.stopFinding()">{{ t.pilot_close }}</UButton>
  </div>
</template>
