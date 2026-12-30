<script setup>
import { Link, router, usePage } from '@inertiajs/vue3'
import { computed, onMounted, onBeforeUnmount, ref, watch } from 'vue'
import Dialogs from '../components/Dialogs.vue'
import Dropdown from '../components/Dropdown.vue'
import Icon from '../components/Icon.vue'
import Palette from '../components/Palette.vue'
import Tour from '../components/Tour.vue'
import { fa } from '../lib/format'
import { palette, setTheme, theme } from '../lib/ui'

const page = usePage()
const app = computed(() => page.props.app)
const auth = computed(() => page.props.auth)
const wide = ref((localStorage.getItem('sidebar') ?? '1') === '1')
const drawer = ref(false)
// وقتی منوی کناری باز است صفحه پشت آن نباید با اسکرول جابه‌جا شود
watch(drawer, (open) => { document.documentElement.style.overflow = open ? 'hidden' : '' })
const escape = (event) => event.key === 'Escape' && (drawer.value = false)
const path = computed(() => page.url.split('?')[0].replace(/\/$/, ''))
const active = (item) => (item.key === 'home' ? path.value === app.value.base : path.value === item.url || path.value.startsWith(`${item.url}/`) || (item.key === 'users' && path.value.startsWith(`${app.value.base}/users`)) || (item.key === 'servers' && path.value.startsWith(`${app.value.base}/servers`)))
const badge = (item) => page.props.badges?.[item.badge] ?? 0
const items = computed(() => page.props.nav.flatMap((g) => g.items))
// چهار مقصد پرکاربرد در نوار پایین موبایل
const bottom = computed(() => ['home', 'orders', 'users', 'tickets', 'payments', 'services'].map((k) => items.value.find((i) => i.key === k)).filter(Boolean).slice(0, 4))
function collapse() { wide.value = !wide.value; localStorage.setItem('sidebar', wide.value ? '1' : '0') }
const themes = { light: ['sun', 'روشن'], dark: ['moon', 'تاریک'], auto: ['circle-half', 'خودکار'] }
const logout = () => router.post(`${app.value.base}/logout`)

let timer
let stop
onMounted(() => {
    // شمارنده‌های منو بدون رفرش صفحه تازه می‌مانند
    timer = setInterval(() => document.visibilityState === 'visible' && router.reload({ only: ['badges'], async: true, showProgress: false }), 45000)
    stop = router.on('navigate', () => (drawer.value = false))
    addEventListener('keydown', escape)
    'serviceWorker' in navigator && navigator.serviceWorker.register('/sw.js').catch(() => {})
})
onBeforeUnmount(() => { clearInterval(timer); stop?.(); removeEventListener('keydown', escape); document.documentElement.style.overflow = '' })
</script>

