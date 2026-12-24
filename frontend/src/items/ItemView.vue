<script setup>
import { computed, ref, watch } from 'vue'
import CopyButton from '../shared/CopyButton.vue'
import FolderPath from './FolderPath.vue'
import FieldTools from './FieldTools.vue'
import ItemIcon from './ItemIcon.vue'
import LaprPanel from './LaprPanel.vue'
import { renderDescription } from './description.js'
import { openableUrl } from './flow.js'
import { laprColor } from './lapr.js'
import LoadingBones from '../frame/LoadingBones.vue'
import StrengthMeter from './StrengthMeter.vue'
import { colorOf, tint } from './folders.js'

const props = defineProps({
  config: { type: Object, required: true },
  state: { type: Object, required: true },
  flow: { type: Object, required: true }
})
const { config, flow } = props
const state = props.state
const t = config.texts

const item = computed(() => state.item)
const row = computed(() => state.rows.find(other => other.id === state.openId))
const label = computed(() => item.value?.label || row.value?.label || (item.value?.denied ? t.vault_reserved : ''))
const position = computed(() => state.rows.findIndex(other => other.id === state.openId))
const folder = computed(() => flow.folder(item.value?.folder ?? 0))
const lock = computed(() => state.live.locks[state.openId])
const viewers = computed(() => state.live.viewers[state.openId])
const readOnly = computed(() => folder.value?.readOnly === true)
const path = computed(() => flow.path(item.value?.folder ?? 0))
const website = computed(() => openableUrl(item.value?.url ?? ''))
const renewal = computed(() => {
  const due = item.value?.renewal
  return due && due.date !== ''
    ? { late: due.state === 'expired', soon: due.state === 'soon', text: (due.state === 'expired' ? t.vault_renew_overdue : t.vault_renew_on).replace('#date#', due.date) }
    : null
})
const quality = computed(() => {
  const value = item.value
  if (value.breached) return { text: t.vault_password_breached, class: 'text-error' }
  if (value.weak) return { text: t.vault_password_weak, class: 'text-error' }
  if (value.reused) return { text: t.vault_password_reused, class: 'text-warning' }
  if (value.unassessed) return { text: t.vault_password_unassessed, class: 'text-muted' }
  return null
})
const classicUrl = () => 'index.php?' + new URLSearchParams({
  page: 'items', group: item.value?.folder || state.folderId, id: state.openId, ui: 'classic-once'
})
const dialog = (type, label, icon, extra = {}) => ({ label, icon, onSelect: () => flow.actions.open(type), ...extra })
const actions = computed(() => {
  const { canCopy, canMove, canDelete, ready } = item.value
  return [
    [
      { label: t.vault_copy_link, icon: 'i-lucide-link', onSelect: () => flow.actions.copyLink() },
      { label: item.value.followed ? t.vault_unfollow : t.vault_follow, icon: item.value.followed ? 'i-lucide-bell-off' : 'i-lucide-bell', onSelect: () => flow.actions.follow() },
      !config.user.readOnly && dialog('share', t.vault_share, 'i-lucide-mail'),
      config.settings.secureSend && ready && dialog('send', t.secure_send_send_a_secret, 'i-lucide-send')
    ],
    [
      canCopy && ready && dialog('copy', t.vault_copy_item, 'i-lucide-copy-plus'),
      canMove && dialog('move', t.vault_move, 'i-lucide-folder-input'),
      canDelete && dialog('delete', t.delete, 'i-lucide-trash-2', { color: 'error' })
    ],
    [{ label: t.vault_classic_page, icon: 'i-lucide-external-link', to: classicUrl() }]
  ].map(group => group.filter(Boolean)).filter(group => group.length > 0)
})

// The category chosen as the template takes the place of the login, the password and the address
const template = computed(() => item.value.fields.filter(field => field.categoryId === item.value.template))
const otherFields = computed(() => item.value.fields.filter(field => !template.value.includes(field)))
const fieldText = field => field.unreadable ? '?' : field.masked && !shown.value[field.id] ? '••••••••' : field.value

