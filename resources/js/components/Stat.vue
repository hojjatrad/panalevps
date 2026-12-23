<script setup>
import { Link } from '@inertiajs/vue3'
import { computed } from 'vue'
import { fa } from '../lib/format'
import Icon from './Icon.vue'

const props = defineProps({ label: { type: String, required: true }, value: { type: String, required: true }, icon: { type: String, required: true }, color: { type: String, default: 'slate' }, now: { type: Number, default: null }, before: { type: Number, default: null }, note: { type: String, default: '' }, href: { type: String, default: null } })
const change = computed(() => (props.before === null || props.now === null ? null : props.before === 0 ? (props.now > 0 ? 100 : 0) : Math.round(((props.now - props.before) / Math.abs(props.before)) * 100)))
</script>

<template>
    <component :is="href ? Link : 'div'" :href="href" class="card flex items-center gap-3.5 p-4" :class="href ? 'transition-colors hover:border-faint/50' : ''">
        <span class="tile size-12 !rounded-2xl" :class="`c-${color}`"><Icon :name="icon" size="26" /></span>
        <div class="min-w-0"><p class="text-[12.5px] text-soft">{{ label }}</p><p class="truncate text-[18px] leading-7 font-extrabold">{{ value }}</p><p v-if="change !== null" class="flex items-center gap-1 text-[12px]" :class="change > 0 ? 'text-emerald-600 dark:text-emerald-400' : change < 0 ? 'text-rose-600 dark:text-rose-400' : 'text-faint'"><Icon v-if="change" :name="change > 0 ? 'trend-up' : 'trend-down'" size="14" />{{ change === 0 ? 'بدون تغییر' : `${fa(Math.abs(change))}٪` }} <span class="text-faint">{{ note }}</span></p><p v-else-if="note" class="truncate text-[12px] text-faint">{{ note }}</p></div>
    </component>
</template>
