<script setup>
import { computed, onMounted, ref } from 'vue'
import Icon from '../components/Icon.vue'
import { call } from './http.js'

defineEmits(['next'])
const data = ref(null)
const failed = ref('')
const exposed = ref([])
const look = { ok: ['c-emerald', 'check'], warning: ['c-amber', 'warning'], error: ['c-rose', 'x'] }
const counts = computed(() => data.value ? Object.keys(look).map((s) => data.value.rows.filter((r) => r.status === s).length) : [])
const sorted = computed(() => [...(data.value?.rows ?? [])].sort((a, b) => ['error', 'warning', 'ok'].indexOf(a.status) - ['error', 'warning', 'ok'].indexOf(b.status)))

/** فایل‌های حساس نباید از اینترنت باز شوند؛ خود مرورگر همان‌طور که یک غریبه می‌بیند امتحان می‌کند. */
async function leaks() {
    const open = []
    for (const [path, mark] of [['.env', 'APP_KEY='], ['.env.example', 'APP_KEY='], ['composer.json', '"require"'], ['storage/logs/laravel.log', 'local.']]) {
        try {
            const response = await fetch(`/${path}`, { redirect: 'manual', cache: 'no-store' })
            if (response.ok && (await response.text()).includes(mark)) open.push(path)
        } catch { /* باز نشدن یعنی امن است */ }
    }
    return open
}
async function load() {
    data.value = null
    failed.value = ''
    try {
        const [checks, open] = await Promise.all([call('check'), leaks()])
        exposed.value = open
        data.value = checks
    } catch (e) {
        failed.value = e.message
    }
}
onMounted(load)
</script>

<template>
    <section class="card p-5 sm:p-7">
        <div class="mb-4 flex flex-wrap items-center gap-x-4 gap-y-2"><div class="me-auto"><h2 class="text-lg font-bold">بررسی هاست</h2><p v-if="data" class="text-soft">محیط شناسایی‌شده: <b class="text-ink">{{ data.kind }}</b></p></div>
            <span v-if="data" class="flex gap-2"><span class="badge c-emerald">{{ counts[0].toLocaleString('fa') }} درست</span><span v-if="counts[1]" class="badge c-amber">{{ counts[1].toLocaleString('fa') }} قابل چشم‌پوشی</span><span v-if="counts[2]" class="badge c-rose">{{ counts[2].toLocaleString('fa') }} لازم</span></span></div>
        <p v-if="failed" class="mb-4 text-rose-600" role="alert">{{ failed }}</p>
        <div v-if="!data && !failed" class="space-y-3"><i v-for="n in 8" :key="n" class="skeleton block h-9" /></div>
        <div v-if="exposed.length" class="mb-4 rounded-2xl bg-rose-500/10 p-4 text-rose-700 dark:text-rose-300"><b>فایل‌های داخلی از اینترنت باز می‌شوند: <span class="code">{{ exposed.join('، ') }}</span></b><p>Document Root دامنه را روی پوشه <span class="code">public</span> بگذارید. اگر وب‌سرور Nginx است، تنظیم root را به پوشه public تغییر دهید.</p></div>
        <ul class="divide-y">
            <li v-for="row in sorted" :key="row.key" class="flex items-start gap-3 py-2.5">
                <span class="tile mt-0.5 size-7" :class="look[row.status][0]"><Icon :name="look[row.status][1]" size="15" /></span>
                <div class="min-w-0 flex-1"><b class="font-semibold">{{ row.label }}</b><p v-if="row.hint" class="text-[12.5px] text-soft">{{ row.hint }}</p></div>
                <span class="shrink-0 text-[13px] text-soft">{{ row.value }}</span>
            </li>
        </ul>
        <footer class="mt-6 flex justify-between gap-3"><button class="btn btn-ghost" @click="load"><Icon name="arrows-clockwise" size="17" />بررسی دوباره</button><button class="btn btn-primary" :disabled="!data?.ok || exposed.length > 0" @click="$emit('next')">شروع نصب</button></footer>
        <p v-if="data && !data.ok" class="mt-3 text-end text-[13px] text-rose-600">موردهای قرمز را درست کنید و «بررسی دوباره» را بزنید.</p>
    </section>
</template>
