<script setup>
import { copy } from '../store'
import Icon from './Icon.vue'
defineProps({ label: { type: String, required: true }, value: { type: String, required: true }, copied: { type: String, default: '' }, show: { type: String, default: '' }, wrap: Boolean, latin: { type: Boolean, default: true } })
</script>

<template>
    <button type="button" class="flex w-full items-center gap-3 fill rounded-2xl px-4 py-3 text-start active:opacity-70" @click="copy(value, copied || `${label} کپی شد`)">
        <span class="min-w-0 flex-1">
            <span class="block text-[12px] text-faint">{{ label }}</span>
            <span class="block text-[15px] font-semibold leading-6" :class="[wrap ? 'break-all' : 'truncate']"><bdi :dir="latin ? 'ltr' : 'auto'">{{ show || value }}</bdi></span>
        </span>
        <Icon name="copy" size="19" class="text-primary" />
    </button>
</template>
