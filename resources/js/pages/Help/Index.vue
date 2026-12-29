<script setup>
import { router, usePage } from '@inertiajs/vue3'
import { computed, nextTick, onMounted, ref } from 'vue'
import Head from '../../components/Head.vue'
import Icon from '../../components/Icon.vue'

// صفحه‌ی «آموزش پنل»: راهنمای همه‌ی بخش‌ها به ترتیب منو، جستجو و شروع تور
const props = defineProps({
    sections: { type: Object, required: true },
    start: { type: String, default: 'help' },
})
const base = usePage().props.app.base
const query = ref('')
const open = ref(props.start)

const groups = computed(() => {
    const q = query.value.trim()
    const list = Object.entries(props.sections).filter(([, s]) => q === '' || `${s.title} ${s.summary} ${s.steps.join(' ')} ${s.tips.join(' ')}`.includes(q))
    const map = new Map()
    for (const [key, s] of list) {
        const g = s.group || 'عمومی'
        if (!map.has(g)) map.set(g, [])
        map.get(g).push({ key, ...s })
    }
    return [...map.entries()]
})

// تور از اولین بخش منو (همین صفحه‌ی آموزش) شروع می‌شود
const navTour = () => {
    sessionStorage.setItem('panel-tour', JSON.stringify({ i: 0 }))
    router.visit(`${base}/help`)
}

onMounted(async () => {
    await nextTick()
    document.getElementById(`guide-${props.start}`)?.scrollIntoView({ block: 'start' })
})

const toggle = (key) => { open.value = open.value === key ? null : key }
</script>

<template>
    <Head title="آموزش پنل" />
    <div class="mx-auto max-w-4xl space-y-5">
        <header class="card flex flex-wrap items-center gap-4 p-5">
            <div class="grow">
                <h1 class="flex items-center gap-2 text-xl font-extrabold"><Icon name="graduation-cap" size="26" class="text-indigo-500" />آموزش پنل</h1>
                <p class="mt-1 text-[13.5px] leading-7 text-soft">برای هر بخش منو، کاربرد آن و توضیح فیلدها و دکمه‌ها را اینجا ببینید. با «شروع تور» هم می‌توانید بخش‌ها را یکی‌یکی همراه با صفحه طی کنید.</p>
            </div>
            <button type="button" class="btn btn-primary" @click="navTour"><Icon name="graduation-cap" size="16" />شروع تور آموزشی</button>
        </header>

        <label class="card flex items-center gap-2 p-3">
            <Icon name="magnifying-glass" size="18" class="text-soft" />
            <input v-model="query" type="search" placeholder="جستجو در راهنما (مثلاً: کیف پول، سرویس، تیکت)" class="w-full bg-transparent outline-none" />
        </label>

        <p v-if="groups.length === 0" class="card p-6 text-center text-soft">موردی پیدا نشد.</p>

        <section v-for="[group, items] in groups" :key="group" class="space-y-2">
            <h2 class="px-1 text-[13px] font-bold text-soft">{{ group }}</h2>
            <article v-for="s in items" :id="`guide-${s.key}`" :key="s.key" class="card overflow-hidden">
                <button type="button" class="flex w-full items-center gap-3 p-4 text-start" :aria-expanded="open === s.key" @click="toggle(s.key)">
                    <Icon :name="s.icon" size="22" class="text-primary" />
                    <span class="grow">
                        <span class="block font-extrabold">{{ s.title }}</span>
                        <span class="block text-[13px] text-soft">{{ s.summary }}</span>
                    </span>
                    <Icon name="caret-down" size="16" class="transition-transform" :class="{ 'rotate-180': open === s.key }" />
                </button>
                <div v-if="open === s.key" class="space-y-4 border-t p-4 text-[13.5px] leading-7">
                    <div v-if="s.steps.length">
                        <h3 class="mb-1 font-bold">کارهای رایج</h3>
                        <ol class="list-decimal space-y-1 ps-5"><li v-for="(step, i) in s.steps" :key="i">{{ step }}</li></ol>
                    </div>
                    <div v-if="s.tips.length">
                        <h3 class="mb-1 font-bold">نکته‌ها</h3>
                        <ul class="list-disc space-y-1 ps-5"><li v-for="(tip, i) in s.tips" :key="i">{{ tip }}</li></ul>
                    </div>
                    <a :href="`${base}/${s.key === 'home' ? '' : s.key}`" class="btn btn-ghost"><Icon name="caret-left" size="16" />رفتن به این بخش</a>
                </div>
            </article>
        </section>
    </div>
</template>
