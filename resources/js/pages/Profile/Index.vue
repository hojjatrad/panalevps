<script setup>
import { router, useForm, usePage } from '@inertiajs/vue3'
import { ref } from 'vue'
import FormField from '../../components/FormField.vue'
import Head from '../../components/Head.vue'
import Icon from '../../components/Icon.vue'
import Modal from '../../components/Modal.vue'
import { fa } from '../../lib/format'
import { copy } from '../../lib/ui'

const props = defineProps({ admin: { type: Object, required: true }, setup: { type: Object, default: null }, recovery: { type: Array, default: null }, forced: Boolean, logins: { type: Array, required: true } })
const base = `${usePage().props.app.base}/profile`
const info = useForm({ name: props.admin.name, email: props.admin.email, telegram_id: props.admin.telegram_id, current: '' })
const pass = useForm({ current: '', password: '', password_confirmation: '' })
const code = useForm({ code: '' })
const confirm = useForm({ current: '' })
const asking = ref(null)
const sensitive = () => info.email !== props.admin.email || String(info.telegram_id ?? '') !== String(props.admin.telegram_id ?? '')
const done = { preserveScroll: true, onSuccess: () => { asking.value = null; confirm.reset() } }
const run = () => (asking.value === 'disable' ? confirm.delete(`${base}/2fa`, done) : confirm.post(`${base}/2fa/recovery`, done))
</script>

