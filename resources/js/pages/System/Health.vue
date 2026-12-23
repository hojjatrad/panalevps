<script setup>
import { Deferred, router, usePage } from '@inertiajs/vue3'
import { computed } from 'vue'
import Head from '../../components/Head.vue'
import Icon from '../../components/Icon.vue'
import { fa } from '../../lib/format'
import { copy } from '../../lib/ui'

const props = defineProps({ checks: { type: Array, required: true }, info: { type: Object, required: true }, requirements: { type: Array, required: true }, cron: { type: String, required: true }, log: { type: Array, default: null }, can_edit: Boolean })
const base = `${usePage().props.app.base}/health`
const STATE = { ok: ['check-circle', 'emerald'], warn: ['warning', 'amber'], fail: ['x-circle', 'rose'] }
const bad = computed(() => props.checks.filter((c) => c.status === 'fail').length)
const LEVEL = { error: 'rose', critical: 'rose', emergency: 'rose', warning: 'amber' }
</script>

<template>
    <Head title="وضعیت سیستم" :text="bad ? `${fa(bad)} مورد نیاز به رسیدگی دارد.` : 'همه چیز درست کار می‌کند.'" icon="heartbeat" :color="bad ? 'rose' : 'emerald'"><button type="button" class="btn btn-plain" @click="router.reload()"><Icon name="arrows-clockwise" size="18" />بررسی دوباره</button><button v-if="can_edit" type="button" class="btn btn-plain" @click="router.post(`${base}/clear`, {}, { preserveScroll: true })"><Icon name="broom" size="18" />پاک کردن کش</button></Head>
    <div class="mb-4 grid gap-3 sm:grid-cols-2 xl:grid-cols-3"><article v-for="c in checks" :key="c.key" class="card flex gap-3 p-4"><span class="tile size-10" :class="`c-${STATE[c.status][1]}`"><Icon :name="STATE[c.status][0]" size="22" /></span><div class="min-w-0"><p class="text-[12.5px] text-soft">{{ c.label }}</p><b class="break-all">{{ c.value }}</b><p v-if="c.hint" class="mt-0.5 text-[12.5px] break-words text-soft">{{ c.hint }}</p></div></article></div>
    <div class="grid items-start gap-4 lg:grid-cols-2">
        <section class="card p-5"><h2 class="mb-3 font-bold">مشخصات</h2><dl class="divide-y text-[13.5px]"><div v-for="(v, k) in info" :key="k" class="flex justify-between gap-4 py-2"><dt class="text-soft">{{ k }}</dt><dd class="ltr font-semibold">{{ v }}</dd></div></dl><h3 class="mt-5 mb-2 font-semibold">دستور کران‌جاب</h3><button type="button" class="code w-full rounded-xl bg-raised p-3 !text-left break-all hover:text-primary" @click="copy(cron)">{{ cron }}</button></section>
        <section class="card p-5"><h2 class="mb-3 font-bold">پیش‌نیازهای سرور</h2><ul class="divide-y text-[13.5px]"><li v-for="r in requirements" :key="r.key" class="flex items-start gap-3 py-2"><Icon :name="STATE[r.status]?.[0] ?? 'circle'" size="19" class="mt-0.5" :class="`c-${STATE[r.status]?.[1] ?? 'slate'} text-(--c)`" /><span class="grow">{{ r.label }}<small v-if="r.hint" class="block text-faint">{{ r.hint }}</small></span><span class="ltr text-soft">{{ r.value }}</span></li></ul></section>
        <section class="card p-5 lg:col-span-2"><h2 class="mb-3 font-bold">آخرین رویدادهای لاگ</h2><Deferred data="log"><template #fallback><div class="skeleton h-32" /></template><p v-if="!log.length" class="py-6 text-center text-soft">خطایی ثبت نشده است.</p><ul v-else class="max-h-96 divide-y overflow-y-auto"><li v-for="(l, i) in log" :key="i" class="flex flex-wrap items-start gap-x-3 py-2"><span class="badge" :class="`c-${LEVEL[l.level] ?? 'slate'}`">{{ l.level }}</span><span class="text-[12.5px] text-faint">{{ l.date }}</span><span class="code w-full break-all">{{ l.text }}</span></li></ul></Deferred></section>
    </div>
</template>