const sections = computed(() => {
  const value = item.value
  const count = (title, list) => `${title} (${list.length})`
  return [
    value.description !== '' && { value: 'description', label: t.description, icon: 'i-lucide-text' },
    otherFields.value.length > 0 && { value: 'fields', label: count(t.fields, otherFields.value), icon: 'i-lucide-list' },
    value.files.length > 0 && { value: 'files', label: count(t.attachments, value.files), icon: 'i-lucide-paperclip' },
    value.passkeys.length > 0 && { value: 'passkeys', label: count(t.webauthn_passkeys, value.passkeys), icon: 'i-lucide-fingerprint' },
    { value: 'about', label: t.vault_about, icon: 'i-lucide-info' },
    state.oldPasswords.length > 0 && { value: 'old', label: count(t.vault_old_passwords, state.oldPasswords), icon: 'i-lucide-rotate-ccw-key' },
    (state.history.length > 0 || canAddHistory.value) && { value: 'history', label: t.history, icon: 'i-lucide-history' }
  ].filter(Boolean)
})
const canAddHistory = computed(() => config.settings.manualHistory && item.value.canEdit)
const open = ref([])
const shown = ref({})
const asked = ref(false)
watch(() => state.openId, () => {
  open.value = ['description', 'fields', 'files', 'passkeys']
  shown.value = {}
  asked.value = false
}, { immediate: true })

const show = what => t.vault_show.replace('#what#', what)
const hide = what => t.vault_hide.replace('#what#', what)
const copyLabel = what => t.vault_copy.replace('#what#', what)
const request = async () => { asked.value = await flow.requestAccess() }

// Rebuilt when the item changes: the sanitized nodes are inserted as they are, never as a string
const vDescription = {
  mounted: (element, { value }) => element.replaceChildren(renderDescription(value, window.DOMPurify)),
  updated: (element, { value, oldValue }) => {
    if (value !== oldValue) {
      element.replaceChildren(renderDescription(value, window.DOMPurify))
    }
  }
}
</script>

