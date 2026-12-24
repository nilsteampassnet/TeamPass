<script setup>
import { computed } from 'vue'
import CopyButton from '../shared/CopyButton.vue'
import ItemIcon from '../items/ItemIcon.vue'
import { renderDescription } from '../items/description.js'
import { openableUrl } from '../items/flow.js'
import LoadingBones from '../frame/LoadingBones.vue'

const props = defineProps({
  texts: { type: Object, required: true },
  state: { type: Object, required: true },
  flow: { type: Object, required: true },
  link: { type: Function, required: true }
})
const t = props.texts
const { flow } = props
const row = computed(() => props.state.rows.find(other => other.id === props.state.openId))
const item = computed(() => props.state.item)
const website = computed(() => openableUrl(item.value.url))
const copyLabel = what => t.vault_copy.replace('#what#', what)

// The sanitized nodes are inserted as they are, never as a string
const describe = (element, { value }) => element.replaceChildren(renderDescription(value, window.DOMPurify))
const vDescription = {
  mounted: describe,
  updated: (element, binding) => { if (binding.value !== binding.oldValue) describe(element, binding) }
}
</script>

<template>
  <article v-if="row" class="pb-10" :aria-busy="!item && !state.itemProblem">
    <header class="sticky top-0 z-10 bg-default border-b border-default px-2 sm:px-4 min-h-15 flex items-center gap-1">
      <UButton id="back" class="lg:hidden size-11 justify-center" icon="i-lucide-arrow-left" color="neutral" variant="ghost" :aria-label="t.vault_back" @click="flow.closeItem()" />
      <span class="flex-1" />
      <UButton id="open-item" :to="link(row)" size="lg" class="min-h-11" icon="i-lucide-external-link">{{ t.favorites_open_item }}</UButton>
      <UButton id="close-item" class="max-lg:hidden size-11 justify-center" icon="i-lucide-x" color="neutral" variant="ghost" :aria-label="t.close" :title="t.close" @click="flow.closeItem()" />
    </header>
    <div class="px-4 sm:px-6 pt-5">
      <div class="flex items-center gap-4">
        <span class="grid place-items-center size-14 rounded-xl bg-primary/10 text-primary shrink-0 text-2xl"><ItemIcon :icon="row.icon" fallback="i-lucide-key-round" /></span>
        <div class="min-w-0">
          <h2 id="item-label" class="text-2xl font-bold text-highlighted text-balance break-words">{{ row.label }}</h2>
          <p class="text-muted text-sm mt-0.5 break-words">{{ row.path }}</p>
        </div>
      </div>
      <UAlert v-if="state.itemProblem" id="item-problem" class="mt-6" color="warning" variant="subtle" icon="i-lucide-lock" :title="state.itemProblem" :ui="{ title: 'text-base whitespace-pre-line' }" />
      <LoadingBones v-else-if="!item" id="item-bones" class="mt-6" shape="details" :count="4" :label="t.loading" />
      <template v-else>
        <dl class="mt-6 rounded-lg border border-default divide-y divide-default">
          <div v-if="item.login" class="flex items-center gap-1 ps-4 pe-1 py-1.5">
            <div class="flex-1 min-w-0">
              <dt class="text-sm text-muted">{{ t.vault_login }}</dt>
              <dd id="item-login" class="text-highlighted break-all">{{ item.login }}</dd>
            </div>
            <CopyButton id="copy-login" :copy="() => flow.copy(item.login, t.vault_login)" :label="copyLabel(t.vault_login)" />
          </div>
          <div class="flex items-center gap-1 ps-4 pe-1 py-1.5">
            <div class="flex-1 min-w-0">
              <dt class="text-sm text-muted">{{ t.index_password }}</dt>
              <dd id="item-password" class="text-highlighted break-all whitespace-pre-wrap" :class="state.secret && 'font-mono'">
                <span v-if="item.passwordProblem" class="text-error">{{ item.passwordProblem }}</span>
                <span v-else-if="!item.hasPassword" class="text-muted">{{ t.password_is_empty }}</span>
                <template v-else>{{ state.secret || '••••••••••' }}</template>
              </dd>
            </div>
            <template v-if="item.hasPassword && !item.passwordProblem">
              <UButton
                id="show-password" class="size-11 justify-center" color="neutral" variant="ghost" :icon="state.secret ? 'i-lucide-eye-off' : 'i-lucide-eye'"
                :aria-label="(state.secret ? t.vault_hide : t.vault_show).replace('#what#', t.index_password)" @click="state.secret ? flow.hideSecret() : flow.showSecret()"
              />
              <CopyButton id="copy-password" :copy="() => flow.copyPassword(item.id)" :label="copyLabel(t.index_password)" />
            </template>
          </div>
          <div v-if="item.url" class="flex items-center gap-1 ps-4 pe-1 py-1.5">
            <div class="flex-1 min-w-0">
              <dt class="text-sm text-muted">{{ t.vault_web_address }}</dt>
              <dd id="item-url" class="break-all">
                <a v-if="website" :href="website" target="_blank" rel="noopener noreferrer" class="text-primary underline">{{ item.url }}</a>
                <span v-else class="text-highlighted">{{ item.url }}</span>
              </dd>
            </div>
            <CopyButton :copy="() => flow.copy(item.url, t.vault_web_address)" :label="copyLabel(t.vault_web_address)" />
          </div>
        </dl>
        <p v-if="item.tags.length" class="mt-4 flex flex-wrap gap-2" :aria-label="t.tags">
          <UBadge v-for="tag in item.tags" :key="tag" color="neutral" variant="soft" size="lg" icon="i-lucide-tag">{{ tag }}</UBadge>
        </p>
        <section v-if="item.description" class="mt-6">
          <h3 class="font-semibold text-highlighted">{{ t.description }}</h3>
          <div id="item-description" v-description="item.description" class="description article mt-1" />
        </section>
      </template>
    </div>
  </article>
</template>
