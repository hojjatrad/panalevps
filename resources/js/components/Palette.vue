<script setup>
import { router, usePage } from '@inertiajs/vue3'
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { api } from '../lib/api'
import { palette } from '../lib/ui'
import Icon from './Icon.vue'

const page = usePage()
const query = ref('')
const found = ref([])
const at = ref(0)
const input = ref(null)
const list = ref(null)
const normal = (t) => String(t).replace(/ي/g, 'ی').replace(/ك/g, 'ک').replace(/\u200c/g, ' ').toLowerCase()
const pages = computed(() => page.props.nav.flatMap((g) => g.items).filter((i) => !query.value || normal(i.label).includes(normal(query.value))).slice(0, query.value ? 6 : 9).map((i) => ({ ...i, title: i.label, section: 'صفحه‌ها' })))
const items = computed(() => [...pages.value, ...found.value])
let timer
let abort
watch(query, (q) => {
    at.value = 0
    clearTimeout(timer)
    abort?.abort()
    if (q.trim().length < 2) { found.value = []; return }
    timer = setTimeout(async () => { abort = new AbortController(); found.value = await api(`${page.props.app.base}/search?q=${encodeURIComponent(q)}`, { signal: abort.signal }).catch(() => found.value) }, 220)
})
watch(palette, async (open) => { if (open) { query.value = ''; found.value = []; await nextTick(); input.value?.focus() } })
const go = (item) => { palette.value = false; item && router.visit(item.url) }
function key(e) {
    if (e.key === 'ArrowDown') at.value = Math.min(items.value.length - 1, at.value + 1)
    else if (e.key === 'ArrowUp') at.value = Math.max(0, at.value - 1)
    else if (e.key === 'Enter') go(items.value[at.value])
    else if (e.key === 'Escape') palette.value = false
    else return
    e.preventDefault()
    nextTick(() => list.value?.querySelector('.on')?.scrollIntoView({ block: 'nearest' }))
}
const shortcut = (e) => { if ((e.ctrlKey || e.metaKey) && e.code === 'KeyK') { e.preventDefault(); palette.value = !palette.value } }
onMounted(() => document.addEventListener('keydown', shortcut))
onBeforeUnmount(() => document.removeEventListener('keydown', shortcut))
</script>

<template>
    <Teleport to="body">
        <Transition name="fade">
            <div v-if="palette" class="fixed inset-0 z-[80] bg-black/45 p-3 backdrop-blur-[2px] sm:pt-[12vh]" @mousedown.self="palette = false">
                <div class="menu mx-auto max-w-xl !p-0" role="dialog" aria-label="جستجوی سراسری">
                    <div class="flex items-center gap-3 border-b px-4"><Icon name="magnifying-glass" class="text-faint" /><input ref="input" v-model="query" class="h-14 w-full bg-transparent text-base outline-none" placeholder="جستجوی کاربر، سرویس، سفارش یا صفحه…" @keydown="key"><kbd class="rounded-md border px-1.5 text-[11px] text-faint">Esc</kbd></div>
                    <div ref="list" class="max-h-[55vh] overflow-y-auto p-1.5">
                        <template v-for="(item, i) in items" :key="item.section + item.url + i">
                            <div v-if="item.section !== items[i - 1]?.section" class="px-3 pt-2.5 pb-1 text-[11.5px] font-bold text-faint">{{ item.section }}</div>
                            <button type="button" class="menu-item" :class="{ on: at === i }" @mousemove="at = i" @click="go(item)"><span class="tile size-8 !rounded-lg" :class="`c-${item.color}`"><Icon :name="item.icon" size="17" /></span>{{ item.title }}</button>
                        </template>
                        <p v-if="!items.length" class="py-8 text-center text-soft">چیزی پیدا نشد.</p>
                    </div>
                </div>
            </div>
        </Transition>
    </Teleport>
</template>
