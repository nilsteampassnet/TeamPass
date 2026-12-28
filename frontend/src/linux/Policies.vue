<script setup>
// When a password changes and what it looks like, one sentence a policy.
import { ref, watch } from 'vue'
import { fill } from '../admin/flow.js'
import { count } from '../admin/pages.js'
import { SETS, isRuleFine } from './servers.js'

const props = defineProps({
  config: { type: Object, required: true },
  state: { type: Object, required: true },
  flow: { type: Object, required: true }
})
const { state, flow } = props
const t = props.config.texts
const list = new Intl.ListFormat(document.documentElement.lang || undefined, { type: 'conjunction' })
const NAMES = SETS.map(name => t['linux_' + name.replace('use_', 'set_')])
const say = rule => [
  count(t, 'linux_rule_every', rule.days),
  fill(t.linux_rule_made, { n: rule.length, sets: list.format(NAMES.filter((_, at) => rule.sets[at]).map(name => name.toLocaleLowerCase())) }),
  ...(rule.first ? [t.linux_rule_first] : [])
].join(' ')

// The policy being written, `at` being the line it is under: 0 for a new one, at the top
const edit = ref(null)
const example = ref('')
const open = (rule, at) => {
  example.value = ''
  edit.value = edit.value?.at === at ? null : { ...rule, sets: [...rule.sets], at }
}
const copyOf = rule => open({ ...rule, id: 0, name: fill(t.linux_rule_copy, { name: rule.name }), isPreset: false, used: 0 }, rule.id)
const create = () => open({ id: 0, name: '', days: 30, length: 24, sets: [true, true, true, true], first: false, used: 0 }, 0)
let asked = 0
const another = async () => {
  const mine = ++asked
  const password = await flow.sample(edit.value)
  if (mine === asked) example.value = password
}
let timer = 0
// The name changes nothing to the passwords
watch(() => edit.value && JSON.stringify([edit.value.at, edit.value.length, edit.value.sets, edit.value.days]), () => {
  window.clearTimeout(timer)
  if (edit.value && isRuleFine({ ...edit.value, name: '-' })) timer = window.setTimeout(() => { if (edit.value) another() }, 300)
})
const save = async () => { if (isRuleFine(edit.value) && await flow.saveRule(edit.value)) edit.value = null }
const drop = async () => { if (await flow.dropRule(edit.value)) edit.value = null }
const rows = () => edit.value?.at === 0 ? [{ id: 0 }, ...state.rules] : state.rules
</script>

<template>
  <section class="rounded-2xl border border-default bg-default p-5">
    <div class="mb-3 flex flex-wrap items-center gap-3"><p class="flex-1 min-w-56">{{ t.linux_rules_help }}</p><UButton v-if="edit?.at !== 0" id="new-rule" size="xl" icon="i-lucide-plus" @click="create">{{ t.linux_rule_new }}</UButton></div>
    <ul id="rules" class="divide-y divide-default">
      <li v-for="rule in rows()" :id="'policy-' + rule.id" :key="rule.id">
        <div v-if="rule.id" class="py-3 flex flex-wrap items-center gap-x-4 gap-y-1">
          <span class="flex-1 min-w-64"><b class="block text-lg text-highlighted break-words">{{ rule.name }}</b>{{ say(rule) }}</span>
          <span class="basis-32 text-sm text-muted">{{ rule.used ? count(t, 'linux_accounts', rule.used) : t.linux_rule_unused }}</span>
          <UButton :id="'edit-' + rule.id" size="lg" color="neutral" variant="ghost" :icon="edit?.at === rule.id ? 'i-lucide-chevron-up' : rule.isPreset ? 'i-lucide-copy' : 'i-lucide-pencil'" :aria-expanded="edit?.at === rule.id" @click="rule.isPreset ? copyOf(rule) : open(rule, rule.id)">{{ edit?.at === rule.id ? t.pilot_close : rule.isPreset ? t.pilot_copy : t.linux_rule_edit }}<span class="sr-only"> {{ rule.name }}</span></UButton>
        </div>
        <form v-if="edit?.at === rule.id" class="my-3 rounded-xl bg-muted p-4 space-y-4" @submit.prevent="save">
          <div class="flex flex-wrap gap-4">
            <UFormField :label="t.linux_name" class="flex-1 min-w-52"><UInput id="rule-name" v-model="edit.name" size="xl" class="w-full" maxlength="100" autofocus /></UFormField>
            <UFormField :label="t.linux_rule_days" class="w-48"><UInput id="rule-days" v-model.number="edit.days" type="number" min="1" max="3650" size="xl" class="w-full" /></UFormField>
            <UFormField :label="t.linux_rule_length" class="w-48"><UInput id="rule-length" v-model.number="edit.length" type="number" min="8" max="128" size="xl" class="w-full" /></UFormField>
          </div>
          <div class="flex flex-wrap gap-x-6 gap-y-3"><UCheckbox v-for="(name, at) in NAMES" :id="'rule-set-' + at" :key="name" v-model="edit.sets[at]" size="xl" :label="name" /></div>
          <USwitch id="rule-first" v-model="edit.first" size="xl" :label="t.linux_rule_at_once" />
          <p v-if="example && isRuleFine({ ...edit, name: '-' })" class="flex flex-wrap items-center gap-x-3 gap-y-1"><span class="min-w-0">{{ t.linux_rule_example }} <b id="rule-example" class="font-mono text-highlighted break-all">{{ example }}</b></span><UButton id="rule-another" size="lg" color="neutral" variant="ghost" icon="i-lucide-refresh-cw" @click="another">{{ t.linux_rule_another }}</UButton></p>
          <div class="flex flex-wrap items-center gap-3">
            <UButton id="rule-save" type="submit" size="xl" icon="i-lucide-check" :loading="state.busy === 'save'" :disabled="!isRuleFine(edit)">{{ t.pilot_save }}</UButton><UButton size="xl" color="neutral" variant="ghost" @click="edit = null">{{ t.pilot_draft_cancel }}</UButton>
            <template v-if="edit.id"><span v-if="edit.used" class="text-sm">{{ t.linux_rule_kept }}</span><UButton v-else id="rule-drop" size="xl" color="error" variant="ghost" icon="i-lucide-trash-2" :loading="state.busy === 'drop'" @click="drop">{{ t.delete }}</UButton></template>
          </div>
        </form>
      </li>
    </ul>
  </section>
</template>
