<script setup>
// Who insists at the door, who is stopped, and by which rule.
import { computed, onMounted, reactive, ref, watch } from 'vue'
import DialogTitle from '../frame/DialogTitle.vue'
import Fields from './Fields.vue'
import Rules from './Rules.vue'
import { fill } from './flow.js'
import { changedFields, count, fieldsOf, isAddress } from './pages.js'

const props = defineProps({
  config: { type: Object, required: true },
  state: { type: Object, required: true },
  flow: { type: Object, required: true },
  done: { type: Function, required: true }
})
const { state, flow } = props
const t = props.config.texts
const VIEW = 'blocks'
// From that many failures, blocking is what is proposed first
const MANY = 50
const LISTS = [{ id: 'blacklist', key: 'black', icon: 'i-lucide-ban' }, { id: 'whitelist', key: 'white', icon: 'i-lucide-shield-check' }]

const page = computed(() => state.pages[VIEW])
const isOn = key => page.value.rules.find(({ id }) => id === key).on
const lists = computed(() => LISTS.map(list => ({ ...list, on: isOn(list.key), entries: page.value.addresses.filter(entry => entry.list === list.id) })))
const language = document.documentElement.lang || undefined
const time = seconds => new Date(seconds * 1000).toLocaleString(language, { weekday: 'short', hour: '2-digit', minute: '2-digit' })
const isLoud = entry => entry.tries >= MANY && !entry.blocked && !entry.known

const put = async (list, ip, note) => {
  const wasOff = list === 'blacklist' && !isOn('black')
  const answer = await flow.changeAddress({ list, ip, note, keep: true })
  if (answer) props.done(fill(list === 'blacklist' ? t.pilot_address_blocked : t.pilot_address_allowed, { ip }), answer.batch, wasOff ? t.pilot_address_list_on : undefined)
  return answer !== null
}
const block = entry => put('blacklist', entry.ip, count(t, 'pilot_address_note', entry.tries))
const remove = async ({ list, ip }) => {
  const answer = await flow.changeAddress({ list, ip, note: '', keep: false })
  if (answer) props.done(fill(t.pilot_address_removed, { ip }), answer.batch)
}
const free = async lock => {
  if (await flow.free(lock)) props.done(fill(t.pilot_freed, { who: lock.value }), null, '')
}

// ---- an address typed
const adding = ref(false)
const form = reactive({ ip: '', list: 'blacklist', note: '' })
const add = () => { Object.assign(form, { ip: '', list: 'blacklist', note: '' }); adding.value = true }
const store = async () => {
  if (isAddress(form.ip) && await put(form.list, form.ip.trim(), form.note.trim())) adding.value = false
}
const wish = () => {
  if (!state.wish?.add) return
  state.wish = null
  add()
}
watch(() => state.wish, wish)
onMounted(wish)

// ---- the proxy, only when there is one, or when the draft says so
const hasProxy = computed(() => (state.rules[VIEW].proxy?.knobs.proxy ?? (page.value.usesProxy ? 'reverse_proxy' : 'direct')) === 'reverse_proxy')
const draft = computed({ get: () => state.fields[VIEW], set: value => { state.fields[VIEW] = value } })
const changed = computed(() => changedFields(fieldsOf(page.value), draft.value))
const save = async () => {
  const answer = await flow.writeFields(VIEW, changed.value)
  if (answer) props.done(t.pilot_fields_saved, answer.batch)
}
</script>

