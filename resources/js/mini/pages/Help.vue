<script setup>
import { computed, onMounted, ref } from 'vue'
import { get } from '../api'
import Empty from '../components/Empty.vue'
import Html from '../components/Html.vue'
import Icon from '../components/Icon.vue'
import { openTab, toast } from '../store'
import { tg } from '../tg'

const props = defineProps({ tab: { type: String, default: 'apps' }, service: Boolean })
const data = ref(null)
const view = ref(props.tab)
const system = ref(null)
const shown = ref(null)
const query = ref('')
const list = computed(() => data.value.tutorials.filter((t) => t.os === system.value))
const faqs = computed(() => data.value.faqs.filter((f) => !query.value.trim() || (f.question + f.html).includes(query.value.trim())))
const guess = () => { const p = tg.app.platform; const ua = navigator.userAgent; return p === 'ios' || /iPhone|iPad/.test(ua) ? 'ios' : p === 'android' || /Android/.test(ua) ? 'android' : p === 'macos' || /Mac/.test(ua) ? 'macos' : /Linux/.test(ua) ? 'linux' : 'windows' }
onMounted(async () => {
    try {
        data.value = await get('/help')
        const mine = guess()
        system.value = (data.value.systems.find((s) => s.key === mine) ?? data.value.systems[0])?.key ?? null
        if (!data.value.tutorials.length && data.value.faqs.length) view.value = 'faq'
        if (list.value.length === 1) shown.value = list.value[0].id
    } catch (error) { toast(error.message, 'error') }
})
</script>

<template>
    <div class="space-y-4 p-4">
        <h1 class="px-1 text-[20px] font-bold">راهنما</h1>
        <div class="grid grid-cols-2 rounded-2xl bg-raised p-1 text-[14px] font-medium"><button v-for="[key, label] in [['apps', 'آموزش اتصال'], ['faq', 'سؤال‌ها']]" :key="key" type="button" class="h-10 rounded-xl transition-colors" :class="view === key ? 'bg-surface font-bold shadow-sm' : 'text-soft'" @click="view = key">{{ label }}</button></div>
        <div v-if="!data" class="space-y-3"><div v-for="i in 3" :key="i" class="skeleton h-20 !rounded-[20px]" /></div>
        <template v-else-if="view === 'apps'">
            <div class="chips"><button v-for="s in data.systems" :key="s.key" type="button" class="chip" :class="system === s.key ? 'on' : ''" @click="system = s.key; shown = null">{{ s.emoji }} {{ s.name }}</button></div>
            <article v-for="t in list" :key="t.id" class="card overflow-hidden">
                <button type="button" class="flex w-full items-center gap-3 p-4 text-start" :aria-expanded="shown === t.id" @click="shown = shown === t.id ? null : t.id"><span class="tile c-sky size-10"><Icon name="book-open-text" size="22" /></span><span class="min-w-0 flex-1 text-[15px] font-bold">{{ t.title }}</span><Icon name="caret-down" size="15" class="text-faint transition-transform" :class="shown === t.id ? 'rotate-180' : ''" /></button>
                <div v-if="shown === t.id" class="border-t border-line p-4">
                    <img v-if="t.media?.type === 'photo'" :src="t.media.url" alt="" class="mb-4 w-full rounded-2xl" loading="lazy"><video v-else-if="t.media?.type === 'video'" :src="t.media.url" controls playsinline class="mb-4 w-full rounded-2xl" />
                    <Html :html="t.html ?? ''" class="text-[14.5px] leading-8" />
                    <div v-if="t.links.length" class="mt-4 flex flex-col gap-2"><button v-for="l in t.links" :key="l.url" type="button" class="big big-plain" @click="tg.open(l.url)"><Icon name="download-simple" size="18" /> {{ l.text || 'دانلود برنامه' }}</button></div>
                </div>
            </article>
            <div v-if="!list.length" class="card"><Empty icon="graduation-cap" title="آموزشی برای این سیستم نیست" text="از پشتیبانی بپرسید؛ قدم‌به‌قدم راهنمایی می‌کنند."><button type="button" class="big big-plain" @click="openTab('support')">پشتیبانی</button></Empty></div>
        </template>
        <template v-else>
            <label v-if="data.faqs.length > 5" class="input flex h-12 items-center gap-2.5 px-4"><Icon name="magnifying-glass" size="19" class="text-faint" /><input v-model="query" type="search" class="min-w-0 flex-1 bg-transparent text-[15px] outline-none" placeholder="جستجو در سؤال‌ها"></label>
            <div v-if="faqs.length" class="card divide-y divide-line overflow-hidden"><details v-for="f in faqs" :key="f.id" class="group"><summary class="flex list-none items-center gap-3 p-4 text-[14.5px] font-medium [&::-webkit-details-marker]:hidden"><span class="min-w-0 flex-1">{{ f.question }}</span><Icon name="caret-down" size="14" class="text-faint transition-transform group-open:rotate-180" /></summary><Html :html="f.html" class="px-4 pb-4 text-[14px] leading-7 text-soft" /></details></div>
            <div v-else class="card"><Empty icon="question" title="چیزی پیدا نشد" /></div>
        </template>
    </div>
</template>
