<script setup>
import { router, usePage } from '@inertiajs/vue3'
import { computed, ref, watch } from 'vue'
import { api } from '../lib/api'
import { fa, num } from '../lib/format'
import { dialogs } from '../lib/resource'
import { answer, ask, copy, dismiss, question, toast, toasts } from '../lib/ui'
import Fields from './Fields.vue'
import Icon from './Icon.vue'
import Modal from './Modal.vue'

const page = usePage()
const values = ref({})
const errors = ref({})
const busy = ref(false)

// پیام‌های سرور پس از هر درخواست
const result = ref(null)
const dependency = ref(null)
watch(() => page.props.flash, (flash) => {
    toast(flash?.message)
    toast(flash?.error, 'error')
    if (flash?.result?.download) {
        // فایل با سرآیند دانلود می‌آید؛ صفحه عوض نمی‌شود
        toast(flash.result.message)
        location.assign(flash.result.download)
    } else if (flash?.result) result.value = flash.result
    else if (flash?.copy) result.value = { message: 'همین حالا کپی کنید؛ دیگر نمایش داده نمی‌شود.', copy: flash.copy, once: true }
    if (flash?.dependency) dependency.value = { ...flash.dependency, target: null, path: location.pathname.replace(/\/(edit|create)$/, '') }
}, { immediate: true, deep: true })

watch(() => dialogs.action, (d) => { errors.value = {}; values.value = Object.fromEntries((d?.action.fields ?? []).map((f) => [f.name, f.default ?? (f.type === 'toggle' ? false : null)])) })
function run() {
    const { action, rows, bulk, base } = dialogs.action
    busy.value = true
    const options = { preserveScroll: true, preserveState: true, onSuccess: () => (dialogs.action = null), onError: (e) => (errors.value = e), onFinish: () => (busy.value = false) }
    bulk ? router.post(`${base}/bulk`, { action: action.key, ids: rows.map((r) => r.id), input: values.value }, options) : router.post(`${base}/${rows[0].id}/action/${action.key}`, { input: values.value }, options)
}

const logs = ref(null)
watch(() => dialogs.history, async (d) => {
    logs.value = null
    if (d) logs.value = await api(`${d.base}/${d.row.id}/history`).catch((e) => { toast(e.message, 'error'); dialogs.history = null; return null })
})
async function revert(log) {
    if (!(await ask({ title: 'برگشت به مقدار قبلی؟', text: 'مقدارهای این تغییر به حالت پیش از آن برمی‌گردد.', yes: 'برگردان' }))) return
    router.post(`${dialogs.history.base}/${dialogs.history.row.id}/revert/${log.id}`, {}, { preserveScroll: true, onSuccess: () => (dialogs.history = null) })
}

const resourceBase = computed(() => dependency.value?.path.match(/^.*\/r\/[a-z0-9-]+/)?.[0] ?? '')
const move = () => router.delete(`${resourceBase.value}/${dependency.value.id}`, { data: { move_to: dependency.value.target }, preserveScroll: true, onSuccess: () => (dependency.value = null) })
const disable = () => router.post(`${resourceBase.value}/${dependency.value.id}/toggle`, { active: false }, { preserveScroll: true, onSuccess: () => (dependency.value = null) })

// ورودی اکسل در دو گام: بررسی و سپس ذخیره
const file = ref(null)
const report = ref(null)
watch(() => dialogs.importing, () => { file.value = null; report.value = null })
async function send(dry) {
    busy.value = true
    const body = new FormData()
    body.append('file', file.value)
    body.append('dry', dry ? 1 : 0)
    try {
        report.value = { ...(await api(`${dialogs.importing.base}/import`, { method: 'POST', body })), dry }
        if (!dry) { toast(`${num(report.value.created + report.value.updated)} ردیف ذخیره شد.`); router.reload() }
    } catch (error) { toast(error.message, 'error') } finally { busy.value = false }
}
</script>

