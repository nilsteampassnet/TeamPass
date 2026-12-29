<script setup>
// One question a line: does this role keep this folder? An answer is an evidence, it does not change.
import { computed, onMounted, reactive, ref, watch } from 'vue'
import DialogTitle from '../frame/DialogTitle.vue'
import { saveFile } from '../shared/download.js'
import { decodeEntities } from '../shared/text.js'
import Box from './Box.vue'
import Chips from './Chips.vue'
import PinnedList from './PinnedList.vue'
import Rules from './Rules.vue'
import TurnedOff from './TurnedOff.vue'
import { fill } from './flow.js'
import { RIGHTS, count, plain } from './pages.js'
import { sumOf } from './proof.js'

const props = defineProps({
  config: { type: Object, required: true },
  state: { type: Object, required: true },
  flow: { type: Object, required: true },
  done: { type: Function, required: true }
})
const { state, flow } = props
const t = props.config.texts
const VIEW = 'reviews'
const SOURCE = 'sources/reviews.queries.php'
const STEP = 15
const language = document.documentElement.lang || undefined
const day = seconds => new Date(seconds * 1000).toLocaleDateString(language, { dateStyle: 'medium' })

const page = computed(() => state.pages[VIEW])
// Somebody who manages people reviews their own folders, and settles nothing
const isOwn = computed(() => page.value.own)
const isOn = computed(() => page.value.on)
const picked = ref(0)
const review = computed(() => page.value.reviews.find(({ id }) => id === picked.value) ?? page.value.reviews.find(({ open }) => open) ?? page.value.reviews[0])
const total = computed(() => review.value ? sumOf(review.value, 'total') : 0)
const pending = computed(() => review.value ? sumOf(review.value, 'pending') : 0)
const line = (rights, removed) => fill(t.pilot_review_line, { rights: count(t, 'pilot_review_rights', rights), removed: removed ? count(t, 'pilot_review_removed', removed) : t.pilot_review_removed_none })

// ---- the questions
const role = ref('')
const most = ref(STEP)
watch([role, () => review.value?.id], () => { most.value = STEP })
const roles = computed(() => [{ id: '', name: t.pilot_everything, count: pending.value }, ...(review.value?.roles ?? []).filter(entry => entry.pending > 0).map(entry => ({ id: String(entry.id), name: entry.name, count: entry.pending }))])
// The last question of a role answered, the others come back
watch(roles, list => { if (!list.some(({ id }) => id === role.value)) role.value = '' })
const left = computed(() => (review.value?.left ?? []).filter(({ roleId }) => role.value === '' || String(roleId) === role.value))
const rightOf = type => t['pilot_right_' + (RIGHTS.find(({ id }) => id !== '' && id === type)?.key ?? 'none')]
const why = item => [rightOf(item.right), count(t, 'pilot_review_people', item.people), ...(page.value.counted && item.people > 0 ? [item.using ? count(t, 'pilot_review_using', item.using, { days: page.value.days }) : fill(t.pilot_review_unused, { days: page.value.days })] : [])].join(', ')
const say = item => item.may === 'none' ? `${rightOf(item.right)}. ${t.pilot_review_not_yours}` : item.may === 'keep' ? `${why(item)}. ${t.pilot_review_keep_only}` : why(item)

// ---- the answers already given
const given = ref(null)
const answered = computed(() => total.value - pending.value)
const readGiven = async () => {
  const { id } = review.value
  const answer = await flow.read('get_review_items', null, SOURCE, { review_id: id })
  if (answer && review.value?.id === id) given.value = answer.items.filter(({ decision }) => decision !== 'pending')
}
const seeGiven = () => { if (given.value) given.value = null; else readGiven() }
watch(() => review.value?.id, () => { given.value = null })
// Another answer: the list that is open follows
watch(answered, () => { if (given.value) readGiven() })

const leaving = ref(null)
const comment = ref('')
const isLeaving = computed({ get: () => leaving.value !== null, set: value => { if (!value) leaving.value = null } })
const decide = async (item, decision) => {
  if (!await flow.askFormer('decide_review_item', { item_id: item.id, decision, comment: comment.value.trim() }, {}, SOURCE)) return
  leaving.value = null
  comment.value = ''
  // A right kept leaves the list: a word for each would hide the next questions
  if (decision === 'revoked') props.done(fill(t.pilot_review_taken, { role: item.role, folder: item.folder }), null)
}
const ask = item => { comment.value = ''; leaving.value = item }
const close = async () => {
  const { id, name } = review.value
  if (await flow.askFormer('close_review', { review_id: id }, {}, SOURCE)) props.done(fill(t.pilot_review_ended, { name }), null)
}
const exported = async one => {
  const answer = await flow.read('export_review', null, SOURCE, { review_id: one.id })
  if (answer) saveFile('\ufeff' + answer.csv, `${plain(one.name).replace(/[^a-z0-9]+/g, '-') || 'review'}.csv`, 'text/csv')
}

