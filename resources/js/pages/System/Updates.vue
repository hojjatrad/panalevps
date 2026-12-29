<script setup>
import { router, usePage } from '@inertiajs/vue3'
import { computed, onMounted, onUnmounted, ref } from 'vue'
import Head from '../../components/Head.vue'
import Icon from '../../components/Icon.vue'
import Modal from '../../components/Modal.vue'
import UpdateProgress from '../../components/UpdateProgress.vue'
import { fa, jalali } from '../../lib/format'
import { copy } from '../../lib/ui'

const props = defineProps({ release: { type: Object, required: true }, channel: { type: String, default: 'stable' }, signed: Boolean, history: { type: Array, required: true }, owner: Boolean, command: { type: String, default: null }, progress: { type: Object, required: true } })
const page = usePage()
const base = `${page.props.app.base}/updates`
const form = ref(null)
const busy = ref(false)
const checking = ref(false)

// پیشرفت زنده: بعد از شروع نصب هر ۱٫۵ ثانیه از سرور خوانده می‌شود، حتی اگر درخواست نصب هنوز جواب نداده باشد
const polled = ref(null)
const current = computed(() => polled.value ?? props.progress)
const live = computed(() => ['running', 'queued', 'stale'].includes(current.value.status))
const reset = () => router.post(`${base}/reset`, {}, { preserveScroll: true })
let timer = null
let seenRunning = false
let attemptStart = 0

const poll = async () => {
    timer = null
    try {
        const res = await fetch(`${base}/progress`, { headers: { Accept: 'application/json' }, credentials: 'same-origin', cache: 'no-store' })
        // وضعیت نصب قبلی یا هنوز شروع‌نشده را نادیده بگیر تا نوار پیشرفت به عقب نپرد
        const data = res.ok ? await res.json() : null
        const outdated = busy.value && (data?.status === 'idle' || (data?.started_at ?? 0) < attemptStart - 60)  // ۶۰ ثانیه برای اختلاف ساعت سرور و مرورگر
        if (data && !outdated) polled.value = data
    } catch {
        // اتصال موقتاً قطع است؛ تلاش بعدی انجام می‌شود
    }
    const status = current.value.status
    if (status === 'running' || status === 'queued' || status === 'stale') seenRunning = true
    if (status === 'running' || status === 'queued' || busy.value) {
        timer = setTimeout(poll, 1500)
    } else if (seenRunning) {
        // نصب تمام شد ولی درخواست نصب جواب نداد (مثلاً قطع شبکه): صفحه را به‌روز می‌کنیم
        seenRunning = false
        router.reload({ only: ['history', 'release', 'progress'] })
    }
}

const run = () => router.post(base, form.value, {
    forceFormData: true,
    onStart: () => {
        busy.value = true
        attemptStart = Math.floor(Date.now() / 1000)
        polled.value = { status: 'running', step: 0, label: current.value.steps?.[0] ?? '', percent: 0, detail: '', started_at: attemptStart, steps: current.value.steps ?? [] }
        if (!timer) poll()
    },
    onFinish: () => (busy.value = false),
    onSuccess: () => (form.value = null),
})

onMounted(() => {
    if (live.value) poll()
})
onUnmounted(() => clearTimeout(timer))
</script>