<template>
    <Head title="حساب من و امنیت" :text="admin.role" icon="user-circle" color="violet" />
    <p v-if="forced" class="mb-4 flex gap-2 rounded-xl bg-amber-500/10 p-3.5 text-amber-700 dark:text-amber-300"><Icon name="shield-warning" />ورود دومرحله‌ای برای همه مدیران اجباری است. برای ادامه، آن را فعال کنید.</p>
    <div v-if="recovery" class="card mb-4 !border-emerald-500/50 p-5"><h2 class="font-bold">کدهای بازیابی شما</h2><p class="mb-3 text-soft">اگر گوشی‌تان را گم کنید با این کدها وارد می‌شوید. همین حالا ذخیره کنید؛ دیگر نمایش داده نمی‌شوند.</p><div class="grid grid-cols-2 gap-2 sm:grid-cols-4"><span v-for="c in recovery" :key="c" class="code rounded-lg bg-raised p-2 !text-center text-[14px]">{{ c }}</span></div><button type="button" class="btn btn-plain btn-sm mt-3" @click="copy(recovery.join('\n'))"><Icon name="copy" size="16" />کپی همه</button></div>
    <div class="grid items-start gap-4 lg:grid-cols-2">
        <section class="card p-5"><h2 class="mb-1 flex items-center gap-2 font-bold"><Icon name="shield-check" class="text-emerald-500" />ورود دومرحله‌ای</h2>
            <template v-if="admin.two_factor"><p class="text-soft">فعال است. {{ fa(admin.recovery_left) }} کد بازیابی باقی مانده است.</p><div class="mt-4 flex gap-2"><button type="button" class="btn btn-plain" @click="asking = 'recovery'">کدهای بازیابی تازه</button><button type="button" class="btn btn-ghost !text-rose-600" @click="asking = 'disable'">خاموش کردن</button></div></template>
            <template v-else><p class="mb-4 text-soft">با یک برنامه مثل Google Authenticator کیوآر را اسکن کنید و کد ۶ رقمی را بنویسید. بعد از آن، دزدیدن رمز به‌تنهایی کافی نیست.</p><div class="flex flex-wrap items-start gap-5"><img :src="`data:image/png;base64,${setup.qr}`" alt="کیوآر ورود دومرحله‌ای" class="size-40 rounded-xl bg-white p-1.5"><form class="min-w-48 grow" @submit.prevent="code.post(`${base}/2fa`, { preserveScroll: true })"><p class="mb-1 text-[12.5px] text-soft">یا این کلید را دستی وارد کنید:</p><button type="button" class="code mb-3 rounded-lg bg-raised p-2 break-all hover:text-primary" @click="copy(setup.secret)">{{ setup.secret }}</button><FormField v-model="code.code" :field="{ type: 'text', name: 'code', label: 'کد ۶ رقمی', ltr: true }" :error="code.errors.code" /><button class="btn btn-primary mt-3" :disabled="code.processing || !code.code">فعال کردن</button></form></div></template></section>
        <form class="card space-y-4 p-5" @submit.prevent="info.post(base, { preserveScroll: true, onSuccess: () => info.reset('current') })"><h2 class="font-bold">مشخصات</h2><FormField v-model="info.name" :field="{ type: 'text', name: 'name', label: 'نام', required: true }" :error="info.errors.name" /><FormField v-model="info.email" :field="{ type: 'text', name: 'email', label: 'نام کاربری ورود', ltr: true, required: true }" :error="info.errors.email" /><FormField v-model="info.telegram_id" :field="{ type: 'number', name: 'telegram_id', label: 'آیدی عددی تلگرام', ltr: true, help: 'با این آیدی از داخل ربات مدیریت می‌کنید و با یک دکمه وارد پنل می‌شوید.' }" :error="info.errors.telegram_id" /><FormField v-if="sensitive()" v-model="info.current" :field="{ type: 'secret', name: 'info-current', label: 'رمز فعلی برای تأیید', required: true }" :error="info.errors.current" /><button class="btn btn-primary" :disabled="info.processing || !info.isDirty">ذخیره</button></form>
        <form class="card space-y-4 p-5" @submit.prevent="pass.post(`${base}/password`, { preserveScroll: true, onSuccess: () => pass.reset() })"><h2 class="font-bold">تغییر رمز</h2><FormField v-model="pass.current" :field="{ type: 'secret', name: 'current', label: 'رمز فعلی', required: true }" :error="pass.errors.current" /><FormField v-model="pass.password" :field="{ type: 'secret', name: 'password', label: 'رمز تازه', required: true, help: 'حداقل ۱۰ نویسه، شامل حرف و عدد' }" :error="pass.errors.password" /><FormField v-model="pass.password_confirmation" :field="{ type: 'secret', name: 'password_confirmation', label: 'تکرار رمز تازه', required: true }" /><button class="btn btn-primary" :disabled="pass.processing || !pass.password">تغییر رمز و خروج بقیه دستگاه‌ها</button></form>
        <section class="card p-5"><h2 class="mb-3 font-bold">آخرین ورودها</h2><p v-if="!logins.length" class="text-soft">هنوز ورودی ثبت نشده است.</p><ul class="divide-y text-[13px]"><li v-for="(l, i) in logins" :key="i" class="flex flex-wrap items-center gap-x-3 py-2"><b>{{ l.date }}</b><span class="code">{{ l.ip }}</span><span class="badge c-slate">{{ l.method }}</span><span class="ltr w-full truncate !text-start text-[11.5px] text-faint">{{ l.agent }}</span></li></ul></section>
    </div>
    <Modal :open="!!asking" :title="asking === 'disable' ? 'خاموش کردن ورود دومرحله‌ای' : 'ساخت کدهای بازیابی تازه'" icon="lock-key" :color="asking === 'disable' ? 'rose' : 'primary'" @close="asking = null"><form id="confirm-form" @submit.prevent="run"><FormField v-model="confirm.current" :field="{ type: 'secret', name: 'confirm-current', label: 'رمز فعلی', required: true }" :error="confirm.errors.current" /></form><template #footer><button type="button" class="btn btn-plain" @click="asking = null">انصراف</button><button form="confirm-form" class="btn" :class="asking === 'disable' ? 'btn-danger' : 'btn-primary'" :disabled="confirm.processing">تأیید</button></template></Modal>
</template>