<template>
    <!-- اعلان‌ها -->
    <div class="pointer-events-none fixed inset-x-4 bottom-20 z-[90] flex flex-col items-start gap-2 md:bottom-6" role="status" aria-live="polite">
        <TransitionGroup name="slide">
            <div v-for="t in toasts" :key="t.id" class="menu pointer-events-auto flex max-w-md items-start gap-3 !p-3 ps-4">
                <Icon :name="t.type === 'error' ? 'warning-circle' : 'check-circle'" size="22" :class="t.type === 'error' ? 'text-rose-500' : 'text-emerald-500'" /><p class="grow">{{ t.text }}</p>
                <button type="button" aria-label="بستن" class="text-faint hover:text-ink" @click="dismiss(t.id)"><Icon name="x" size="16" /></button>
            </div>
        </TransitionGroup>
    </div>

    <Modal :open="!!question" :title="question?.title" :icon="question?.danger ? 'warning' : 'question'" :color="question?.danger ? 'rose' : 'primary'" @close="answer(false)">
        <p class="text-soft">{{ question?.text }}</p>
        <template #footer><button type="button" class="btn btn-plain" @click="answer(false)">{{ question?.no }}</button><button type="button" class="btn" :class="question?.danger ? 'btn-danger' : 'btn-primary'" autofocus @click="answer(true)">{{ question?.yes }}</button></template>
    </Modal>

    <Modal :open="!!dialogs.action" :title="dialogs.action?.action.label" :icon="dialogs.action?.action.icon" :color="dialogs.action?.schema.color" @close="dialogs.action = null">
        <p class="mb-4 text-soft">{{ dialogs.action?.bulk ? `روی ${num(dialogs.action.rows.length)} مورد انتخاب‌شده` : dialogs.action?.rows[0].title }}<template v-if="dialogs.action?.action.confirm"> — {{ dialogs.action.action.confirm }}</template></p>
        <form id="action-form" @submit.prevent="run"><Fields v-if="dialogs.action" v-model="values" :fields="dialogs.action.action.fields" :errors="errors" /></form>
        <template #footer><button type="button" class="btn btn-plain" @click="dialogs.action = null">انصراف</button><button form="action-form" class="btn" :class="dialogs.action?.action.style === 'danger' ? 'btn-danger' : 'btn-primary'" :disabled="busy">{{ busy ? 'در حال انجام…' : 'انجام بده' }}</button></template>
    </Modal>

    <Modal :open="!!result" title="نتیجه" icon="info" :color="result?.steps?.some((s) => s.ok === false) ? 'amber' : 'emerald'" @close="result = null">
        <p class="font-semibold">{{ result?.message }}</p>
        <ul v-if="result?.steps" class="mt-3 divide-y rounded-xl border"><li v-for="(s, i) in result.steps" :key="i" class="flex items-start gap-3 px-3.5 py-2.5"><Icon :name="s.ok === false ? 'x-circle' : 'check-circle'" :class="s.ok === false ? 'text-rose-500' : 'text-emerald-500'" /><span class="font-semibold">{{ s.step }}</span><span class="ms-auto max-w-[60%] break-words text-end text-soft">{{ s.message }}</span></li></ul>
        <div v-for="(value, label) in result?.copy ?? {}" :key="label" class="mt-3"><div class="mb-1 text-[13px] text-soft">{{ label }}</div><div class="flex items-center gap-2 rounded-xl border bg-raised p-2 ps-3"><span class="code grow break-all">{{ value }}</span><button type="button" class="btn btn-plain btn-sm" @click="copy(value)"><Icon name="copy" size="16" />کپی</button></div></div>
        <template #footer><button type="button" class="btn btn-primary" @click="result = null">فهمیدم</button></template>
    </Modal>

    <Modal :open="!!dependency" title="این مورد در حال استفاده است" icon="link" color="amber" @close="dependency = null">
        <p>{{ dependency?.message }}</p>
        <div v-if="dependency?.targets.length" class="mt-4"><Fields v-model="dependency" :fields="[{ type: 'select', name: 'target', label: 'اول همه را منتقل کن به', options: dependency.targets, required: true }]" /></div>
        <template #footer>
            <button type="button" class="btn btn-plain" @click="dependency = null">انصراف</button><button v-if="dependency?.toggle" type="button" class="btn btn-tint c-amber" @click="disable">فقط خاموشش کن</button>
            <button v-if="dependency?.targets.length" type="button" class="btn btn-danger" :disabled="!dependency.target" @click="move">انتقال و حذف</button>
        </template>
    </Modal>

    <Modal :open="!!dialogs.history" :title="`تاریخچه «${dialogs.history?.row.title}»`" icon="clock-counter-clockwise" color="slate" wide @close="dialogs.history = null">
        <div v-if="!logs" class="space-y-3"><div v-for="i in 3" :key="i" class="skeleton h-16" /></div>
        <p v-else-if="!logs.length" class="py-8 text-center text-soft">هنوز تغییری ثبت نشده است.</p>
        <ol v-else class="space-y-3">
            <li v-for="log in logs" :key="log.id" class="rounded-xl border p-3.5">
                <div class="flex flex-wrap items-center gap-x-3 gap-y-1"><b>{{ log.action }}</b><span class="text-soft">{{ log.actor }}</span><span class="text-[12.5px] text-faint">{{ log.date }}</span><span v-if="log.ip" class="code text-faint">{{ log.ip }}</span><button v-if="log.revertable && dialogs.history.schema.can.edit" type="button" class="btn btn-ghost btn-sm ms-auto" @click="revert(log)"><Icon name="arrow-counter-clockwise" size="16" />برگشت</button></div>
                <div v-for="c in log.changes" :key="c.label" class="mt-1.5 text-[13px]"><span class="text-soft">{{ c.label }}:</span> <s v-if="log.revertable" class="break-all text-faint">{{ c.before }}</s> <span v-if="log.revertable">←</span> <span class="break-all">{{ c.after }}</span></div>
            </li>
        </ol>
    </Modal>

    <Modal :open="!!dialogs.importing" :title="`ورود ${dialogs.importing?.schema.plural} از فایل`" icon="file-arrow-up" color="emerald" @close="dialogs.importing = null">
        <ol class="mb-4 list-decimal space-y-1 ps-5 text-soft"><li>برای گرفتن نمونه، اول <a class="text-primary underline" :href="`${dialogs.importing?.base}/export`">خروجی اکسل</a> بگیرید.</li><li>ردیفی که «شناسه» دارد ویرایش و ردیف بدون شناسه ساخته می‌شود.</li></ol>
        <label class="flex items-center gap-3 rounded-xl border border-dashed p-4 hover:border-primary"><Icon name="file-xls" size="26" class="text-emerald-500" /><span class="grow truncate">{{ file?.name ?? 'فایل XLSX، CSV یا JSON را انتخاب کنید' }}</span><input type="file" class="sr-only" accept=".xlsx,.csv,.json" @change="file = $event.target.files[0]; report = null"></label>
        <div v-if="report" class="mt-4 rounded-xl border p-3.5"><p><b>{{ fa(report.total) }}</b> ردیف: {{ fa(report.created) }} تازه، {{ fa(report.updated) }} ویرایش<template v-if="report.errors.length">، <span class="text-rose-600">{{ fa(report.errors.length) }} مشکل</span></template></p><ul v-if="report.errors.length" class="mt-2 max-h-40 space-y-1 overflow-y-auto text-[13px] text-rose-600"><li v-for="(e, i) in report.errors" :key="i">ردیف {{ fa(e.row) }}: {{ e.message }}</li></ul></div>
        <template #footer><button type="button" class="btn btn-plain" @click="dialogs.importing = null">بستن</button><button v-if="!report || !report.dry" type="button" class="btn btn-primary" :disabled="!file || busy || (report && !report.dry)" @click="send(true)">{{ busy ? 'در حال بررسی…' : 'بررسی فایل' }}</button><button v-else type="button" class="btn btn-primary" :disabled="busy || report.created + report.updated === 0" @click="send(false)">{{ busy ? 'در حال ذخیره…' : 'ذخیره ردیف‌های سالم' }}</button></template>
    </Modal>
</template>
