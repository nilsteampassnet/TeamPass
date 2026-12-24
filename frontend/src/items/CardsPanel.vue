<script setup>
import { computed } from 'vue'
import DialogTitle from '../frame/DialogTitle.vue'
import CopyButton from '../shared/CopyButton.vue'
import { expiryText, groupDigits } from './cards.js'
import LoadingBones from '../frame/LoadingBones.vue'

const props = defineProps({
  texts: { type: Object, required: true },
  cards: { type: Object, required: true },
  actions: { type: Object, required: true }
})
const { actions } = props
const t = props.texts

const NONE = '-'
const NETWORK_ICONS = { visa: 'fa-cc-visa', mastercard: 'fa-cc-mastercard', amex: 'fa-cc-amex' }

const form = computed(() => props.cards.form)
const isForm = computed(() => ['new', 'edit'].includes(props.cards.view))
const locked = computed(() => props.cards.view === 'edit' && !props.cards.canWrite)
const title = computed(() => ({
  list: t.payment_cards_title,
  new: t.payment_cards_new,
  edit: t.payment_cards_details,
  unlock: t.payment_cards_unlock,
  delete: t.payment_cards_delete_title
})[props.cards.view])
const canAdd = computed(() => props.cards.canWrite && props.cards.hasPasskey && (!props.cards.hasVault || props.cards.unlocked))

const network = computed(() => actions.network(form.value.number))
const looksWrong = computed(() => !locked.value && actions.looksWrong(form.value.number))
// Typed in the middle, the text is only formatted when the field is left: the cursor would jump
const write = (field, format) => event => {
  const { target } = event
  if (target.selectionStart === target.value.length) {
    // A refused character leaves the state as it was: the field itself must lose it
    target.value = format(target.value)
  }
  form.value[field] = target.value
}
const tidy = (field, format) => event => {
  event.target.value = form.value[field] = format(form.value[field])
}

const banks = computed(() => {
  const known = props.cards.banks ?? []
  const { bank } = form.value
  return [
    { value: NONE, label: t.payment_cards_bank_none },
    ...(bank !== '' && !known.some(one => one.value === bank) ? [{ value: bank, label: t.payment_cards_bank_unknown }] : []),
    ...known
  ]
})
const bank = computed({
  get: () => form.value.bank || NONE,
  set: value => { form.value.bank = value === NONE ? '' : value }
})
const bankOf = id => props.cards.banks?.find(one => one.value === id)
const markOf = card => props.cards.marks[card.id] ?? { network: '', bank: '' }

const submit = () => props.cards.view === 'unlock' ? actions.unlock() : actions.save()
const copyCode = async () => {
  try {
    await navigator.clipboard.writeText(form.value.issued)
    return true
  } catch (error) {
    return false
  }
}
</script>