// ---- a new one
const starting = ref(false)
const form = reactive({ name: '', folder: 0 })
const folders = computed(() => [{ value: 0, label: isOwn.value ? t.pilot_review_all_yours : t.pilot_review_all }, ...page.value.folders.map(({ id, name, depth }) => ({ value: id, label: '\u00a0\u00a0'.repeat(depth) + name }))])
const begin = () => {
  Object.assign(form, { name: fill(t.pilot_review_name, { month: new Date().toLocaleDateString(language, { month: 'long', year: 'numeric' }) }), folder: 0 })
  starting.value = true
}
const start = async () => {
  if (form.name.trim() === '') return
  const answer = await flow.askFormer('start_review', { label: form.name.trim(), folder_id: form.folder }, {}, SOURCE)
  if (!answer) return
  picked.value = answer.review_id
  starting.value = false
  props.done(fill(t.pilot_review_started, { name: form.name.trim() }), null)
}
const turnOn = async () => {
  const answer = await flow.turnOn(VIEW, 'review')
  if (answer) props.done(t.pilot_turned_on, answer.batch)
}
const wish = () => {
  if (!state.wish?.start) return
  state.wish = null
  if (isOn.value) begin()
}
watch(() => state.wish, wish)
onMounted(wish)
</script>

<template>
  <div class="space-y-5">
    <UEmpty v-if="!isOn && isOwn" id="reviews-closed" icon="i-lucide-clipboard-check" :title="t.pilot_reviews_closed" class="rounded-2xl border border-default bg-default" />
    <TurnedOff v-else-if="!isOn" :texts="t" :text="t.pilot_reviews_off" icon="i-lucide-clipboard-check" :busy="state.busy === 'pilot_sentences'" @on="turnOn" />
    <template v-else>
      <section v-if="review" id="review" class="rounded-2xl border border-default bg-default p-5">
        <div class="flex flex-wrap items-center gap-x-6 gap-y-2">
          <h2 class="flex-1 basis-72 text-2xl font-bold text-highlighted break-words">{{ review.name }}<span class="block text-base font-normal text-muted">{{ fill(t.pilot_review_since, { date: day(review.startedAt), who: review.by }) }}</span></h2>
          <UButton v-if="review.open && !pending" id="close-review" size="xl" icon="i-lucide-check" :disabled="state.busy !== ''" @click="close">{{ t.pilot_review_close }}</UButton>
          <UButton id="start-review" size="xl" :color="review.open ? 'neutral' : 'primary'" :variant="review.open ? 'outline' : 'solid'" icon="i-lucide-play" @click="begin">{{ t.pilot_review_start }}</UButton>
        </div>
        <p class="mt-4 text-lg text-highlighted">{{ fill(t.pilot_review_seen, { n: total - pending, all: count(t, 'pilot_review_rights', total) }) }}</p>
        <div class="mt-2 h-4 rounded-full bg-accented overflow-hidden" role="img" :aria-label="fill(t.pilot_review_seen, { n: total - pending, all: count(t, 'pilot_review_rights', total) })"><span class="block h-full bg-primary" :style="{ width: (total ? (total - pending) / total * 100 : 0) + '%' }" /></div>
        <p v-if="review.open && !pending" class="mt-3">{{ t.pilot_review_all_seen }}</p>
        <UButton v-if="answered" id="see-answers" size="lg" variant="link" class="px-0 mt-2" :aria-expanded="given !== null" @click="seeGiven">{{ given ? t.pilot_review_answers_hide : count(t, 'pilot_review_answers', answered) }}</UButton>
        <ul v-if="given" id="answers" class="divide-y divide-default"><li v-for="item in given" :key="item.id" class="py-2.5 flex flex-wrap items-center gap-x-4"><b class="flex-1 min-w-56 text-highlighted break-words">{{ decodeEntities(item.role) }}, {{ decodeEntities(item.folder) }}</b><span :class="item.decision === 'revoked' ? 'text-highlighted' : 'text-muted'">{{ fill(t['pilot_review_' + item.decision], { who: decodeEntities(item.decided_by), at: item.decided_at }) }}</span></li></ul>
        <ul v-if="!review.open && !given" class="mt-3 divide-y divide-default"><li v-for="entry in review.roles" :key="entry.id" class="py-2.5 flex flex-wrap items-center gap-x-4"><b class="flex-1 min-w-40 text-highlighted">{{ entry.name }}</b><span :class="entry.revoked ? 'text-highlighted' : 'text-muted'">{{ line(entry.total, entry.revoked) }}</span></li></ul>
      </section>
      <UEmpty v-else icon="i-lucide-clipboard-check" :title="t.pilot_review_none" :description="t.pilot_review_none_help" :actions="[{ id: 'start-review', label: t.pilot_review_start, icon: 'i-lucide-play', size: 'xl', onClick: begin }]" class="rounded-2xl border border-default bg-default" />

      <div v-if="review" class="grid grid-cols-1 gap-5 items-start" :class="pending && '@4xl:grid-cols-[minmax(0,1.7fr)_minmax(0,1fr)]'">
        <Box v-if="pending" :title="t.pilot_review_questions" :note="t.pilot_review_questions_help">
          <PinnedList :asked="role" bar-class="bg-default -mx-5 px-5">
            <template #bar>
              <Chips v-if="roles.length > 2" v-model="role" :items="roles" :label="t.pilot_role" prefix="role" class="py-2" />
            </template>
            <ul id="questions" class="divide-y divide-default">
              <li v-for="item in left.slice(0, most)" :key="item.id" class="py-3 flex flex-wrap items-center gap-3">
                <span class="flex-1 min-w-56"><b class="text-highlighted break-words">{{ fill(t.pilot_review_question, { role: item.role, folder: item.folder }) }}</b><span class="block text-sm text-muted">{{ say(item) }}</span></span>
                <span class="flex gap-2">
                  <UButton v-if="item.may !== 'none'" :id="'keep-' + item.id" size="lg" color="neutral" variant="outline" icon="i-lucide-check" :disabled="state.busy !== ''" @click="decide(item, 'attested')">{{ t.pilot_review_keep }}</UButton>
                  <UButton v-if="item.may === 'both'" :id="'drop-' + item.id" size="lg" color="neutral" variant="outline" icon="i-lucide-x" :disabled="state.busy !== ''" @click="ask(item)">{{ t.pilot_review_drop }}</UButton>
                </span>
              </li>
            </ul>
            <button v-if="left.length > most" id="more-questions" type="button" class="w-full min-h-12 text-start font-medium text-primary cursor-pointer" @click="most += STEP * 4">{{ fill(t.pilot_see_all, { n: left.length - most }) }}</button>
          </PinnedList>
        </Box>
        <Box :title="isOwn ? t.pilot_reviews_yours : t.pilot_reviews_all">
          <ul id="reviews" class="divide-y divide-default">
            <li v-for="one in page.reviews" :key="one.id" class="flex items-center gap-2">
              <button :id="'review-' + one.id" type="button" class="flex-1 min-w-0 py-2.5 -ms-2 ps-2 flex items-center gap-3 text-start rounded-lg cursor-pointer hover:bg-elevated" :class="one.id === review.id && 'bg-(--tint)'" :aria-pressed="one.id === review.id" @click="picked = one.id"><UIcon :name="one.open ? 'i-lucide-hourglass' : 'i-lucide-check'" class="size-5 shrink-0" :class="one.open ? 'text-warning' : 'text-success'" /><span class="min-w-0"><b class="block text-highlighted break-words">{{ one.name }}</b><span class="block text-sm text-muted">{{ one.open ? count(t, 'pilot_review_waits', sumOf(one, 'pending')) : `${day(one.closedAt)}, ${line(sumOf(one, 'total'), sumOf(one, 'revoked'))}` }}</span></span></button>
              <UButton :id="'export-' + one.id" size="lg" color="neutral" variant="ghost" icon="i-lucide-download" :aria-label="fill(t.pilot_export_of, { name: one.name })" :title="fill(t.pilot_export_of, { name: one.name })" @click="exported(one)" />
            </li>
          </ul>
        </Box>
      </div>
    </template>
    <Rules v-if="isOn && !isOwn" :view="VIEW" :config="config" :state="state" :flow="flow" :done="done" />

    <UModal v-model:open="starting" :description="isOwn ? t.pilot_review_start_yours : t.pilot_review_start_help">
      <template #title><DialogTitle icon="i-lucide-clipboard-check">{{ t.pilot_review_start }}</DialogTitle></template>
      <template #body>
        <form class="space-y-5" @submit.prevent="start">
          <UFormField :label="t.pilot_review_scope"><USelectMenu id="review-folder" v-model="form.folder" value-key="value" :items="folders" size="xl" class="w-full" :search-input="{ placeholder: t.pilot_find_folder }" /></UFormField>
          <UFormField :label="t.pilot_review_called"><UInput id="review-name" v-model="form.name" size="xl" class="w-full" maxlength="200" /></UFormField>
          <UButton id="review-go" type="submit" size="xl" icon="i-lucide-play" :loading="state.busy === 'start_review'" :disabled="!form.name.trim()">{{ t.pilot_review_go }}</UButton>
        </form>
      </template>
    </UModal>
    <UModal v-model:open="isLeaving" :description="t.pilot_review_drop_help">
      <template #title><DialogTitle icon="i-lucide-x">{{ t.pilot_review_drop_title }}</DialogTitle></template>
      <template #body>
        <form v-if="leaving" class="space-y-5" @submit.prevent="decide(leaving, 'revoked')">
          <p class="text-lg text-highlighted">{{ fill(count(t, 'pilot_review_drop_what', leaving.people), { role: leaving.role, folder: leaving.folder }) }}</p>
          <UFormField :label="t.pilot_review_comment"><UInput id="drop-why" v-model="comment" size="xl" class="w-full" maxlength="250" autofocus /></UFormField>
          <div class="flex gap-3"><UButton id="drop-go" type="submit" size="xl" color="error" icon="i-lucide-x" :loading="state.busy === 'decide_review_item'">{{ t.pilot_review_drop }}</UButton><UButton id="drop-no" size="xl" color="neutral" variant="ghost" @click="leaving = null">{{ t.pilot_draft_cancel }}</UButton></div>
        </form>
      </template>
    </UModal>
  </div>
</template>
