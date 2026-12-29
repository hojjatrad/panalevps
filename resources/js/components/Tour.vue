<script setup>
import { router, usePage } from '@inertiajs/vue3'
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import Icon from './Icon.vue'
import { fa } from '../lib/format'

// تور آموزشی: بخش‌های منو را یکی‌یکی نشان می‌دهد و بین صفحات جابه‌جا می‌شود.
// وضعیت در sessionStorage می‌ماند تا با هر ناوبری ادامه پیدا کند.
const KEY = 'panel-tour'
const page = usePage()
const state = ref(null)
const rect = ref(null)
let unsubscribe = null
let timer = null

const steps = computed(() => page.props.nav.flatMap((g) => g.items))
const index = computed(() => (state.value ? Math.min(state.value.i, steps.value.length - 1) : 0))
const step = computed(() => (state.value ? steps.value[index.value] : null))
const info = computed(() => (step.value ? page.props.guide?.[step.value.key] : null))
const base = computed(() => page.props.app.base)

function read() {
    try {
        const raw = sessionStorage.getItem(KEY)
        state.value = raw ? JSON.parse(raw) : null
    } catch {
        state.value = null
    }
}

function save(next) {
    state.value = next
    if (next) sessionStorage.setItem(KEY, JSON.stringify(next))
    else sessionStorage.removeItem(KEY)
}

function go(i) {
    if (i < 0 || i >= steps.value.length) return
    save({ i })
    router.visit(steps.value[i].url)
}

function stop() {
    save(null)
    rect.value = null
}

// قاب دور عنصر منو را مشخص می‌کند؛ اگر عنصر دیده نشود (موبایل) فقط توضیح نشان داده می‌شود
function highlight() {
    const el = step.value ? document.querySelector(`[data-tour="${step.value.key}"]`) : null
    if (!el || el.offsetParent === null) {
        rect.value = null
        return
    }
    el.scrollIntoView({ block: 'nearest' })
    const r = el.getBoundingClientRect()
    rect.value = { top: r.top - 4, left: r.left - 4, width: r.width + 8, height: r.height + 8 }
}

watch(index, () => {
    clearTimeout(timer)
    timer = setTimeout(highlight, 60)
})

onMounted(() => {
    read()
    // صفحه‌ی بعدی که لود شد، اگر تور فعال است، همان بخش را نشان بده
    unsubscribe = router.on('finish', () => {
        read()
        if (state.value) {
            // اگر کاربر با دستی به صفحه‌ی دیگری رفته، تور همان جایی که هست ادامه پیدا می‌کند
            const found = steps.value.findIndex((s) => page.url.split('?')[0].replace(/\/$/, '') === s.url.replace(/\/$/, ''))
            if (found >= 0 && found !== state.value.i) save({ i: found })
        }
        clearTimeout(timer)
        timer = setTimeout(highlight, 120)
    })
    window.addEventListener('resize', highlight)
    timer = setTimeout(highlight, 120)
})

onBeforeUnmount(() => {
    unsubscribe?.()
    window.removeEventListener('resize', highlight)
    clearTimeout(timer)
})
</script>

<template>
    <div v-if="state && step">
        <div v-if="rect" class="pointer-events-none fixed z-[45] rounded-xl transition-all duration-200" :style="{ top: rect.top + 'px', left: rect.left + 'px', width: rect.width + 'px', height: rect.height + 'px', boxShadow: '0 0 0 9999px rgb(0 0 0 / 0.45), 0 0 0 3px var(--primary)' }" />
        <section class="card fixed inset-x-3 bottom-20 z-50 p-5 shadow-xl md:bottom-6 md:start-[280px] md:end-auto md:w-[380px]" role="dialog" aria-label="تور آموزشی" aria-live="polite">
            <div class="mb-2 flex items-center gap-2 text-[12.5px] text-soft">
                <Icon name="graduation-cap" size="18" class="text-indigo-500" />
                <span>تور آموزشی • بخش {{ fa(index + 1) }} از {{ fa(steps.length) }}</span>
                <button type="button" class="btn btn-ghost btn-icon ms-auto !h-8 !w-8" aria-label="پایان تور" @click="stop"><Icon name="x" size="16" /></button>
            </div>
            <h2 class="mb-1.5 flex items-center gap-2 text-[16px] font-extrabold"><Icon :name="step.icon" size="20"  class="text-primary" />{{ step.label }}</h2>
            <p class="text-[13.5px] leading-7 text-soft">{{ info?.summary ?? 'توضیح این بخش هنوز اضافه نشده است.' }}</p>
            <div class="mt-4 flex flex-wrap items-center gap-2">
                <button type="button" class="btn btn-plain" :disabled="index === 0" @click="go(index - 1)"><Icon name="caret-right" size="16" />قبلی</button>
                <button v-if="index < steps.length - 1" type="button" class="btn btn-primary ms-auto" @click="go(index + 1)">بعدی<Icon name="caret-left" size="16" /></button>
                <button v-else type="button" class="btn btn-primary ms-auto" @click="stop"><Icon name="check-circle" size="16" />پایان تور</button>
                <a :href="`${base}/help?s=${step.key}`" class="btn btn-ghost w-full justify-center sm:w-auto">راهنمای کامل این بخش</a>
            </div>
        </section>
    </div>
</template>
