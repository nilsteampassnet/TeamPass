<script setup>
import { computed } from 'vue'

const props = defineProps({
  config: { type: Object, required: true },
  state: { type: Object, required: true },
  flow: { type: Object, required: true },
  names: { type: Object, required: true }
})
const { config, flow, names } = props
const { features } = config
const t = config.texts
const filters = computed(() => props.state.filters)

const choices = group => Object.entries(names[group]).map(([value, label]) => ({ value: group === 'classification' ? Number(value) : value, label }))
const scopes = [
  { value: 'any', label: t.search_scope_any },
  { value: 'shared', label: t.search_scope_shared },
  { value: 'personal', label: t.search_scope_personal }
]
// An empty value is not a choice for the list
const scope = computed({
  get: () => filters.value.scope || 'any',
  set: value => { filters.value.scope = value === 'any' ? '' : value }
})
const customFields = computed(() => [{ value: 0, label: t.search_custom_field_any }, ...props.state.options.customFields])

let typing = null
const findFolders = term => {
  clearTimeout(typing)
  typing = setTimeout(() => flow.findFolders(term), 250)
}
// Closed at first, unless one of their filters is in use
const used = (...keys) => keys.some(key => Array.isArray(filters.value[key]) ? filters.value[key].length > 0 : Boolean(filters.value[key]))
const open = {
  classification: used('classification'),
  health: used('health'),
  files: used('attachment', 'attachmentName', 'extensions'),
  dates: used('createdFrom', 'createdTo', 'updatedFrom', 'updatedTo', 'rotationPending', 'rotationAuto')
}
const summary = 'flex items-center min-h-11 px-2.5 rounded-md font-semibold text-highlighted cursor-pointer hover:bg-elevated focus-visible:outline-2 focus-visible:outline-primary'
const group = { item: 'py-1.5 items-center' }
</script>

<template>
  <div class="space-y-1">
    <details id="f-content" open>
      <summary :class="summary">{{ t.search_facet_content }}</summary>
      <div class="px-2.5 pt-1 pb-3 space-y-3">
        <UFormField :label="t.search_folder_filter">
          <USelectMenu
            id="f-folder" v-model="filters.folder" by="value" ignore-filter size="xl" class="w-full" :items="state.options.folders" :loading="state.options.loading"
            :placeholder="t.search_folder_any" :search-input="{ placeholder: t.vault_search_folder }"
            @update:open="opened => { if (opened) flow.findFolders('') }" @update:search-term="findFolders"
          />
        </UFormField>
        <UFormField v-if="state.options.tags.length" :label="t.tags">
          <USelectMenu id="f-tags" v-model="filters.tags" multiple virtualize size="xl" class="w-full" :items="state.options.tags" />
        </UFormField>
        <USelect id="f-scope" v-model="scope" value-key="value" size="xl" class="w-full" :items="scopes" :aria-label="t.search_facet_content" />
        <UCheckbox v-if="features.favourites" id="f-favourites" v-model="filters.favourites" size="xl" class="py-1.5" :label="t.search_favourites" />
        <UCheckbox id="f-recent" v-model="filters.recent" size="xl" class="py-1.5" :label="t.search_recent" />
        <template v-if="state.options.customFields.length">
          <USelect id="f-custom" v-model="filters.customField" value-key="value" size="xl" class="w-full" :items="customFields" :aria-label="t.search_custom_field_any" />
          <UInput id="f-custom-value" v-model="filters.customValue" size="xl" class="w-full" maxlength="100" autocomplete="off" :placeholder="t.search_custom_field_value" :aria-label="t.search_custom_field_value" />
        </template>
      </div>
    </details>

    <details id="f-fields" open>
      <summary :class="summary">{{ t.search_search_in }}</summary>
      <div class="px-2.5 pb-3">
        <UCheckboxGroup v-model="filters.fields" size="xl" :items="choices('fields')" :ui="group" />
      </div>
    </details>

    <details v-if="features.classification" id="f-classification" :open="open.classification">
      <summary :class="summary">{{ t.search_facet_classification }}</summary>
      <div class="px-2.5 pb-3">
        <UCheckboxGroup v-model="filters.classification" size="xl" :items="choices('classification')" :ui="group" />
      </div>
    </details>

    <details v-if="features.health" id="f-health" :open="open.health">
      <summary :class="summary">{{ t.search_facet_health }}</summary>
      <div class="px-2.5 pb-3">
        <UCheckboxGroup v-model="filters.health" size="xl" :items="choices('health')" :ui="group" />
        <p class="mt-1 text-sm text-muted">{{ t.search_scan_required }}</p>
      </div>
    </details>

    <details id="f-files" :open="open.files">
      <summary :class="summary">{{ t.search_facet_attachments }}</summary>
      <div class="px-2.5 pt-1 pb-3 space-y-3">
        <UCheckbox id="f-attachment" v-model="filters.attachment" size="xl" class="py-1.5" :label="t.search_attachment_has" />
        <UInput id="f-attachment-name" v-model="filters.attachmentName" size="xl" class="w-full" maxlength="100" autocomplete="off" :placeholder="t.search_attachment_name" :aria-label="t.search_attachment_name" />
        <UInput id="f-extensions" v-model="filters.extensions" size="xl" class="w-full" autocomplete="off" :placeholder="t.search_attachment_extension" :aria-label="t.search_attachment_extension" />
      </div>
    </details>

    <details id="f-dates" :open="open.dates">
      <summary :class="summary">{{ t.search_facet_dates }}</summary>
      <div class="px-2.5 pt-1 pb-3 space-y-3">
        <fieldset v-for="[title, first, last] in [[t.search_created_between, 'createdFrom', 'createdTo'], [t.search_updated_between, 'updatedFrom', 'updatedTo']]" :key="first" class="space-y-2">
          <legend class="text-sm font-medium">{{ title }}</legend>
          <label v-for="[label, key] in [[t.find_from, first], [t.find_until, last]]" :key="key" class="flex items-center gap-2">
            <span class="w-12 shrink-0 text-sm text-muted">{{ label }}</span>
            <UInput :id="'f-' + key" v-model="filters[key]" type="date" size="xl" class="flex-1 min-w-0" />
          </label>
        </fieldset>
        <UCheckbox v-if="features.rotation" id="f-rotation-pending" v-model="filters.rotationPending" size="xl" class="py-1.5" :label="t.search_rotation_flagged" />
        <UCheckbox id="f-rotation-auto" v-model="filters.rotationAuto" size="xl" class="py-1.5" :label="t.search_rotation_auto" />
      </div>
    </details>
  </div>
</template>
