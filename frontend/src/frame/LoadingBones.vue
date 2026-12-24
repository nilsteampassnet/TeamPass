<script setup>
// Outline of what is being loaded, so that nothing moves once it is there.
// Drawn only when the answer takes time (`tp-late`, shared/main.css), and silent: the page says that it is loading.
defineProps({
  shape: { type: String, default: 'rows', validator: name => ['rows', 'lines', 'cards', 'details', 'form', 'article', 'posture'].includes(name) },
  count: { type: Number, default: 6 },
  // Rows that start with the icon of an item
  icon: { type: Boolean, default: false },
  // Said to screen readers, when no text of the page does it
  label: { type: String, default: '' }
})
// Lines of uneven length, as real ones
const LONG = ['w-3/5', 'w-2/5', 'w-1/2', 'w-1/3', 'w-2/3', 'w-5/12']
const SHORT = ['w-1/4', 'w-1/3', 'w-1/5', 'w-2/5', 'w-1/4', 'w-1/6']
const long = index => LONG[index % LONG.length]
const short = index => SHORT[index % SHORT.length]
</script>

<template>
  <div data-bones :role="label ? 'status' : undefined">
    <span v-if="label" class="sr-only">{{ label }}</span>
    <div class="tp-late" aria-hidden="true">
      <div v-if="shape === 'rows'" class="divide-y divide-default">
        <div v-for="index in count" :key="index" class="flex items-center gap-3 px-4 py-3">
          <USkeleton v-if="icon" class="bg-accented size-10 rounded-lg shrink-0" />
          <div class="flex-1 min-w-0 space-y-2.5 py-1"><USkeleton class="bg-accented h-4" :class="long(index)" /><USkeleton class="bg-accented h-3" :class="short(index)" /></div>
        </div>
      </div>

      <div v-else-if="shape === 'lines'">
        <div v-for="index in count" :key="index" class="flex items-center gap-2.5 h-11 px-2.5"><USkeleton class="bg-accented size-5 shrink-0" /><USkeleton class="bg-accented h-4" :class="long(index)" /></div>
      </div>

      <div v-else-if="shape === 'cards'" class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
        <div v-for="index in count" :key="index" class="rounded-xl border border-default bg-default">
          <div class="flex gap-3 p-4">
            <USkeleton class="bg-accented size-10 rounded-lg shrink-0" />
            <div class="flex-1 space-y-2.5 py-1"><USkeleton class="bg-accented h-4" :class="long(index)" /><USkeleton class="bg-accented h-3" :class="short(index)" /><USkeleton class="bg-accented h-3 w-1/2" /></div>
          </div>
          <div class="h-13 border-t border-default" />
        </div>
      </div>

      <div v-else-if="shape === 'details'" class="rounded-lg border border-default divide-y divide-default">
        <div v-for="index in count" :key="index" class="px-4 py-3 space-y-2.5"><USkeleton class="bg-accented h-3 w-24" /><USkeleton class="bg-accented h-4" :class="long(index)" /></div>
      </div>

      <div v-else-if="shape === 'form'" class="space-y-6">
        <div v-for="index in count" :key="index" class="space-y-2"><USkeleton class="bg-accented h-3.5 w-28" /><USkeleton class="bg-accented w-full" :class="index === count ? 'h-32' : 'h-10'" /></div>
      </div>

      <div v-else-if="shape === 'article'" class="rounded-xl border border-default bg-default px-4 sm:px-8 py-6">
        <USkeleton class="bg-accented h-8 w-2/3" /><USkeleton class="bg-accented mt-4 h-4 w-1/3" />
        <hr class="my-5 border-default">
        <div class="space-y-3"><USkeleton v-for="index in count" :key="index" class="bg-accented h-4" :class="index % 4 === 0 ? 'w-1/2' : 'w-full'" /></div>
      </div>

      <div v-else class="space-y-5">
        <div class="rounded-xl border border-default bg-default p-5 flex items-center gap-6">
          <USkeleton class="bg-accented size-32 rounded-full shrink-0" />
          <div class="flex-1 space-y-3"><USkeleton class="bg-accented h-5 w-1/2" /><USkeleton class="bg-accented h-10 w-3/4" /></div>
        </div>
        <div class="grid gap-3 grid-cols-2 lg:grid-cols-4">
          <div v-for="index in 8" :key="index" class="rounded-xl border border-default bg-default p-4 space-y-2.5"><USkeleton class="bg-accented h-7 w-10" /><USkeleton class="bg-accented h-3.5 w-3/4" /></div>
        </div>
      </div>
    </div>
  </div>
</template>
