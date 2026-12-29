<script setup>
import { Head, Link, usePage } from '@inertiajs/vue3'
import { computed } from 'vue'
import { latin } from '../lib/format'
import Icon from './Icon.vue'
defineProps({ title: { type: String, required: true }, text: { type: String, default: '' }, icon: { type: String, default: '' }, color: { type: String, default: 'primary' } })

// دکمه‌ی «راهنمای این بخش»: بخش منوی فعلی را از روی آدرس پیدا می‌کند (طولانی‌ترین آدرس منطبق)
const page = usePage()
const guideKey = computed(() => {
    const path = (page.url.split('?')[0] || '/').replace(/\/$/, '')
    const items = (page.props.nav ?? []).flatMap((g) => g.items)
    let best = null
    for (const item of items) {
        const url = (item.url || '').replace(/\/$/, '')
        if ((path === url || path.startsWith(url + '/')) && (!best || url.length > best.url.length)) best = { key: item.key, url }
    }
    return best && best.key !== 'help' && page.props.guide?.[best.key] ? best.key : null
})
</script>

<template>
    <Head :title="title" />
    <div class="mb-5 flex flex-wrap items-center gap-x-4 gap-y-3">
        <span v-if="icon" class="tile size-12 !rounded-2xl" :class="`c-${color}`"><Icon :name="icon" size="27" /></span>
        <div class="min-w-0 grow basis-52"><h1 class="truncate text-xl font-extrabold">{{ title }}</h1><p v-if="text" class="text-[13px] text-soft" :class="latin(text)">{{ text }}</p></div>
        <div class="flex flex-wrap items-center gap-2"><slot /><Link v-if="guideKey" :href="`${page.props.app.base}/help?s=${guideKey}`" class="btn btn-ghost"><Icon name="graduation-cap" size="16" />راهنمای این بخش</Link></div>
    </div>
    <slot name="after" />
</template>
