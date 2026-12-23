<script setup>
import { onBeforeUnmount, onMounted, ref } from 'vue'
import Icon from '../components/Icon.vue'
import { call } from './http.js'

const props = defineProps({ result: { type: Object, required: true }, email: { type: String, default: '' }, note: { type: Object, default: null } })
const copied = ref('')
const cron = ref(false)
let timer
const check = async () => { try { cron.value = (await call('status')).cron } catch { /* تا پنج دقیقه دوباره امتحان می‌شود */ } if (cron.value) clearInterval(timer) }
onMounted(() => { if (props.result.worker !== 'supervisor') { check(); timer = setInterval(check, 8000) } })
onBeforeUnmount(() => clearInterval(timer))
async function copy(key, text) {
    try { await navigator.clipboard.writeText(text) } catch {
        const area = Object.assign(document.createElement('textarea'), { value: text })
        document.body.append(area); area.select(); document.execCommand('copy'); area.remove()
    }
    copied.value = key
    setTimeout(() => (copied.value = ''), 1600)
}
const places = { cpanel: 'cPanel ← بخش Cron Jobs ← گزینه Once Per Minute', directadmin: 'DirectAdmin ← بخش Cron Jobs؛ همه خانه‌های زمان را * بگذارید', plesk: 'Plesk ← بخش Scheduled Tasks ← نوع Run a command و زمان Cron style: * * * * *' }
</script>

<template>
    <div class="space-y-4">
        <section class="card p-6 text-center"><span class="tile c-emerald mx-auto mb-3 size-14"><Icon name="check-circle" size="32" /></span><h2 class="text-xl font-extrabold">نصب کامل شد</h2><p class="text-soft">نصب‌کننده قفل شد و دیگر باز نمی‌شود.</p>
            <p v-if="note?.warn" class="mx-auto mt-3 max-w-lg rounded-2xl bg-amber-500/10 p-3 text-start text-[13px]">{{ note.text }}</p>
            <div class="mt-5 flex flex-wrap justify-center gap-3"><a class="btn btn-primary" :href="result.panel"><Icon name="sign-in" size="18" />ورود به پنل</a><a v-if="result.bot" class="btn btn-plain" :href="`https://t.me/${result.bot}`" target="_blank" rel="noopener"><Icon name="telegram-logo" size="18" />باز کردن ربات</a></div>
            <p class="mt-3 text-[13px] text-soft">نام کاربری: <b class="ltr text-ink">{{ email }}</b></p></section>
        <section v-if="result.worker !== 'supervisor'" class="card p-5 sm:p-7">
            <div class="mb-2 flex flex-wrap items-center justify-between gap-2"><h2 class="text-lg font-bold">یک کار مانده: کران‌جاب</h2><span class="badge" :class="cron ? 'c-emerald' : 'c-amber'"><Icon :name="cron ? 'check' : 'spinner-gap'" size="14" :class="{ 'animate-spin': !cron }" />{{ cron ? 'کران کار می‌کند' : 'منتظر اولین اجرا' }}</span></div>
            <p class="text-soft">ساخت سرویس، تأیید پرداخت، یادآوری‌ها و بکاپ با کران انجام می‌شود. این دستور را اضافه کنید تا هر دقیقه اجرا شود. مسیر PHP همین هاست در آن گذاشته شده است.</p>
            <p v-if="places[result.kind]" class="mt-2 font-semibold">{{ places[result.kind] }}</p>
            <div class="mt-3 flex items-start gap-2 rounded-2xl bg-raised p-3"><code class="code min-w-0 flex-1 text-start break-all">{{ result.cron }}</code><button class="btn btn-plain btn-sm" @click="copy('cron', result.cron)">{{ copied === 'cron' ? 'کپی شد' : 'کپی' }}</button></div>
            <details class="mt-3 text-[13px] text-soft"><summary>هاست من کران‌جاب ندارد</summary><p class="mt-2">در سایت cron-job.org رایگان ثبت‌نام کنید و این آدرس را با فاصله یک دقیقه اضافه کنید:</p><div class="mt-2 flex items-start gap-2 rounded-2xl bg-raised p-3"><code class="code min-w-0 flex-1 text-start break-all">{{ result.web_cron }}</code><button class="btn btn-plain btn-sm" @click="copy('web', result.web_cron)">{{ copied === 'web' ? 'کپی شد' : 'کپی' }}</button></div></details>
        </section>
        <section class="card p-5 sm:p-7"><h2 class="mb-3 text-lg font-bold">قدم‌های بعدی در پنل</h2><ol class="list-decimal space-y-1.5 ps-5 text-soft"><li>«سرورها» را باز کنید و پنل VPN خود (مرزبان، 3x-ui و …) را وصل کنید.</li><li>در «محصولات» یک پلن بسازید و سرورهایش را انتخاب کنید.</li><li>در «درگاه‌های پرداخت» کارت‌به‌کارت، زرین‌پال یا تتر را روشن کنید.</li><li>در ربات <span class="code">/start</span> بزنید و یک خرید آزمایشی انجام دهید.</li></ol></section>
    </div>
</template>
