<script setup>
import { Link, router, usePage } from '@inertiajs/vue3'
import { ref } from 'vue'
import Empty from '../../components/Empty.vue'
import Head from '../../components/Head.vue'
import Icon from '../../components/Icon.vue'
import Modal from '../../components/Modal.vue'
import { fa } from '../../lib/format'
import { ask } from '../../lib/ui'

defineProps({ rows: { type: Array, required: true }, settings: { type: Object, required: true }, can_edit: Boolean, owner: Boolean, max_upload: { type: String, default: '' } })
const page = usePage()
const base = `${page.props.app.base}/backups`
const busy = ref('')
const restore = ref(null)
const create = () => router.post(base, {}, { preserveScroll: true, onStart: () => (busy.value = 'create'), onFinish: () => (busy.value = '') })
const send = (b) => router.post(`${base}/${b.id}/send`, {}, { preserveScroll: true, onStart: () => (busy.value = b.id), onFinish: () => (busy.value = '') })
async function remove(b) { if (await ask({ title: 'حذف این بکاپ؟', text: b.file, yes: 'حذف کن', danger: true })) router.delete(`${base}/${b.id}`, { preserveScroll: true }) }
const run = () => router.post(`${base}/restore`, restore.value, { forceFormData: true, onStart: () => (busy.value = 'restore'), onFinish: () => (busy.value = '') })
</script>

<template>
    <Head title="بکاپ" text="بکاپ شامل همه داده‌ها، فایل‌ها و کلیدهاست و بین هاست و سرور قابل انتقال است." icon="cloud-arrow-up" color="indigo"><button v-if="owner" type="button" class="btn btn-plain" @click="restore = { id: null, file: null, password: '', current: '' }"><Icon name="upload-simple" size="18" />بازگردانی از فایل</button><button v-if="can_edit" type="button" class="btn btn-primary" :disabled="!!busy" @click="create"><Icon name="plus" size="18" />{{ busy === 'create' ? 'در حال ساخت…' : 'بکاپ همین حالا' }}</button></Head>
    <div class="card mb-4 flex flex-wrap items-center gap-x-6 gap-y-2 px-5 py-4"><span class="flex items-center gap-2"><Icon :name="settings.enabled ? 'check-circle' : 'x-circle'" :class="settings.enabled ? 'text-emerald-500' : 'text-rose-500'" />بکاپ خودکار {{ settings.enabled ? `هر ${fa(settings.hours)} ساعت` : 'خاموش است' }}</span><span class="flex items-center gap-2"><Icon name="telegram-logo" :class="settings.chat && settings.password ? 'text-sky-500' : 'text-faint'" />{{ settings.chat ? (settings.password ? 'به کانال تلگرام فرستاده می‌شود' : 'برای ارسال به تلگرام باید رمز بگذارید') : 'ارسال به تلگرام تنظیم نشده' }}</span><Link :href="`${page.props.app.base}/settings/backup`" class="btn btn-ghost btn-sm ms-auto"><Icon name="gear-six" size="16" />تنظیمات بکاپ</Link></div>
    <section class="card overflow-hidden"><Empty v-if="!rows.length" icon="cloud-arrow-up" color="indigo" title="هنوز بکاپی ساخته نشده است" /><ul v-else class="divide-y"><li v-for="b in rows" :key="b.id" class="flex flex-wrap items-center gap-x-4 gap-y-2 px-5 py-3.5" :class="b.exists ? '' : 'opacity-50'"><Icon :name="b.encrypted ? 'lock-key' : 'file-zip'" size="24" class="text-indigo-500" /><div class="min-w-0 grow basis-52"><b>{{ b.date }}</b><p class="ltr truncate !text-start text-[12px] text-faint">{{ b.file }}</p></div><span class="badge c-slate">{{ b.type }}</span><span class="text-soft">{{ b.size }}</span>
        <div v-if="owner && b.exists" class="flex gap-1"><a :href="`${base}/${b.id}/download`" class="btn btn-ghost btn-icon" title="دانلود" aria-label="دانلود"><Icon name="download-simple" size="18" /></a><button type="button" class="btn btn-ghost btn-icon" title="ارسال به تلگرام" aria-label="ارسال به تلگرام" :disabled="!!busy" @click="send(b)"><Icon name="telegram-logo" size="18" /></button><button type="button" class="btn btn-ghost btn-icon" title="بازگردانی" aria-label="بازگردانی" @click="restore = { id: b.id, file: null, password: '', current: '', name: b.date }"><Icon name="arrow-counter-clockwise" size="18" /></button><button type="button" class="btn btn-ghost btn-icon hover:!text-rose-600" title="حذف" aria-label="حذف" @click="remove(b)"><Icon name="trash" size="18" /></button></div></li></ul></section>
    <Modal :open="!!restore" :title="restore?.id ? `بازگردانی بکاپ ${restore.name}` : 'بازگردانی از فایل'" icon="arrow-counter-clockwise" color="rose" @close="busy !== 'restore' && (restore = null)"><form v-if="restore" id="restore-form" class="space-y-4" @submit.prevent="run"><p class="flex gap-2 rounded-xl bg-rose-500/10 p-3 text-[13px] text-rose-700 dark:text-rose-300"><Icon name="warning" size="19" />همه اطلاعات فعلی با محتوای بکاپ جایگزین می‌شود. پیش از شروع، از وضعیت فعلی هم بکاپ گرفته می‌شود.</p>
        <label v-if="!restore.id" class="flex items-center gap-3 rounded-xl border border-dashed p-4 hover:border-primary"><Icon name="file-zip" size="26" class="text-indigo-500" /><span class="grow truncate">{{ restore.file?.name ?? 'فایل ZIP بکاپ' }}<small class="block text-faint">سقف آپلود این سرور: {{ max_upload }}</small></span><input type="file" class="sr-only" accept=".zip" @change="restore.file = $event.target.files[0]"></label>
        <div><label for="b-pass" class="mb-1.5 block font-semibold">رمز بکاپ <span class="font-normal text-faint">(اگر دارد)</span></label><input id="b-pass" v-model="restore.password" type="password" class="input ltr" autocomplete="off"></div><div><label for="b-cur" class="mb-1.5 block font-semibold">رمز ورود شما برای تأیید</label><input id="b-cur" v-model="restore.current" type="password" class="input ltr" autocomplete="current-password" required><p v-if="page.props.errors.current" class="mt-1 text-[12.5px] text-rose-600">{{ page.props.errors.current }}</p></div></form>
        <template #footer><button type="button" class="btn btn-plain" :disabled="busy === 'restore'" @click="restore = null">انصراف</button><button form="restore-form" class="btn btn-danger" :disabled="busy === 'restore' || (!restore?.id && !restore?.file)">{{ busy === 'restore' ? 'در حال بازگردانی… صفحه را نبندید' : 'بازگردانی کامل' }}</button></template></Modal>
</template>
