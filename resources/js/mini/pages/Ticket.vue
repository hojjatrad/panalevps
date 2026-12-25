<script setup>
import { nextTick, onMounted, onUnmounted, ref } from 'vue'
import { call, get, post } from '../api'
import Icon from '../components/Icon.vue'
import { ago, fa } from '../format'
import { ask, run, toast } from '../store'
import { tg } from '../tg'

const props = defineProps({ id: { type: Number, required: true }, initial: { type: Object, default: null } })
const ticket = ref(props.initial)
const failed = ref('')
const body = ref('')
const file = ref(null)
const busy = ref(false)
let poll = null
const bottom = () => nextTick(() => scrollTo({ top: document.body.scrollHeight, behavior: 'smooth' }))
const accept = (next) => { const grown = next.messages.length !== ticket.value?.messages.length; ticket.value = next; grown && bottom() }
const load = async () => { try { accept((await get(`/tickets/${props.id}`)).ticket) } catch (error) { if (!ticket.value) failed.value = error.message } }
onMounted(() => { load(); bottom(); poll = setInterval(() => document.visibilityState === 'visible' && ticket.value?.status !== 'closed' && load(), 8000) })
onUnmounted(() => clearInterval(poll))
const send = () => run(busy, async () => {
    const form = new FormData()
    body.value.trim() && form.append('body', body.value.trim())
    file.value && form.append('file', file.value)
    accept((await call(`/tickets/${props.id}/messages`, { method: 'POST', body: form })).ticket)
    body.value = ''
    file.value = null
})
async function close() {
    if (!(await ask({ title: 'مشکل حل شد؟', text: 'گفتگو بسته می‌شود؛ هر وقت خواستید تیکت تازه بسازید.', yes: 'بله، ببند' }))) return
    run(busy, async () => accept((await post(`/tickets/${props.id}/close`)).ticket))
}
const rate = (stars) => run(busy, async () => { accept((await post(`/tickets/${props.id}/rate`, { stars })).ticket); toast('ممنون از نظر شما') })
</script>

<template>
    <div v-if="failed" class="p-4"><p class="card p-6 text-center text-soft">{{ failed }}</p></div>
    <div v-else-if="!ticket" class="space-y-3 p-4"><div v-for="i in 3" :key="i" class="skeleton h-20 !rounded-[20px]" /></div>
    <div v-else class="flex min-h-[calc(100dvh-16px)] flex-col p-4">
        <header class="mb-4 flex items-start justify-between gap-3 px-1"><div class="min-w-0"><h1 class="text-[17px] font-bold leading-7">{{ ticket.subject }}</h1><p class="text-[12.5px] text-faint">{{ ticket.status_label }}<template v-if="ticket.department"> · {{ ticket.department }}</template></p></div><button v-if="ticket.status !== 'closed'" type="button" class="shrink-0 rounded-xl bg-raised px-3 py-1.5 text-[13px] font-medium" @click="close">بستن</button></header>
        <div class="space-y-2.5">
            <div v-for="m in ticket.messages" :key="m.id" class="flex" :class="m.from === 'user' ? 'justify-start' : 'justify-end'">
                <div class="max-w-[84%] rounded-[20px] px-4 py-2.5" :class="m.from === 'user' ? 'rounded-ss-md bg-primary text-on-primary' : 'rounded-se-md border border-line bg-surface'">
                    <img v-if="m.file?.type === 'photo'" :src="m.file.url" alt="پیوست" class="mb-1.5 max-h-72 rounded-xl" loading="lazy" @click="tg.open(m.file.url)">
                    <button v-else-if="m.file" type="button" class="mb-1 flex items-center gap-2 text-[13.5px] font-medium underline-offset-4 hover:underline" @click="tg.open(m.file.url)"><Icon name="paperclip" size="18" /> دیدن پیوست</button>
                    <p v-if="m.body" class="whitespace-pre-line break-words text-[14.5px] leading-7" dir="auto">{{ m.body }}</p>
                    <p class="mt-0.5 text-[11.5px]" :class="m.from === 'user' ? 'opacity-75' : 'text-faint'">{{ m.from === 'user' ? '' : 'پشتیبانی · ' }}{{ ago(m.created_at) }}</p>
                </div>
            </div>
        </div>
        <section v-if="ticket.status === 'closed'" class="card mt-5 p-5 text-center">
            <p class="text-[14.5px] font-medium">{{ ticket.rating ? 'امتیاز شما ثبت شد' : 'از پشتیبانی راضی بودید؟' }}</p>
            <div class="mt-3 flex justify-center gap-1.5" dir="ltr"><button v-for="n in 5" :key="n" type="button" class="p-1 text-[30px] leading-none transition-transform active:scale-90 disabled:cursor-default" :class="n <= (ticket.rating ?? 0) ? '' : 'opacity-30 grayscale'" :disabled="busy || ticket.rating !== null" :aria-label="`${fa(n)} از ۵`" @click="rate(n)">⭐️</button></div>
        </section>
        <form v-else class="action-bar !mt-auto" @submit.prevent="send">
            <p v-if="file" class="mb-2 flex items-center gap-2 rounded-xl bg-raised px-3 py-2 text-[13px]"><Icon name="paperclip" size="17" /><span class="min-w-0 flex-1 truncate">{{ file.name }}</span><button type="button" aria-label="برداشتن فایل" @click="file = null"><Icon name="x" size="14" /></button></p>
            <div class="flex items-end gap-2">
                <label class="grid size-12 shrink-0 place-items-center rounded-2xl bg-raised text-soft" aria-label="افزودن فایل"><Icon name="paperclip" size="22" /><input type="file" class="hidden" accept="image/*,application/pdf,application/zip,text/plain" @change="file = $event.target.files[0] ?? null"></label>
                <textarea v-model="body" rows="1" maxlength="3500" class="input max-h-32 min-h-12 flex-1 resize-none py-2.5 text-[15.5px] leading-6 [field-sizing:content]" placeholder="پیام…" aria-label="پیام" />
                <button type="submit" class="grid size-12 shrink-0 place-items-center rounded-2xl bg-primary text-on-primary disabled:opacity-50" :disabled="busy || (!body.trim() && !file)" aria-label="فرستادن"><Icon :name="busy ? 'spinner-gap' : 'paper-plane-tilt'" size="22" :class="busy ? 'animate-spin' : '-scale-x-100'" /></button>
            </div>
        </form>
    </div>
</template>
