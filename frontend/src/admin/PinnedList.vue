<script setup>
// What narrows a list stays in sight while the list scrolls, and the heading of the list, placed at
// top-(--pinned), stands right under it. What can shrink in the bar follows --folded, from 0 to 1: the height it
// gives up is kept under the bar, so the list never jumps.
import { computed, onBeforeUnmount, onMounted, ref, useTemplateRef, watch } from 'vue'
import { canPin, foldAt } from './pinned.js'

const props = defineProps({
  // Height, in pixels, the bar gives up once the list scrolls
  folds: { type: Number, default: 0 },
  // What the list is narrowed by: another answer is read from its first line
  asked: { type: null, default: null },
  barClass: { type: String, default: 'bg-muted pb-4' }
})
const root = useTemplateRef('root')
const bar = useTemplateRef('bar')
const kept = useTemplateRef('kept')
const height = ref(0)
const whole = ref(0)
const room = ref(0)
const past = ref(0)
const isPinned = computed(() => canPin(whole.value - props.folds, room.value))
const fold = computed(() => isPinned.value ? foldAt(past.value, props.folds) : 0)
const pinned = computed(() => isPinned.value ? height.value : 0)

let scroller = null
let watcher = null
const follow = () => { past.value = scroller.getBoundingClientRect().top - root.value.getBoundingClientRect().top }
const measure = () => {
  height.value = bar.value.getBoundingClientRect().height
  whole.value = height.value + kept.value.getBoundingClientRect().height
  room.value = scroller.clientHeight
  follow()
}
onMounted(() => {
  scroller = root.value.closest('main')
  if (!scroller) return
  scroller.addEventListener('scroll', follow, { passive: true })
  watcher = new ResizeObserver(measure)
  for (const part of [bar.value, scroller]) watcher.observe(part)
  measure()
})
// A line reached with the keyboard is not left under the bar, nor under the heading of the list
watch(pinned, now => { if (scroller) scroller.style.scrollPaddingTop = now ? now + 60 + 'px' : '' })
watch(() => JSON.stringify(props.asked), () => { if (scroller && isPinned.value && past.value > props.folds) scroller.scrollTop -= past.value - props.folds })
onBeforeUnmount(() => {
  watcher?.disconnect()
  scroller?.removeEventListener('scroll', follow)
  if (scroller) scroller.style.scrollPaddingTop = ''
})
</script>

<template>
  <div ref="root" :style="{ '--pinned': pinned + 'px' }">
    <div ref="bar" data-pinned :class="[barClass, isPinned && 'sticky top-0 z-20']" :style="{ '--folded': folds ? fold / folds : 0 }"><slot name="bar" /></div>
    <div ref="kept" aria-hidden="true" :style="{ height: fold + 'px' }" />
    <slot />
  </div>
</template>