<template>
  <article class="@container pb-10" :aria-busy="state.itemLoading && !item">
    <header class="sticky top-0 z-10 bg-default border-b border-default px-2 sm:px-5 py-2 flex items-center gap-1">
      <UButton id="back" class="lg:hidden size-11 justify-center" icon="i-lucide-arrow-left" color="neutral" variant="ghost" :aria-label="t.vault_back" @click="flow.closeItem()" />
      <UButton
        v-if="config.settings.favorites && !config.user.readOnly && item && !item.denied"
        id="favorite" class="size-11 justify-center" icon="i-lucide-star"
        :color="item.favorite ? 'warning' : 'neutral'" :variant="item.favorite ? 'soft' : 'ghost'"
        :aria-pressed="item.favorite" :aria-label="item.favorite ? t.unfavorite : t.favorite" @click="flow.toggleFavorite()"
      />
      <UButton id="previous" class="max-lg:hidden size-11 justify-center" icon="i-lucide-chevron-up" color="neutral" variant="ghost" :aria-label="t.item_view_previous_item" :disabled="position < 1" @click="flow.step(-1)" />
      <UButton id="next" class="max-lg:hidden size-11 justify-center" icon="i-lucide-chevron-down" color="neutral" variant="ghost" :aria-label="t.item_view_next_item" :disabled="position < 0 || position === state.rows.length - 1" @click="flow.step(1)" />
      <span class="flex-1" />
      <template v-if="item && !item.denied">
        <UDropdownMenu :items="actions" :content="{ align: 'end' }" size="xl">
          <UButton id="item-actions" icon="i-lucide-ellipsis" color="neutral" variant="ghost" class="size-11 justify-center" :aria-label="t.vault_other_actions" />
        </UDropdownMenu>
        <UButton v-if="item.canEdit" id="edit" icon="i-lucide-pencil" size="lg" class="min-h-11" @click="flow.editItem()">{{ t.vault_edit }}</UButton>
      </template>
    </header>

    <div class="px-4 sm:px-6 pt-5">
      <div v-if="state.itemError" class="py-10 text-center">
        <UIcon name="i-lucide-circle-alert" class="size-10 text-error mx-auto" />
        <p id="item-error" class="mt-2 mb-4 text-highlighted whitespace-pre-line">{{ state.itemNeedsClassicPage ? t.vault_needs_classic : state.itemError }}</p>
        <UButton v-if="state.itemNeedsClassicPage" size="xl" :to="classicUrl()">{{ t.vault_classic_page }}</UButton>
      </div>
      <template v-else>
        <div id="item-top" class="tp-tint-bar tp-tint-ink rounded-2xl flex items-center gap-4 p-4 sm:p-5" :style="tint(colorOf(state.openId)).style">
          <div class="flex-1 min-w-0">
            <h2 id="item-label" class="text-2xl font-bold text-balance break-words">{{ label }}</h2>
            <USkeleton v-if="!item && !label" class="tp-late bg-accented h-6 w-48" aria-hidden="true" />
            <FolderPath v-if="path.length" id="item-path" class="mt-0.5" :folders="path" :label="t.folders" :open="flow.openFolder" style="color: inherit" />
          </div>
          <ItemIcon :icon="item?.icon ?? row?.icon" fallback="i-lucide-key-round" class="size-10! shrink-0 text-4xl leading-none" />
        </div>
        <LoadingBones v-if="!item" id="item-bones" class="mt-5" shape="details" :count="4" :label="t.loading" />
      </template>

      <template v-if="item && item.denied">
        <div id="denied" class="mt-6 rounded-lg border border-default p-6 text-center">
          <UIcon name="i-lucide-lock" class="size-10 text-dimmed mx-auto" />
          <p class="mt-2 text-lg font-semibold text-highlighted">{{ t.vault_denied_title }}</p>
          <p v-if="item.restrictedTo.length" class="text-muted mt-1">{{ t.vault_denied_help.replace('#names#', item.restrictedTo.join(', ')) }}</p>
          <UButton id="request" class="mt-4" size="xl" :disabled="asked" @click="request">{{ asked ? t.vault_request_sent : t.request_access }}</UButton>
        </div>
      </template>

      <template v-else-if="item">
        <div class="flex flex-wrap gap-2 mt-4 empty:hidden">
          <UBadge v-if="lock" id="item-lock" color="warning" variant="subtle" size="lg" icon="i-lucide-lock">{{ t.ws_being_edited_by }} {{ lock.name }}</UBadge>
          <UBadge v-if="viewers" id="item-viewers" color="neutral" variant="subtle" size="lg" icon="i-lucide-users-round">{{ t.item_viewed_by }} {{ viewers.names.join(', ') }}</UBadge>
          <UBadge v-if="readOnly" color="neutral" variant="subtle" size="lg" icon="i-lucide-eye">{{ t.read_only }}</UBadge>
          <UBadge v-if="item.lapr.managed" id="item-managed" :color="laprColor(item.lapr.status)" variant="subtle" size="lg" icon="i-lucide-refresh-cw">{{ t.vault_managed }}</UBadge>
          <UBadge v-if="item.lapr.credential" color="info" variant="subtle" size="lg" icon="i-lucide-server">{{ t.lapr_badge_credential }}</UBadge>
          <UBadge v-if="renewal" :color="renewal.late ? 'error' : renewal.soon ? 'warning' : 'neutral'" variant="subtle" size="lg" icon="i-lucide-calendar-clock">{{ renewal.text }}</UBadge>
        </div>
        <UAlert v-if="item.corrupted" class="mt-4" color="error" variant="subtle" icon="i-lucide-triangle-alert" :title="item.corrupted" :ui="{ title: 'text-highlighted' }" />
        <UAlert v-if="!item.ready" id="not-ready" class="mt-4" color="info" variant="subtle" icon="i-lucide-hourglass" :title="t.vault_not_ready" :ui="{ title: 'text-highlighted' }" />
        <UAlert v-if="item.passwordProblem" class="mt-4" color="error" variant="subtle" icon="i-lucide-triangle-alert" :title="item.passwordProblem" :ui="{ title: 'text-highlighted' }" />
        <UAlert v-if="item.fieldsProblem" class="mt-4" color="warning" variant="subtle" icon="i-lucide-triangle-alert" :title="t.decryption_failed_for_some_fields" :ui="{ title: 'text-highlighted' }" />

        <dl v-if="template.length > 0" id="item-template" class="mt-5 rounded-lg border border-default divide-y divide-default">
          <div v-for="field in template" :key="field.id" class="row">
            <div class="pair"><dt>{{ field.title }}</dt><dd class="whitespace-pre-line" :class="field.masked && 'font-mono'">{{ fieldText(field) }}</dd></div>
            <FieldTools v-model:shown="shown[field.id]" :texts="t" :field="field" :copy="flow.copy" />
          </div>
        </dl>
        <dl v-else class="mt-5 rounded-lg border border-default divide-y divide-default">
          <div v-if="item.login" class="row">
            <div class="pair"><dt>{{ t.vault_login }}</dt><dd id="item-login">{{ item.login }}</dd></div>
            <CopyButton :copy="() => flow.copy(item.login, t.vault_login)" :label="copyLabel(t.vault_login)" />
          </div>
          <div class="row">
            <div class="pair">
              <dt>{{ t.index_password }}</dt>
              <dd>
                <span v-if="!item.hasPassword" class="text-muted">{{ item.passwordIsPasskey ? t.webauthn_password_replaced : t.password_is_empty }}</span>
                <span v-else id="item-password" class="font-mono whitespace-pre-wrap" aria-live="polite">{{ state.secret || '••••••••••••' }}</span>
                <StrengthMeter v-if="item.hasPassword && item.strength" id="item-strength" class="mt-2 max-w-80" :strength="item.strength" :texts="t" />
                <span v-if="item.hasPassword && quality" id="item-quality" class="block text-sm" :class="quality.class">{{ quality.text }}</span>
              </dd>
            </div>
            <template v-if="item.hasPassword">
              <UButton
                id="show-password" :icon="state.secret ? 'i-lucide-eye-off' : 'i-lucide-eye'" color="neutral" variant="ghost" class="size-11 justify-center"
                :aria-label="state.secret ? hide(t.index_password) : show(t.index_password)" @click="state.secret ? flow.hideSecret() : flow.showSecret()"
              />
              <CopyButton id="copy-password" :copy="() => flow.copyPassword(item.id)" :label="copyLabel(t.index_password)" />
            </template>
          </div>
          <div v-if="state.otp" class="row">
            <div class="pair">
              <dt>{{ t.otp_code }}</dt>
              <dd class="flex items-center gap-3">
                <span id="item-otp" class="font-mono text-xl font-semibold text-highlighted">{{ state.otp.code.replace(/^(\d{3})(\d{3})$/, '$1 $2') }}</span>
                <span class="flex items-center gap-1.5 text-sm" :class="state.otp.left < 7 ? 'text-error' : 'text-muted'">
                  <svg viewBox="0 0 20 20" class="size-5 -rotate-90" aria-hidden="true">
                    <circle cx="10" cy="10" r="8" fill="none" stroke="currentColor" stroke-opacity=".2" stroke-width="3" />
                    <circle cx="10" cy="10" r="8" fill="none" stroke="currentColor" stroke-width="3" :pathLength="state.otp.period" :stroke-dasharray="`${state.otp.left} ${state.otp.period}`" />
                  </svg>{{ state.otp.left }} s
                </span>
              </dd>
            </div>
            <CopyButton :copy="() => flow.copy(state.otp.code, t.otp_code, true)" :label="copyLabel(t.otp_code)" />
          </div>
          <div v-if="item.email" class="row">
            <div class="pair"><dt>{{ t.email }}</dt><dd>{{ item.email }}</dd></div>
            <CopyButton :copy="() => flow.copy(item.email, t.email)" :label="copyLabel(t.email)" />
          </div>
          <div v-if="item.url" class="row">
            <div class="pair"><dt>{{ t.vault_web_address }}</dt><dd id="item-url">{{ item.url }}</dd></div>
            <UButton v-if="website" id="open-website" icon="i-lucide-external-link" color="neutral" variant="ghost" class="size-11 justify-center" :to="website" target="_blank" rel="noopener noreferrer" :aria-label="t.open_website" />
            <CopyButton :copy="() => flow.copy(item.url, t.vault_web_address)" :label="copyLabel(t.vault_web_address)" />
          </div>
        </dl>
        <LaprPanel :texts="t" :lapr="item.lapr" :rotating="state.rotating.includes(item.id)" @rotate="flow.actions.open('rotate')" />

        <UAccordion v-model="open" class="mt-4" type="multiple" :items="sections" :ui="{ trigger: 'text-base font-semibold min-h-12', body: 'text-base pb-5' }">
          <template #body="{ item: section }">
            <div v-if="section.value === 'description'" id="item-description" v-description="item.description" class="description article" />

            <dl v-else-if="section.value === 'fields'" id="item-fields" class="grid @xl:grid-cols-2 gap-x-8 gap-y-3">
              <div v-for="field in otherFields" :key="field.id" class="flex items-center gap-1" :class="field.long && '@xl:col-span-2'">
                <div class="flex-1 min-w-0">
                  <dt class="text-sm text-muted">{{ field.category ? `${field.category} › ${field.title}` : field.title }}</dt>
                  <dd class="text-highlighted break-words whitespace-pre-line" :class="field.masked && 'font-mono'">{{ fieldText(field) }}</dd>
                </div>
                <FieldTools v-model:shown="shown[field.id]" :texts="t" :field="field" :copy="flow.copy" />
              </div>
            </dl>

            <ul v-else-if="section.value === 'files'" class="grid @xl:grid-cols-2 gap-3">
              <li v-for="file in item.files" :key="file.id" class="flex items-center gap-3 rounded-lg border border-default ps-3 py-1">
                <UIcon name="i-lucide-file-text" class="size-5 text-muted shrink-0" />
                <span class="flex-1 min-w-0"><span class="block truncate" :title="file.name">{{ file.name }}</span><span class="text-sm text-muted">{{ file.size }}</span></span>
                <UButton v-if="file.isImage" icon="i-lucide-eye" color="neutral" variant="ghost" class="see-image size-11 justify-center" :aria-label="`${t.see} : ${file.name}`" @click="flow.actions.seeImage(file)" />
                <UButton icon="i-lucide-download" color="neutral" variant="ghost" class="size-11 justify-center" :to="file.url" target="_blank" :aria-label="`${t.download} : ${file.name}`" />
              </li>
            </ul>

            <ul v-else-if="section.value === 'passkeys'" class="space-y-3">
              <li v-for="key in item.passkeys" :key="key.id" class="flex items-center gap-2">
                <div class="flex-1 min-w-0 break-words">
                  <span class="block text-highlighted">{{ key.site }}<template v-if="key.user">, {{ key.user }}</template></span>
                  <span class="text-sm text-muted">{{ t.vault_passkey_created.replace('#date#', key.created) }}<template v-if="key.used">. {{ t.webauthn_last_used }} : {{ key.used }}</template></span>
                </div>
                <UButton v-if="item.canEdit" icon="i-lucide-trash-2" color="error" variant="ghost" class="delete-passkey size-11 justify-center" :aria-label="`${t.webauthn_delete} : ${key.site}`" @click="flow.actions.openPasskey(key)" />
              </li>
            </ul>

            <div v-else-if="section.value === 'about'" id="item-about" class="space-y-3">
              <p v-if="item.restrictedNames.length">{{ t.vault_restricted_to.replace('#names#', item.restrictedNames.join(', ')) }}</p>
              <p v-if="item.tags.length" class="flex flex-wrap gap-2"><UBadge v-for="tag in item.tags" :key="tag" color="neutral" variant="soft" size="lg">{{ tag }}</UBadge></p>
              <p v-if="item.articles.length">{{ t.vault_articles }} : <template v-for="(article, index) in item.articles" :key="article.id">{{ index ? ', ' : '' }}<a class="text-primary underline" :href="`index.php?page=kb&id=${article.id}`">{{ article.label }}</a></template></p>
              <p v-if="item.author" class="text-muted">{{ t.vault_created_by.replace('#name#', item.author) }}</p>
              <p v-if="item.followed" id="item-followed" class="text-muted">{{ t.vault_followed }}</p>
              <p class="text-muted">{{ t.item_view_viewed_times.replace('%s', item.views) }}</p>
            </div>

            <ul v-else-if="section.value === 'old'" id="old-passwords" class="divide-y divide-default">
              <li v-for="(old, index) in state.oldPasswords" :key="index" class="flex items-center gap-1 py-1">
                <span class="flex-1 min-w-0"><span class="block font-mono text-highlighted break-words whitespace-pre-wrap">{{ shown['old' + index] ? old.value : '••••••••' }}</span><span class="text-sm text-muted">{{ t.vault_old_password_date.replace('#date#', old.date) }}</span></span>
                <UButton :icon="shown['old' + index] ? 'i-lucide-eye-off' : 'i-lucide-eye'" color="neutral" variant="ghost" class="size-11 justify-center" :aria-label="shown['old' + index] ? hide(old.date) : show(old.date)" @click="shown['old' + index] = !shown['old' + index]" />
                <CopyButton :copy="() => flow.copy(old.value, t.index_password, true)" :label="copyLabel(old.date)" />
              </li>
            </ul>

            <template v-else>
              <UButton v-if="canAddHistory" id="add-history" icon="i-lucide-plus" size="lg" color="neutral" variant="outline" class="min-h-11 mb-4" @click="flow.actions.open('history')">{{ t.history_insert_entry }}</UButton>
              <ol id="item-history" class="space-y-3">
                <li v-for="(entry, index) in state.history" :key="index">
                  <span class="block text-highlighted">{{ entry.action }}</span>
                  <span v-if="entry.detail" class="block text-sm whitespace-pre-line break-words">{{ entry.detail }}</span>
                  <span class="text-sm text-muted">{{ entry.who }}, {{ entry.date }}<template v-if="entry.api"> ({{ t.vault_by_api }})</template></span>
                </li>
              </ol>
            </template>
          </template>
        </UAccordion>
      </template>
    </div>
  </article>
</template>

<style scoped>
@reference "./main.css";

.row {
  @apply flex items-center gap-1 ps-4 pe-1 min-h-14 py-1.5;
}

.pair {
  @apply flex-1 min-w-0 @md:flex @md:items-center;
}

.row dt {
  @apply @md:w-40 shrink-0 text-sm text-muted;
}

.row dd {
  @apply flex-1 min-w-0 text-highlighted break-words;
}
</style>