<template>
  <div class="space-y-5">
    <div class="grid grid-cols-1 @4xl:grid-cols-[minmax(0,1.5fr)_minmax(0,1fr)] gap-5 items-start">
      <section class="rounded-2xl border border-default bg-default p-5">
        <h2 class="text-lg font-semibold text-highlighted">{{ t.pilot_insist }} <span class="text-base font-normal text-muted">{{ t.pilot_insist_help }}</span></h2>
        <p v-if="!page.tries.length" class="mt-2 text-muted">{{ t.pilot_insist_none }}</p>
        <ul v-else id="tries" class="mt-1 divide-y divide-default">
          <li v-for="entry in page.tries" :key="entry.ip" class="py-3 flex flex-wrap items-center gap-x-4 gap-y-2">
            <span class="min-w-14 text-end text-3xl font-bold tabular-nums" :class="isLoud(entry) ? 'text-error' : 'text-highlighted'">{{ entry.tries }}</span>
            <span class="flex-1 min-w-44"><b class="text-highlighted break-all">{{ entry.ip }}</b><span class="block text-sm text-muted break-words">{{ time(entry.last) }}, {{ entry.logins > 1 ? fill(t.pilot_on_accounts, { n: entry.logins }) : fill(t.pilot_on_account, { login: entry.login }) }}</span><span v-if="entry.known" class="block text-sm text-highlighted">{{ t.pilot_someone_there }}</span></span>
            <UBadge v-if="entry.blocked" color="success" variant="soft" size="lg" icon="i-lucide-check">{{ t.pilot_blocked }}</UBadge>
            <UBadge v-else-if="entry.allowed" color="neutral" variant="soft" size="lg">{{ t.pilot_allowed }}</UBadge>
            <UButton v-else-if="entry.canBlock" size="lg" :color="isLoud(entry) ? 'primary' : 'neutral'" :variant="isLoud(entry) ? 'solid' : 'outline'" icon="i-lucide-ban" :disabled="state.busy !== ''" @click="block(entry)">{{ t.pilot_block }}</UButton>
          </li>
        </ul>
      </section>
      <section class="rounded-2xl border border-default bg-default p-5">
        <h2 class="text-lg font-semibold text-highlighted">{{ t.pilot_at_the_door }}</h2>
        <p v-if="!page.locks.length" class="mt-2 text-muted">{{ t.pilot_at_the_door_none }}</p>
        <ul v-else id="locks" class="mt-1 divide-y divide-default">
          <li v-for="lock in page.locks" :key="lock.source + lock.value" class="py-3 flex flex-wrap items-center gap-3">
            <UIcon :name="lock.source === 'login' ? 'i-lucide-user' : 'i-lucide-map-pin'" class="size-5 text-primary shrink-0" />
            <span class="flex-1 min-w-32"><b class="text-highlighted break-all">{{ lock.value }}</b><span class="block text-sm text-muted">{{ fill(t.pilot_until, { time: time(lock.until) }) }}</span></span>
            <UButton size="lg" color="neutral" variant="outline" icon="i-lucide-lock-open" :disabled="state.busy !== ''" @click="free(lock)">{{ t.pilot_unlock }}</UButton>
          </li>
        </ul>
      </section>
    </div>

    <section class="rounded-2xl border border-default bg-default p-5">
      <div class="flex justify-end mb-3"><p class="flex-1 self-center text-muted">{{ fill(t.pilot_address_mine, { ip: page.mine }) }}</p><UButton id="add-address" size="lg" icon="i-lucide-plus" @click="add">{{ t.pilot_add_address }}</UButton></div>
      <div class="grid grid-cols-1 @3xl:grid-cols-2 gap-x-8 gap-y-5">
        <div v-for="list in lists" :key="list.id">
          <h2 class="text-lg font-semibold text-highlighted flex items-center gap-2"><UIcon :name="list.icon" class="size-5 text-primary" />{{ t['pilot_list_' + list.key] }}</h2>
          <p v-if="!list.on" class="text-sm" :class="list.entries.length ? 'text-warning' : 'text-muted'">{{ t.pilot_address_list_off }}</p>
          <p v-if="!list.entries.length" class="py-2 text-muted">{{ t.pilot_list_empty }}</p>
          <ul :id="'addresses-' + list.key" class="divide-y divide-default">
            <li v-for="entry in list.entries" :key="entry.ip" class="py-2 flex items-center gap-3" :class="!entry.on && 'opacity-60'">
              <span class="flex-1 min-w-0"><b class="text-highlighted">{{ entry.ip }}</b><span class="block text-sm text-muted break-words">{{ entry.on ? entry.note : t.pilot_is_off }}</span></span>
              <UButton size="lg" color="neutral" variant="ghost" icon="i-lucide-x" :aria-label="fill(t.pilot_address_remove, { ip: entry.ip })" :title="fill(t.pilot_address_remove, { ip: entry.ip })" :disabled="state.busy !== ''" @click="remove(entry)" />
            </li>
          </ul>
        </div>
      </div>
    </section>

    <Rules :view="VIEW" :config="config" :state="state" :flow="flow" :done="done" />
    <section v-if="hasProxy" id="proxy" class="rounded-2xl border border-default bg-default p-5">
      <h2 class="text-lg font-semibold text-highlighted mb-3">{{ t.pilot_proxy_fields }}</h2>
      <Fields v-model="draft" :texts="t" :fields="page.fields.proxy" :changed="Object.keys(changed).length > 0" :busy="state.busy === 'pilot_fields'" @save="save" @cancel="draft = {}" />
    </section>

    <UModal v-model:open="adding" :description="t.pilot_add_address_help">
      <template #title><DialogTitle icon="i-lucide-ban">{{ t.pilot_add_address }}</DialogTitle></template>
      <template #body>
        <form class="space-y-4" @submit.prevent="store">
          <UFormField :label="t.pilot_address" :error="form.ip.length > 6 && !isAddress(form.ip) ? t.pilot_address_wrong : undefined"><UInput id="new-address" v-model="form.ip" size="xl" class="w-full" autofocus placeholder="203.0.113.47" autocomplete="off" /></UFormField>
          <URadioGroup id="new-list" v-model="form.list" size="xl" :items="[{ value: 'blacklist', label: t.pilot_address_block }, { value: 'whitelist', label: t.pilot_address_allow }]" :ui="{ label: 'cursor-pointer', base: 'cursor-pointer' }" />
          <UFormField :label="t.pilot_address_why"><UInput id="new-note" v-model="form.note" size="xl" class="w-full" maxlength="255" /></UFormField>
          <UButton id="save-address" type="submit" size="xl" icon="i-lucide-check" :loading="state.busy === 'pilot_address'" :disabled="!isAddress(form.ip)">{{ t.pilot_add_address }}</UButton>
        </form>
      </template>
    </UModal>
  </div>
</template>