<template>
    <div class="min-h-dvh md:flex">
        <a href="#main" class="sr-only focus:not-sr-only focus:fixed focus:z-[99] focus:m-3 focus:rounded-lg focus:bg-surface focus:p-3">پرش به محتوا</a>
        <Transition name="fade"><div v-if="drawer" class="fixed inset-0 z-40 bg-black/45 md:hidden" @click="drawer = false" /></Transition>

        <aside class="fixed inset-y-0 start-0 z-40 flex h-dvh w-[270px] max-w-[85vw] flex-col border-e bg-surface transition-[width,transform,visibility] duration-200 md:sticky md:top-0 md:translate-x-0" :class="[drawer ? 'translate-x-0 max-md:visible' : 'translate-x-full max-md:invisible', wide ? 'md:w-[256px]' : 'md:w-[72px]']">
            <div class="flex h-16 shrink-0 items-center gap-3 px-4">
                <img v-if="app.logo" :src="app.logo" alt="" class="size-10 rounded-xl object-cover"><span v-else class="grid size-10 shrink-0 place-items-center rounded-xl bg-primary text-white"><Icon name="shield-check" size="24" /></span>
                <b class="grow truncate text-[15px]" :class="wide ? '' : 'md:hidden'">{{ app.brand }}</b>
                <button type="button" class="btn btn-ghost btn-icon md:hidden" aria-label="بستن منو" @click="drawer = false"><Icon name="x" /></button>
            </div>
            <nav class="grow overflow-y-auto overscroll-contain px-3 pb-6" aria-label="منوی اصلی">
                <div v-for="group in page.props.nav" :key="group.label" class="mt-3 first:mt-0">
                    <p v-if="group.label" class="mb-1 px-3 text-[11.5px] font-bold text-faint" :class="wide ? '' : 'md:hidden'">{{ group.label }}</p>
                    <Link v-for="item in group.items" :key="item.key" :href="item.url" :data-tour="item.key" prefetch @click="drawer = false" :title="wide ? undefined : item.label" class="relative flex items-center gap-3 rounded-xl px-3 py-[7px] transition-colors" :class="[`c-${item.color}`, active(item) ? 'bg-[color-mix(in_oklab,var(--c)_12%,var(--surface))] font-bold' : 'text-soft hover:bg-raised hover:text-ink', wide ? '' : 'md:justify-center md:px-0']" :aria-current="active(item) ? 'page' : undefined">
                        <Icon :name="item.icon" size="21" class="text-(--c)" /><span class="grow truncate" :class="wide ? '' : 'md:hidden'">{{ item.label }}</span>
                        <span v-if="badge(item)" class="grid h-5 min-w-5 place-items-center rounded-full bg-rose-500 px-1.5 text-[11px] font-bold text-white" :class="wide ? '' : 'md:absolute md:end-1 md:top-0.5'">{{ fa(badge(item)) }}</span>
                    </Link>
                </div>
            </nav>
            <button type="button" class="hidden items-center gap-3 border-t px-6 py-3 text-soft hover:text-ink md:flex" :aria-label="wide ? 'جمع کردن منو' : 'باز کردن منو'" @click="collapse"><Icon name="sidebar-simple" /><span v-if="wide">جمع کردن منو</span></button>
        </aside>

        <div class="min-w-0 grow">
            <header class="sticky top-0 z-30 flex h-16 items-center gap-2 border-b bg-surface/90 px-4 backdrop-blur md:px-6">
                <button type="button" class="btn btn-ghost btn-icon md:hidden" aria-label="باز کردن منو" @click="drawer = true"><Icon name="list" /></button>
                <button type="button" class="flex h-10 grow items-center gap-2.5 rounded-xl border bg-canvas px-3.5 text-faint hover:text-soft md:max-w-sm" @click="palette = true"><Icon name="magnifying-glass" size="18" /><span class="grow text-start">جستجو…</span><kbd class="hidden rounded-md border bg-surface px-1.5 text-[11px] md:block" dir="ltr">Ctrl K</kbd></button>
                <div class="ms-auto flex items-center gap-1">
                    <Dropdown width="170px"><template #trigger="{ toggle }"><button type="button" class="btn btn-ghost btn-icon" aria-label="حالت نمایش" @click="toggle"><Icon :name="themes[theme][0]" /></button></template>
                        <button v-for="([icon, label], key) in themes" :key="key" type="button" class="menu-item" :class="{ on: theme === key }" @click="setTheme(key)"><Icon :name="icon" size="18" />{{ label }}</button></Dropdown>
                    <Dropdown width="220px"><template #trigger="{ toggle }"><button type="button" class="flex items-center gap-2.5 rounded-xl p-1 pe-2 hover:bg-raised" @click="toggle"><span class="tile c-primary size-9 font-bold">{{ auth?.name?.slice(0, 1) }}</span><span class="hidden text-start leading-tight sm:block"><b class="block text-[13px]">{{ auth?.name }}</b><small class="text-faint">{{ auth?.role }}</small></span></button></template>
                        <Link :href="`${app.base}/profile`" class="menu-item"><Icon name="user-circle" size="18" />حساب من و امنیت</Link>
                        <button type="button" class="menu-item danger" @click="logout"><Icon name="sign-out" size="18" />خروج</button></Dropdown>
                </div>
            </header>
            <main id="main" class="mx-auto max-w-[1400px] p-4 pb-28 md:p-6 md:pb-10"><slot /></main>
        </div>

        <nav class="fixed inset-x-0 bottom-0 z-30 flex border-t bg-surface pb-[env(safe-area-inset-bottom)] md:hidden" aria-label="منوی پایین">
            <Link v-for="item in bottom" :key="item.key" :href="item.url" class="relative flex grow basis-0 flex-col items-center gap-0.5 py-2 text-[11px]" :class="[`c-${item.color}`, active(item) ? 'font-bold text-ink' : 'text-faint']"><Icon :name="item.icon" size="23" :class="active(item) ? 'text-(--c)' : ''" />{{ item.label }}<span v-if="badge(item)" class="absolute top-1 ms-7 grid h-4 min-w-4 place-items-center rounded-full bg-rose-500 px-1 text-[10px] font-bold text-white">{{ fa(badge(item)) }}</span></Link>
            <button type="button" class="flex grow basis-0 flex-col items-center gap-0.5 py-2 text-[11px] text-faint" @click="drawer = true"><Icon name="squares-four" size="23" />بیشتر</button>
        </nav>
        <Palette />
        <Tour />
        <Dialogs />
    </div>
</template>
