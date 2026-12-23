<script setup>
import { computed, reactive, ref } from 'vue'
import Icon from '../components/Icon.vue'
import Finish from './Finish.vue'
import Requirements from './Requirements.vue'
import TextInput from './TextInput.vue'
import { post } from './http.js'

const props = defineProps({ boot: { type: Object, required: true } })
const steps = [['check', 'بررسی هاست', 'shield-check'], ['db', 'دیتابیس', 'database'], ['site', 'سایت', 'globe'], ['admin', 'مدیر', 'user'], ['bot', 'ربات', 'telegram-logo'], ['run', 'نصب', 'rocket-launch'], ['done', 'پایان', 'check-circle']]
const at = ref(0)
const busy = ref(false)
const error = ref('')
const note = reactive({ db: null, site: null, bot: null })
const form = reactive({
    db: { host: 'localhost', port: 3306, database: '', username: '', password: '' }, fresh: false, app_key: '',
    url: props.boot.url.replace(/^http:/, 'https:'), brand: '', panel_path: 'panel', proxied: props.boot.proxied,
    name: '', email: '', password: '', telegram_id: '',
    token: '', api_base: '', proxy: '',
})
const more = reactive({ db: false, site: false, bot: false })
const log = reactive({})
const result = ref(null)
const locked = !props.boot.token
const strength = computed(() => { const p = form.password; return Math.min(4, (p.length >= 10) + (p.length >= 14) + /[a-z]/i.test(p) * /\d/.test(p) + /[^a-z0-9]/i.test(p)) })
const ready = computed(() => ({
    check: true, db: form.db.database.trim() && form.db.username.trim(), site: form.url.trim() && form.brand.trim() && /^[a-z0-9][a-z0-9_-]{2,40}$/i.test(form.panel_path),
    admin: form.email.trim().length >= 3 && !/\s/.test(form.email.trim()) && form.password.length >= 10, bot: true,
})[steps[at.value][0]])

async function next() {
    error.value = ''
    const key = steps[at.value][0]
    busy.value = true
    try {
        if (key === 'db') {
            const info = await post('database', { db: form.db })
            // داده نصب قبلی یا جدول‌های برنامه دیگر: پیش از ادامه باید انتخاب شود
            const asked = note.db?.tables !== undefined && note.db.database === form.db.database
            note.db = { ...info, database: form.db.database }
            if (info.tables > 0 && !asked) return
        }
        if (key === 'site') {
            const info = await post('site', { url: form.url })
            form.url = info.url
            const seen = note.site?.url === info.url
            note.site = info
            if (info.status !== 'ok' && !seen) return
        }
        if (key === 'bot') {
            if (form.token.trim()) note.bot = await post('bot', { token: form.token, api_base: form.api_base, proxy: form.proxy })
            at.value++
            return void install()
        }
        at.value++
    } catch (e) {
        error.value = e.message
        if (key === 'bot') more.bot = true
    } finally {
        busy.value = false
        scrollTo({ top: 0, behavior: 'smooth' })
    }
}

const payload = {
    env: () => ({ db: form.db, url: form.url, brand: form.brand, panel_path: form.panel_path, proxied: form.proxied, api_base: form.api_base, proxy: form.proxy, app_key: form.app_key }),
    tables: (again) => ({ fresh: form.fresh && !again }), data: () => ({ brand: form.brand }),
    admin: () => ({ name: form.name, email: form.email, password: form.password, telegram_id: form.telegram_id }), bot: () => ({ token: form.token, brand: form.brand }), finish: () => ({}),
}
const names = Object.keys(props.boot.steps)
const percent = computed(() => Math.round(names.reduce((sum, k) => sum + (log[k]?.state === 'done' ? 100 : log[k]?.percent ?? 0), 0) / names.length))
async function install() {
    error.value = ''
    for (const step of names) {
        if (log[step]?.state === 'done') continue
        let again = false
        try {
            do {
                log[step] = { state: 'run', text: log[step]?.text ?? '', percent: log[step]?.percent ?? 0 }
                const answer = await post(`run/${step}`, payload[step](again))
                again = !!answer.again
                log[step] = { state: again ? 'run' : 'done', text: answer.message, percent: answer.percent ?? 100, warn: answer.warning }
                if (step === 'finish') result.value = answer
            } while (again)
        } catch (e) {
            log[step] = { state: 'fail', text: e.message }
            return
        }
    }
    setTimeout(() => at.value++, 700)
}
function back() {
    error.value = ''
    if (steps[at.value][0] === 'run') for (const key of names) delete log[key]
    at.value--
}
</script>

