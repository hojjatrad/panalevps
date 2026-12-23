<script setup>
import { computed, onMounted, ref } from 'vue'
import { call, get } from '../api'
import Icon from '../components/Icon.vue'
import Row from '../components/Row.vue'
import Sheet from '../components/Sheet.vue'
import { ago } from '../format'
import { go, run, state, toast } from '../store'
import { tg } from '../tg'

const data = ref(null)
const open = ref(false)
const busy = ref(false)
const body = ref('')
const department = ref(null)
const service = ref(null)
const file = ref(null)
const tone = { open: 'amber', waiting: 'amber', answered: 'green', closed: 'gray' }
const live = computed(() => data.value?.tickets.filter((t) => t.status !== 'closed') ?? [])
const closed = computed(() => data.value?.tickets.filter((t) => t.status === 'closed') ?? [])
onMounted(async () => { data.value = await get('/tickets').catch((e) => { toast(e.message, 'error'); return { tickets: [], departments: [] } }); department.value = data.value.departments[0]?.id ?? null })
const send = () => run(busy, async () => {
    const form = new FormData()
    body.value.trim() && form.append('body', body.value.trim())
    department.value && form.append('department_id', department.value)
    service.value && form.append('service_id', service.value)
    file.value && form.append('file', file.value)
    const { ticket } = await call('/tickets', { method: 'POST', body: form })
    open.value = false
    body.value = ''
    file.value = null
    go('ticket', { id: ticket.id, initial: ticket })
})
</script>

<template>
    <div class="space-y-4 p-4">
        <header class="flex items-center justify-between px-1"><h1 class="text-[22px] font-extrabold">پشتیبانی</h1><button type="button" class="flex h-10 items-center gap-1.5 rounded-2xl bg-primary px-4 text-[14px] font-bold text-on-primary" @click="open = true"><Icon name="plus" size="15" /> تیکت تازه</button></header>
        <section class="card divide-y divide-line overflow-hidden">
            <Row icon="graduation-cap" color="sky" title="آموزش اتصال" note="اندروید، آیفون، ویندوز و بقیه" @click="go('help')" />
            <Row icon="question" color="violet" title="سؤال‌های پرتکرار" @click="go('help', { tab: 'faq' })" />
            <Row v-if="state.config.support" icon="telegram-logo" color="blue" title="گفتگوی مستقیم" :note="'@' + state.config.support" @click="tg.open('https://t.me/' + state.config.support)" />
        </section>
        <div v-if="!data" class="space-y-2"><div v-for="i in 2" :key="i" class="skeleton h-16 !rounded-[18px]" /></div>
        <template v-else>
            <section v-for="[title, list] in [['گفتگوهای باز', live], ['بسته‌شده', closed]]" v-show="list.length" :key="title">
                <h2 class="mb-2 px-1 text-[14.5px] font-bold">{{ title }}</h2>
                <div class="card divide-y divide-line overflow-hidden">
                    <button v-for="t in list" :key="t.id" type="button" class="flex w-full items-center gap-3 px-4 py-3.5 text-start active:bg-raised" @click="go('ticket', { id: t.id })"><span class="min-w-0 flex-1"><span class="block truncate text-[14.5px] font-medium">{{ t.subject }}</span><span class="block text-[12.5px] text-faint">{{ t.department ? t.department + ' · ' : '' }}{{ ago(t.updated_at || t.created_at) }}</span></span><span class="badge" :class="'c-' + tone[t.status]">{{ t.status_label }}</span></button>
                </div>
            </section>
        </template>
        <Sheet v-model="open" title="تیکت تازه">
            <form class="space-y-3" @submit.prevent="send">
                <div v-if="data?.departments.length > 1" class="flex flex-wrap gap-2"><button v-for="d in data.departments" :key="d.id" type="button" class="chip chip-sm" :class="department === d.id ? 'on' : ''" @click="department = d.id">{{ d.name }}</button></div>
                <label v-if="state.services?.length" class="block"><span class="mb-1.5 block text-[13px] text-soft">درباره کدام سرویس؟</span><select v-model="service" class="input h-13 text-[15px]"><option :value="null">موضوع دیگر</option><option v-for="s in state.services" :key="s.id" :value="s.id">{{ s.name }}</option></select></label>
                <textarea v-model="body" rows="5" maxlength="3500" class="input text-[15.5px] leading-7" placeholder="مشکل یا سؤال خود را بنویسید…" aria-label="متن پیام" />
                <label class="flex items-center gap-2.5 rounded-2xl bg-raised px-4 py-3 text-[13.5px]"><Icon name="paperclip" size="20" class="text-primary" /><span class="min-w-0 flex-1 truncate">{{ file?.name ?? 'افزودن عکس یا فایل' }}</span><input type="file" class="hidden" accept="image/*,application/pdf,application/zip,text/plain" @change="file = $event.target.files[0] ?? null"></label>
                <button type="submit" class="big big-primary" :disabled="busy || (!body.trim() && !file)"><Icon v-if="busy" name="spinner-gap" size="20" class="animate-spin" /> فرستادن</button>
            </form>
        </Sheet>
    </div>
</template>
