<script setup>
import { Head } from '@inertiajs/vue3'
import { latin } from '../lib/format'
import Icon from './Icon.vue'
defineProps({ title: { type: String, required: true }, text: { type: String, default: '' }, icon: { type: String, default: '' }, color: { type: String, default: 'primary' } })
</script>

<template>
    <Head :title="title" />
    <div class="mb-5 flex flex-wrap items-center gap-x-4 gap-y-3">
        <span v-if="icon" class="tile size-12 !rounded-2xl" :class="`c-${color}`"><Icon :name="icon" size="27" /></span>
        <div class="min-w-0 grow basis-52"><h1 class="truncate text-xl font-extrabold">{{ title }}</h1><p v-if="text" class="text-[13px] text-soft" :class="latin(text)">{{ text }}</p></div>
        <div class="flex flex-wrap items-center gap-2"><slot /></div>
    </div>
    <slot name="after" />
</template>