<template>
  <USlideover
    :open="cards.open" :description="t.payment_cards_title" :dismissible="cards.view === 'list'" :close="{ size: 'xl', class: 'size-11 justify-center' }"
    :ui="{ title: 'text-lg', body: 'p-0 sm:p-0', description: 'sr-only', footer: 'justify-end flex-wrap' }" @update:open="open => { if (!open) actions.close() }"
  >
    <template #title><DialogTitle icon="i-lucide-credit-card">{{ title }}</DialogTitle></template>
    <template #body>
      <div id="cards-message" :role="cards.failed ? 'alert' : 'status'">
        <UAlert v-if="cards.message" class="rounded-none" :color="cards.failed ? 'error' : 'info'" variant="subtle" :icon="cards.failed ? 'i-lucide-circle-alert' : 'i-lucide-info'" :title="cards.message" :ui="{ title: 'text-highlighted' }" />
      </div>

      <template v-if="cards.view === 'list'">
        <LoadingBones v-if="!cards.rows.length && cards.busy" icon :count="4" :label="t.loading" />
        <p v-else-if="!cards.rows.length" class="p-8 text-center text-muted">{{ cards.failed ? '' : t.payment_cards_empty }}</p>
        <ul v-else class="divide-y divide-default border-b border-default">
          <li v-for="card in cards.rows" :key="card.id" :data-card="card.id" class="flex items-center gap-1 ps-4 pe-2 py-2">
            <span class="w-12 shrink-0 grid place-items-center text-toned">
              <img v-if="bankOf(markOf(card).bank)?.logo" :src="bankOf(markOf(card).bank).logo" :alt="bankOf(markOf(card).bank).name" class="max-h-8 max-w-12 bg-white rounded p-0.5">
              <UIcon v-else name="i-lucide-credit-card" class="size-6" />
            </span>
            <span class="flex-1 min-w-0 ps-2">
              <span class="block break-words font-medium text-highlighted">{{ card.label }}</span>
              <span class="block text-sm text-muted"><i v-if="markOf(card).network" class="fa-brands me-1.5" :class="NETWORK_ICONS[markOf(card).network]" aria-hidden="true" />•••• {{ card.lastFour }}</span>
            </span>
            <template v-if="cards.unlocked">
              <CopyButton :copy="() => actions.copyNumber(card)" :label="t.payment_cards_copy_number" />
              <UButton data-reveal icon="i-lucide-eye" color="neutral" variant="ghost" class="size-11 justify-center" :aria-label="`${t.payment_cards_view} : ${card.label}`" :title="t.payment_cards_view" @click="actions.reveal(card)" />
            </template>
            <UButton v-if="cards.hasPasskey && cards.canWrite" data-remove icon="i-lucide-trash-2" color="error" variant="ghost" class="size-11 justify-center" :aria-label="`${t.delete} : ${card.label}`" :title="t.delete" @click="actions.askDelete(card)" />
          </li>
        </ul>
      </template>

      <div v-else-if="cards.view === 'delete'" class="p-4 sm:p-6 space-y-2">
        <p>{{ t.payment_cards_delete_confirm }}</p>
        <p class="font-semibold text-highlighted break-words">{{ cards.chosen.label }} •••• {{ cards.chosen.lastFour }}</p>
      </div>

      <form v-else id="card-form" class="p-4 sm:p-6 space-y-5" autocomplete="off" novalidate @submit.prevent="submit">
        <UFormField v-if="cards.view === 'unlock'" :label="t.payment_cards_key" :help="t.payment_cards_existing_key_help">
          <UInput id="c-key" v-model="form.code" type="password" size="xl" class="w-full" maxlength="64" autocomplete="off" spellcheck="false" autofocus />
        </UFormField>
        <template v-else-if="isForm">
          <UFormField :label="t.label" :help="t.payment_cards_label_help">
            <UInput id="c-label" v-model="form.label" size="xl" class="w-full" maxlength="100" autocomplete="off" :readonly="locked" autofocus />
          </UFormField>
          <UFormField :label="t.payment_cards_holder">
            <UInput id="c-holder" v-model="form.holder" size="xl" class="w-full" maxlength="100" autocomplete="off" :readonly="locked" />
          </UFormField>
          <UFormField :label="t.payment_cards_number" :help="looksWrong ? t.payment_cards_luhn_warning : undefined" :ui="{ help: 'text-warning' }">
            <UInput id="c-number" :model-value="form.number" size="xl" class="w-full" inputmode="numeric" maxlength="24" placeholder="0000 0000 0000 0000" autocomplete="off" :readonly="locked" @input="write('number', groupDigits)($event)" @blur="tidy('number', groupDigits)($event)">
              <template v-if="network" #trailing><i id="c-network" class="fa-brands text-2xl text-toned" :class="network.icon" role="img" :aria-label="network.name" /></template>
            </UInput>
          </UFormField>
          <UFormField :label="t.payment_cards_expiry">
            <UInput id="c-expiry" :model-value="form.expires" size="xl" class="w-40" inputmode="numeric" maxlength="7" :placeholder="t.payment_cards_expiry_format" autocomplete="off" :readonly="locked" @input="write('expires', expiryText)($event)" @blur="tidy('expires', expiryText)($event)" />
          </UFormField>
          <UFormField :label="t.payment_cards_bank" :help="cards.banksFailed ? t.payment_cards_bank_unavailable : undefined">
            <div class="flex items-center gap-3">
              <USelectMenu id="c-bank" v-model="bank" value-key="value" :items="banks" size="xl" class="flex-1 min-w-0" :disabled="locked || !cards.banks" virtualize />
              <img v-if="bankOf(form.bank)?.logo" :src="bankOf(form.bank).logo" alt="" class="max-h-9 max-w-20 bg-white rounded p-1">
            </div>
          </UFormField>
          <div v-if="form.issued" id="c-issued" class="rounded-lg bg-muted p-4 space-y-3">
            <p class="font-semibold text-highlighted">{{ t.payment_cards_new_key }}</p>
            <div class="flex items-center gap-2">
              <code id="c-code" class="flex-1 min-w-0 break-all text-highlighted">{{ form.issued }}</code>
              <CopyButton :copy="copyCode" :label="t.vault_copy.replace('#what#', t.payment_cards_key)" />
            </div>
            <p class="text-sm">{{ t.payment_cards_new_key_help }}</p>
            <UCheckbox id="c-saved" v-model="form.saved" size="xl" :label="t.payment_cards_key_saved" />
          </div>
        </template>
      </form>
    </template>
    <template #footer>
      <template v-if="cards.view === 'list'">
        <UButton v-if="cards.hasPasskey && cards.rows.length" id="cards-vault" size="lg" class="min-h-11" color="neutral" variant="outline" :icon="cards.unlocked ? 'i-lucide-lock' : 'i-lucide-lock-open'" :disabled="cards.busy" @click="actions.toggleVault()">{{ cards.unlocked ? t.payment_cards_lock : t.payment_cards_unlock }}</UButton>
        <UButton v-if="canAdd" id="cards-add" size="lg" class="min-h-11" icon="i-lucide-plus" :disabled="cards.busy" @click="actions.add()">{{ t.payment_cards_new }}</UButton>
      </template>
      <template v-else>
        <UButton id="cards-back" size="lg" class="min-h-11" color="neutral" variant="ghost" :disabled="cards.busy" @click="actions.back()">{{ locked ? t.close : t.cancel }}</UButton>
        <UButton v-if="cards.view === 'delete'" id="cards-remove" size="lg" class="min-h-11" color="error" :loading="cards.busy" @click="actions.remove()">{{ t.delete }}</UButton>
        <UButton v-else-if="!locked" id="cards-ok" type="submit" form="card-form" size="lg" class="min-h-11" :loading="cards.busy">{{ cards.view === 'unlock' ? t.payment_cards_unlock : t.save }}</UButton>
      </template>
    </template>
  </USlideover>
</template>
