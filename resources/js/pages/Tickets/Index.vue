<script setup>
import { Link, router, usePage, usePoll } from '@inertiajs/vue3'
import { computed, nextTick, ref, watch } from 'vue'
import Dropdown from '../../components/Dropdown.vue'
import Empty from '../../components/Empty.vue'
import Head from '../../components/Head.vue'
import IconAction from '../../components/IconAction.vue'
import Icon from '../../components/Icon.vue'
import { fa, num } from '../../lib/format'

const props = defineProps({ tickets: { type: Array, required: true }, meta: { type: Object, required: true }, params: { type: Object, required: true }, departments: { type: [Object, Array], default: () => ({}) }, statuses: { type: Object, required: true }, priorities: { type: Object, required: true }, ticket: { type: Object, default: null }, canned: { type: Array, default: () => [] }, can_reply: Boolean })
const base = `${usePage().props.app.base}/tickets`
const COLORS = { open: 'amber', waiting: 'orange', answered: 'emerald', closed: 'slate' }
const search = ref(props.params.search)
const body = ref('')
const internal = ref(false)
const file = ref(null)
const busy = ref(false)
const log = ref(null)
const query = (extra = {}) => Object.fromEntries(Object.entries({ status: props.params.status, search: search.value, department: props.params.department, ...extra }).filter(([, v]) => v))
const go = (extra) => router.get(props.ticket ? `${base}/${props.ticket.id}` : base, query(extra), { preserveState: true, preserveScroll: true, replace: true })
let timer
watch(search, () => { clearTimeout(timer); timer = setTimeout(go, 350) })
const bottom = async () => { await nextTick(); log.value?.scrollTo({ top: log.value.scrollHeight }) }
watch(() => [props.ticket?.id, props.ticket?.messages.length], bottom, { immediate: true })
watch(() => props.ticket?.id, (id) => { body.value = id ? (localStorage.getItem(`reply:${id}`) ?? '') : ''; internal.value = false; file.value = null }, { immediate: true })
watch(body, (t) => props.ticket && (t ? localStorage.setItem(`reply:${props.ticket.id}`, t) : localStorage.removeItem(`reply:${props.ticket.id}`)))
usePoll(20000, { only: ['tickets', 'ticket', 'meta'] })
const quick = computed(() => props.canned.filter((c) => !c.department || c.department === props.ticket?.department_id))
const send = (close = false) => router.post(`${base}/${props.ticket.id}/reply`, { body: body.value, internal: internal.value, close, ...(file.value ? { file: file.value } : {}) }, { preserveScroll: true, preserveState: true, onStart: () => (busy.value = true), onFinish: () => (busy.value = false), onSuccess: () => { body.value = ''; file.value = null } })
const ready = computed(() => (body.value.trim() !== '' || file.value !== null) && !busy.value)
const attach = (event) => { file.value = event.target.files?.[0] ?? file.value; event.target.value = '' }
const paste = (event) => { const image = [...(event.clipboardData?.files ?? [])].find((f) => f.type.startsWith('image/')); if (image) { event.preventDefault(); file.value = image } }
const update = (data) => router.post(`${base}/${props.ticket.id}`, data, { preserveScroll: true, preserveState: true })
const TABS = [['pending', 'منتظر پاسخ'], ['mine', 'من'], ['answered', 'پاسخ‌داده'], ['closed', 'بسته'], ['all', 'همه']]
</script>

