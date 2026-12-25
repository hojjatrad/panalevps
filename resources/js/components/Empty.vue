<script setup>
import Icon from './Icon.vue'
defineProps({ icon: { type: String, default: 'tray' }, color: { type: String, default: 'slate' }, title: { type: String, default: 'هنوز چیزی نیست' }, text: { type: String, default: '' } })
</script>

<template>
    <div class="flex flex-col items-center gap-2 px-6 py-14 text-center">
        <span class="tile mb-2 size-16 rounded-2xl" :class="`c-${color}`"><Icon :name="icon" size="34" /></span>
        <h3 class="text-base font-bold">{{ title }}</h3>
        <p v-if="text" class="max-w-md text-soft">{{ text }}</p>
        <div class="mt-3 flex flex-wrap justify-center gap-2"><slot /></div>
    </div>
</template>