<template>
    <main class="mx-auto max-w-3xl px-4 py-6 sm:py-10">
        <header class="mb-6 flex items-center gap-3"><span class="tile c-primary size-12"><Icon name="rocket-launch" size="26" /></span><div class="min-w-0"><h1 class="text-xl font-extrabold">نصب پنل فروش</h1><p class="text-[13px] text-soft">نسخه {{ boot.version }}</p></div></header>

        <section v-if="locked" class="card p-6"><h2 class="mb-2 text-lg font-bold">نصب در مرورگر دیگری باز است</h2><p class="text-soft">برای امنیت، نصب فقط در همان مرورگری ادامه پیدا می‌کند که شروع شده است. اگر آن مرورگر در دسترس نیست، فایل زیر را از هاست حذف و این صفحه را دوباره باز کنید:</p><p class="code mt-3 rounded-xl bg-raised p-3">{{ boot.token_file }}</p></section>

        <template v-else>
            <nav class="mb-6" aria-label="مراحل نصب">
                <ol class="flex items-center gap-1.5">
                    <li v-for="([key, label, icon], i) in steps" :key="key" class="flex-1" :aria-current="i === at ? 'step' : undefined">
                        <span class="block h-1.5 rounded-full transition-colors" :class="i < at ? 'bg-emerald-500' : i === at ? 'bg-primary' : 'bg-line'" />
                        <span class="mt-2 hidden items-center gap-1.5 text-[12.5px] sm:flex" :class="i === at ? 'font-bold' : 'text-faint'"><Icon :name="i < at ? 'check' : icon" size="16" />{{ label }}</span>
                    </li>
                </ol>
                <p class="mt-2 text-[13px] text-soft sm:hidden">مرحله {{ (at + 1).toLocaleString('fa') }} از {{ steps.length.toLocaleString('fa') }}: <b class="text-ink">{{ steps[at][1] }}</b></p>
            </nav>

            <p v-if="error" class="mb-4 flex gap-2.5 rounded-2xl bg-rose-500/10 p-4 text-rose-700 dark:text-rose-300" role="alert"><Icon name="warning-circle" size="21" />{{ error }}</p>

            <Requirements v-if="steps[at][0] === 'check'" @next="at++" />

            <form v-else-if="steps[at][0] === 'db'" class="card grid gap-4 p-5 sm:grid-cols-2 sm:p-7" @submit.prevent="next">
                <div class="sm:col-span-2"><h2 class="text-lg font-bold">دیتابیس</h2><p class="text-soft">در cPanel از بخش MySQL Databases یک دیتابیس و یک کاربر بسازید، کاربر را با ALL PRIVILEGES به دیتابیس اضافه کنید و همان نام‌ها را اینجا بنویسید.</p></div>
                <TextInput v-model="form.db.database" label="نام دیتابیس" placeholder="user_shop" autofocus />
                <TextInput v-model="form.db.username" label="نام کاربری دیتابیس" placeholder="user_shop" />
                <TextInput v-model="form.db.password" label="رمز دیتابیس" secret class="sm:col-span-2" />
                <template v-if="more.db"><TextInput v-model="form.db.host" label="آدرس سرور دیتابیس" hint="روی هاست همان localhost درست است." /><TextInput v-model="form.db.port" label="پورت" inputmode="numeric" /></template>
                <button v-else type="button" class="btn btn-ghost btn-sm justify-self-start" @click="more.db = true">سرور دیتابیس جداست</button>
                <div v-if="note.db?.tables" class="space-y-3 rounded-2xl bg-amber-500/10 p-4 sm:col-span-2">
                    <p class="font-semibold">{{ note.db.ours ? 'در این دیتابیس داده‌های یک نصب قبلی همین برنامه هست.' : `این دیتابیس خالی نیست و ${note.db.tables.toLocaleString('fa')} جدول دارد.` }}</p>
                    <label class="flex items-start gap-2.5"><input v-model="form.fresh" type="radio" :value="false" class="mt-1.5 accent-(--primary)"><span>{{ note.db.ours ? 'ادامه با همین داده‌ها؛ کاربران و سرویس‌ها حفظ می‌شوند.' : 'جدول‌های فعلی بمانند و جدول‌های این برنامه کنارشان ساخته شود.' }}</span></label>
                    <label class="flex items-start gap-2.5"><input v-model="form.fresh" type="radio" :value="true" class="mt-1.5 accent-(--primary)"><span>پاک کردن همه جدول‌ها و نصب تازه. <b class="text-rose-600">این کار برگشت ندارد.</b></span></label>
                    <TextInput v-if="note.db.ours && !form.fresh && !boot.has_key" v-model="form.app_key" label="کلید APP_KEY نصب قبلی" hint="از فایل .env قبلی کپی کنید. بدون آن، توکن ربات‌ها و رمز پنل‌ها خوانده نمی‌شود و باید دوباره وارد شوند." placeholder="base64:…" />
                </div>
                <p v-if="note.db?.warning" class="text-amber-600 sm:col-span-2">{{ note.db.version }}: {{ note.db.warning }}</p>
                <footer class="flex justify-between gap-3 sm:col-span-2"><button type="button" class="btn btn-ghost" @click="back">بازگشت</button><button class="btn btn-primary" :disabled="busy || !ready">{{ busy ? 'در حال اتصال…' : note.db?.tables ? 'ادامه' : 'بررسی اتصال و ادامه' }}</button></footer>
            </form>

            <form v-else-if="steps[at][0] === 'site'" class="card grid gap-4 p-5 sm:grid-cols-2 sm:p-7" @submit.prevent="next">
                <div class="sm:col-span-2"><h2 class="text-lg font-bold">سایت و فروشگاه</h2><p class="text-soft">همین دامنه آدرس پنل، لینک اشتراک مشتری‌ها و وب‌هوک ربات می‌شود.</p></div>
                <TextInput v-model="form.brand" label="نام فروشگاه" placeholder="مثلاً: وی‌پی‌ان آسان" text autofocus />
                <TextInput v-model="form.url" label="آدرس سایت" placeholder="https://shop.example.com" />
                <TextInput v-model="form.panel_path" label="مسیر ورود پنل" :hint="`ورود: ${form.url}/${form.panel_path}`" class="sm:col-span-2" />
                <label class="flex items-center gap-2.5 sm:col-span-2"><input v-model="form.proxied" type="checkbox" class="size-4 accent-(--primary)">دامنه پشت Cloudflare (ابر نارنجی) یا پروکسی دیگری است</label>
                <p v-if="note.site && note.site.status !== 'ok'" class="flex gap-2.5 rounded-2xl p-4 sm:col-span-2" :class="note.site.status === 'error' ? 'bg-rose-500/10 text-rose-700 dark:text-rose-300' : 'bg-amber-500/10'"><Icon name="lock-key" size="20" /><span>{{ note.site.message }}<br><small>می‌توانید ادامه دهید و وب‌هوک را بعداً از پنل ثبت کنید.</small></span></p>
                <footer class="flex justify-between gap-3 sm:col-span-2"><button type="button" class="btn btn-ghost" @click="back">بازگشت</button><button class="btn btn-primary" :disabled="busy || !ready">{{ busy ? 'در حال بررسی SSL…' : 'ادامه' }}</button></footer>
            </form>

            <form v-else-if="steps[at][0] === 'admin'" class="card grid gap-4 p-5 sm:grid-cols-2 sm:p-7" @submit.prevent="next">
                <div class="sm:col-span-2"><h2 class="text-lg font-bold">حساب مدیر کل</h2><p class="text-soft">با این حساب وارد پنل می‌شوید. اگر آیدی تلگرام را هم بنویسید، دکمه «مدیریت» داخل ربات برایتان باز می‌شود.</p></div>
                <TextInput v-model="form.name" label="نام" placeholder="علی رضایی" text autofocus />
                <TextInput v-model="form.email" label="نام کاربری یا ایمیل" placeholder="admin" autocomplete="username" />
                <div><TextInput v-model="form.password" label="رمز عبور" secret autocomplete="new-password" hint="حداقل ۱۰ نویسه" />
                    <span class="mt-2 grid grid-cols-4 gap-1" aria-hidden="true"><i v-for="n in 4" :key="n" class="h-1 rounded-full" :class="n <= strength ? ['bg-rose-500', 'bg-amber-500', 'bg-lime-500', 'bg-emerald-500'][strength - 1] : 'bg-line'" /></span></div>
                <TextInput v-model="form.telegram_id" label="آیدی عددی تلگرام (اختیاری)" placeholder="123456789" inputmode="numeric" hint="از ربات @userinfobot بگیرید." />
                <footer class="flex justify-between gap-3 sm:col-span-2"><button type="button" class="btn btn-ghost" @click="back">بازگشت</button><button class="btn btn-primary" :disabled="!ready">ادامه</button></footer>
            </form>

            <form v-else-if="steps[at][0] === 'bot'" class="card grid gap-4 p-5 sm:p-7" @submit.prevent="next">
                <div><h2 class="text-lg font-bold">ربات تلگرام</h2><p class="text-soft">در تلگرام به <span class="ltr">@BotFather</span> پیام دهید، <span class="code">/newbot</span> را بزنید و توکن را اینجا بگذارید.</p></div>
                <TextInput v-model="form.token" label="توکن ربات" placeholder="1234567890:AAE…" secret autofocus />
                <template v-if="more.bot">
                    <p class="rounded-2xl bg-raised p-4 text-[13px] text-soft">بعضی هاست‌های ایران به تلگرام وصل نمی‌شوند. در این حالت یک پروکسی یا آدرس Local Bot API Server خودتان را بنویسید.</p>
                    <TextInput v-model="form.proxy" label="پروکسی اتصال به تلگرام" placeholder="socks5h://user:pass@host:port" /><TextInput v-model="form.api_base" label="آدرس Bot API" placeholder="https://api.telegram.org" />
                </template>
                <button v-else type="button" class="btn btn-ghost btn-sm justify-self-start" @click="more.bot = true">هاست من به تلگرام دسترسی ندارد</button>
                <footer class="flex flex-wrap justify-between gap-3"><button type="button" class="btn btn-ghost" @click="back">بازگشت</button><button class="btn btn-primary" :disabled="busy">{{ busy ? 'در حال بررسی توکن…' : form.token.trim() ? 'شروع نصب' : 'فعلاً بدون ربات، شروع نصب' }}</button></footer>
            </form>

            <section v-else-if="steps[at][0] === 'run'" class="card p-5 sm:p-7">
                <div class="mb-5 flex items-center justify-between"><h2 class="text-lg font-bold">در حال نصب</h2><b class="tabular-nums">{{ percent.toLocaleString('fa') }}٪</b></div>
                <div class="mb-6 h-2.5 overflow-hidden rounded-full bg-raised" role="progressbar" :aria-valuenow="percent" aria-valuemin="0" aria-valuemax="100"><span class="block h-full rounded-full bg-primary transition-[width] duration-500" :style="{ width: percent + '%' }" /></div>
                <ul class="space-y-3">
                    <li v-for="(label, key) in boot.steps" :key="key" class="flex items-start gap-3">
                        <span class="tile size-8" :class="{ done: log[key]?.warn ? 'c-amber' : 'c-emerald', fail: 'c-rose', run: 'c-primary' }[log[key]?.state] ?? 'c-gray'"><Icon :name="{ done: log[key]?.warn ? 'warning' : 'check', fail: 'x', run: 'spinner-gap' }[log[key]?.state] ?? 'circle'" size="17" :class="{ 'animate-spin': log[key]?.state === 'run' }" /></span>
                        <div class="min-w-0 flex-1"><b :class="{ 'text-faint': !log[key] }">{{ label }}</b><p v-if="log[key]?.text" class="text-[13px] break-words" :class="log[key].state === 'fail' ? 'text-rose-600' : 'text-soft'">{{ log[key].text }}</p></div>
                    </li>
                </ul>
                <footer v-if="Object.values(log).some((l) => l.state === 'fail')" class="mt-6 flex justify-between gap-3"><button class="btn btn-ghost" @click="back">بازگشت و اصلاح</button><button class="btn btn-primary" @click="install">تلاش دوباره</button></footer>
            </section>

            <Finish v-else :result="result" :email="form.email" :note="log.bot" />
        </template>
    </main>
</template>