<template>
    <div :class="ticket ? 'hidden lg:block' : ''"><Head title="تیکت‌ها" text="پاسخ شما همان لحظه در ربات برای کاربر فرستاده می‌شود." icon="chats-circle" color="rose" /></div>
    <div class="card grid overflow-hidden lg:h-[calc(100dvh-190px)] lg:grid-cols-[360px_1fr]">
        <section class="flex min-h-0 flex-col border-e" :class="ticket ? 'hidden lg:flex' : ''">
            <div class="space-y-2 border-b p-3"><div class="input flex items-center gap-2 !py-0"><Icon name="magnifying-glass" size="18" class="text-faint" /><input v-model="search" type="search" class="h-10 w-full bg-transparent outline-none" placeholder="شماره، موضوع یا کاربر"></div><div class="flex gap-1 overflow-x-auto"><button v-for="[key, label] in TABS" :key="key" type="button" class="btn btn-sm" :class="params.status === key ? 'btn-tint c-rose' : 'btn-ghost'" @click="go({ status: key })">{{ label }}</button></div></div>
            <ul class="min-h-0 grow divide-y overflow-y-auto"><li v-for="t in tickets" :key="t.id"><Link :href="`${base}/${t.id}`" :data="query()" preserve-state preserve-scroll class="block px-4 py-3 hover:bg-raised" :class="ticket?.id === t.id ? 'bg-primary-soft' : ''"><div class="flex items-center gap-2"><span class="size-2 shrink-0 rounded-full" :class="`c-${COLORS[t.status]} bg-(--c)`" /><b class="grow truncate">{{ t.subject }}</b><Icon v-if="t.priority === 'high'" name="fire" size="16" class="text-rose-500" /></div><p class="mt-0.5 flex justify-between gap-2 text-[12.5px] text-soft"><span class="truncate">#{{ fa(t.id) }} • {{ t.user }}</span><span class="whitespace-nowrap text-faint">{{ t.ago }}</span></p></Link></li><li v-if="!tickets.length"><Empty icon="check-circle" color="emerald" :title="params.status === 'pending' ? 'همه تیکت‌ها پاسخ داده شده‌اند' : 'تیکتی نیست'" /></li></ul>
            <div v-if="meta.pages > 1" class="flex items-center justify-between border-t p-2 text-[12.5px] text-soft"><button type="button" class="btn btn-ghost btn-sm" :disabled="meta.page <= 1" @click="go({ page: meta.page - 1 })">قبلی</button>{{ num(meta.page) }} از {{ num(meta.pages) }}<button type="button" class="btn btn-ghost btn-sm" :disabled="meta.page >= meta.pages" @click="go({ page: meta.page + 1 })">بعدی</button></div>
        </section>

        <section v-if="ticket" class="flex min-h-[70dvh] min-w-0 flex-col lg:min-h-0">
            <header class="flex flex-wrap items-center gap-x-3 gap-y-2 border-b px-4 py-3">
                <Link :href="base" :data="query()" class="btn btn-ghost btn-icon lg:hidden" aria-label="بازگشت به فهرست"><Icon name="arrow-right" /></Link>
                <div class="min-w-0 grow basis-40"><h2 class="truncate font-bold">{{ ticket.subject }}</h2><p class="text-[12.5px] text-soft">#{{ fa(ticket.id) }} • {{ ticket.created }}<template v-if="ticket.assigned"> • مسئول: {{ ticket.assigned }}</template><template v-if="ticket.rating"> • {{ '⭐️'.repeat(ticket.rating) }}</template></p></div>
                <span class="badge" :class="`c-${COLORS[ticket.status]}`">{{ statuses[ticket.status] }}</span>
                <Dropdown v-if="can_reply" width="230px"><template #trigger="{ toggle }"><IconAction label="عملیات تیکت" icon="sliders-horizontal" tone="violet" @click="toggle" /></template>
                    <button type="button" class="menu-item" @click="update({ assign: true })"><Icon name="hand" size="18" />من پیگیری می‌کنم</button><button v-for="(label, key) in priorities" :key="key" type="button" class="menu-item" :class="{ on: ticket.priority === key }" @click="update({ priority: key })"><Icon name="flag" size="18" />اولویت {{ label }}</button><button v-for="(label, key) in departments" :key="key" type="button" class="menu-item" :class="{ on: ticket.department_id === Number(key) }" @click="update({ department_id: Number(key) })"><Icon name="buildings" size="18" />{{ label }}</button><button v-if="ticket.status !== 'closed'" type="button" class="menu-item" @click="update({ close: true })"><Icon name="check-circle" size="18" />بستن تیکت</button></Dropdown>
            </header>
            <Link :href="`${usePage().props.app.base}/users/${ticket.user.id}`" class="flex items-center gap-3 border-b bg-raised/60 px-4 py-2 text-[13px] hover:bg-raised"><Icon name="user" size="18" class="text-violet-500" /><b>{{ ticket.user.name }}</b><span class="code text-faint">{{ ticket.user.telegram_id }}</span><span class="ms-auto text-soft">{{ ticket.user.balance }} • {{ num(ticket.user.services) }} سرویس فعال</span></Link>
            <div ref="log" class="min-h-0 grow space-y-3 overflow-y-auto bg-canvas p-4">
                <div v-for="m in ticket.messages" :key="m.id" class="flex" :class="m.sender === 'admin' ? 'justify-start' : 'justify-end'"><div class="max-w-[85%] rounded-2xl px-4 py-2.5" :class="m.internal ? 'border border-dashed border-amber-500/60 bg-amber-500/10' : m.sender === 'admin' ? 'rounded-ss-md bg-primary text-white' : 'card rounded-se-md'"><p class="mb-0.5 text-[11.5px] opacity-70">{{ m.internal ? '🔒 یادداشت داخلی • ' : '' }}{{ m.name }} • {{ m.date }}</p><a v-if="m.file" :href="m.file.url" target="_blank" class="mb-1 block"><img v-if="m.file.type === 'photo'" :src="m.file.url" alt="پیوست" loading="lazy" class="max-h-64 rounded-lg"><span v-else class="flex items-center gap-2 underline"><Icon name="paperclip" size="17" />پیوست</span></a><p class="break-words whitespace-pre-line">{{ m.body }}</p></div></div>
            </div>
            <form v-if="can_reply" class="border-t p-3" @submit.prevent="send()">
                <div v-if="quick.length" class="mb-2 flex gap-1.5 overflow-x-auto pb-1"><button v-for="c in quick" :key="c.id" type="button" class="badge c-sky !py-1" @click="body = c.body">{{ c.title }}</button></div>
                <textarea v-model="body" rows="3" class="input resize-none" :class="internal ? '!border-amber-500/60' : ''" :placeholder="internal ? 'یادداشت برای همکاران؛ کاربر نمی‌بیند' : 'پاسخ خود را بنویسید… (Ctrl+Enter برای ارسال)'" @keydown.ctrl.enter.prevent="ready && send()" @paste="paste" />
                <p v-if="file" class="mt-2 flex items-center gap-2 rounded-xl bg-raised px-3 py-1.5 text-[13px]"><Icon name="paperclip" size="17" class="text-primary" /><span class="min-w-0 grow truncate" dir="auto">{{ file.name }}</span><button type="button" class="btn btn-ghost btn-sm btn-icon" aria-label="برداشتن فایل" @click="file = null"><Icon name="x" size="14" /></button></p>
                <div class="mt-2 flex flex-wrap items-center gap-2"><button class="btn btn-primary" :disabled="!ready"><Icon name="paper-plane-tilt" size="18" />{{ internal ? 'ثبت یادداشت' : 'ارسال پاسخ' }}</button><button v-if="!internal" type="button" class="btn btn-plain" :disabled="!ready" @click="send(true)">ارسال و بستن</button><label class="btn btn-ghost btn-icon" title="افزودن عکس یا فایل" aria-label="افزودن عکس یا فایل"><Icon name="paperclip" size="20" /><input type="file" class="hidden" accept="image/*,application/pdf,application/zip,text/plain" @change="attach"></label><label class="ms-auto flex items-center gap-2 text-[13px] text-soft"><input v-model="internal" type="checkbox" class="size-4 accent-amber-500">یادداشت داخلی</label></div>
            </form>
        </section>
        <section v-else class="hidden place-items-center bg-canvas lg:grid"><Empty icon="chats-circle" color="rose" title="یک گفتگو را انتخاب کنید" text="پاسخ دادن از گروه تلگرام با Reply هم ممکن است." /></section>
    </div>
</template>