<template>
    <Head title="به‌روزرسانی" :text="`نسخه نصب‌شده: ${release.current} • کانال ${channel === 'beta' ? 'آزمایشی' : 'پایدار'}`" icon="arrows-clockwise" color="indigo"><button type="button" class="btn btn-plain" :disabled="checking" @click="router.get(base, { fresh: 1 }, { preserveState: true, onStart: () => (checking = true), onFinish: () => (checking = false) })"><Icon name="magnifying-glass" size="18" />{{ checking ? 'در حال بررسی…' : 'بررسی نسخه تازه' }}</button><button v-if="owner && !command" type="button" class="btn btn-ghost" @click="form = { file: null, current: '', manual: true }"><Icon name="upload-simple" size="18" />نصب از فایل</button></Head>
    <section class="card mb-4 p-6"><div class="flex flex-wrap items-center gap-4"><span class="tile size-14 !rounded-2xl" :class="release.available ? 'c-indigo' : release.error ? 'c-amber' : 'c-emerald'"><Icon :name="release.available ? 'gift' : release.error ? 'warning' : 'check-circle'" size="32" /></span><div class="grow"><h2 class="text-lg font-extrabold">{{ release.available ? `نسخه ${release.latest} آماده نصب است` : release.error ? 'بررسی انجام نشد' : 'سیستم به‌روز است' }}</h2><p class="text-soft">{{ release.error ?? (release.published ? `منتشرشده در ${jalali(release.published, false)}` : release.notes) }}</p></div><button v-if="release.available && owner && !command" type="button" class="btn btn-primary !h-11" @click="form = { file: null, current: '' }">نصب نسخه {{ release.latest }}</button></div>
        <div v-if="release.available && release.notes" class="mt-5 border-t pt-4"><h3 class="mb-2 font-bold">تغییرها</h3><p class="leading-8 whitespace-pre-line" dir="auto">{{ release.notes }}</p></div>
        <div v-if="command" class="mt-5 rounded-xl bg-raised p-4"><p class="mb-2 text-soft">پنل با داکر نصب شده است؛ برای نسخه تازه این دستور را در پوشه برنامه روی سرور بزنید:</p><button type="button" class="code flex w-full items-center justify-between gap-3 text-start" @click="copy(command)"><span>{{ command }}</span><Icon name="copy" size="18" class="text-primary" /></button></div></section>
    <section v-if="live" class="card mb-4 p-6"><h2 class="mb-4 font-bold">به‌روزرسانی در حال انجام است</h2><UpdateProgress :state="current" /><button v-if="current.status === 'stale' || current.status === 'failed'" type="button" class="btn btn-plain mt-4" @click="reset">پاک‌کردن وضعیت نصب قطع‌شده</button><p class="mt-4 text-[12.5px] text-soft">این صفحه را نبندید؛ پیشرفت هر چند ثانیه به‌روز می‌شود.</p></section>
    <section v-if="history.length" class="card p-5"><h2 class="mb-3 font-bold">سابقه</h2><ul class="divide-y"><li v-for="h in history" :key="h.id" class="py-3"><div class="flex flex-wrap items-center gap-3"><Icon :name="h.status === 'done' ? 'check-circle' : 'x-circle'" :class="h.status === 'done' ? 'text-emerald-500' : 'text-rose-500'" /><b>{{ fa(h.from) }} ← {{ fa(h.to) }}</b><span class="text-[12.5px] text-faint">{{ h.date }}</span></div><details v-if="h.log" class="mt-1 text-[12.5px] text-soft"><summary>گزارش</summary><pre class="code mt-2 overflow-x-auto rounded-xl bg-raised p-3 whitespace-pre-wrap">{{ h.log }}</pre></details></li></ul></section>
    <Modal :open="!!form" title="نصب به‌روزرسانی" icon="arrows-clockwise" color="indigo" @close="!busy && (form = null)"><form v-if="form" id="update-form" class="space-y-4" @submit.prevent="run"><ol class="list-decimal space-y-1 ps-5 text-soft"><li>از داده‌ها بکاپ گرفته می‌شود.</li><li>چند ثانیه پنل در حالت به‌روزرسانی می‌رود؛ سرویس کاربران قطع نمی‌شود.</li><li>اگر خطایی رخ دهد، نسخه قبلی خودکار برمی‌گردد.</li></ol>
        <label v-if="form.manual" class="flex items-center gap-3 rounded-xl border border-dashed p-4 hover:border-primary"><Icon name="file-zip" size="26" class="text-indigo-500" /><span class="grow truncate">{{ form.file?.name ?? 'فایل ZIP نسخه تازه' }}</span><input type="file" class="sr-only" accept=".zip" @change="form.file = $event.target.files[0]"></label><div><label for="u-pass" class="mb-1.5 block font-semibold">رمز شما برای تأیید</label><input id="u-pass" v-model="form.current" type="password" class="input ltr" autocomplete="current-password" required><p v-if="page.props.errors.current" class="mt-1 text-[12.5px] text-rose-600">{{ page.props.errors.current }}</p></div></form>
        <div v-if="busy" class="mt-5 border-t pt-4"><UpdateProgress :state="current" /></div>
        <template #footer><button type="button" class="btn btn-plain" :disabled="busy" @click="form = null">انصراف</button><button form="update-form" class="btn btn-primary" :disabled="busy || (form?.manual && !form.file)">{{ busy ? 'در حال نصب… صفحه را نبندید' : 'شروع نصب' }}</button></template></Modal>
</template>
