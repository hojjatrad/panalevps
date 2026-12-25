<script setup>
import { Link, router, usePage } from '@inertiajs/vue3'
import { computed, ref } from 'vue'
import Fields from '../../components/Fields.vue'
import Head from '../../components/Head.vue'
import Icon from '../../components/Icon.vue'
import { api } from '../../lib/api'
import { fa, num } from '../../lib/format'

const props = defineProps({ drivers: { type: Array, required: true }, locations: { type: Array, required: true } })
const page = usePage()
const base = page.props.app.base
const mode = ref('panel')
const input = ref({ url: '', auth: 'password', username: '', password: '', api_key: '', driver: null, insecure_tls: false, ssh_host: '', ssh_port: 22, ssh_user: 'root', ssh_auth: 'password', ssh_password: '', ssh_key: '' })
const result = ref(null)
const busy = ref(false)
const stage = ref(0)
const STAGES = ['پیدا کردن آدرس و پورت…', 'تشخیص نوع پنل…', 'ورود به پنل…', 'خواندن Inboundها و قابلیت‌ها…']
const save = ref({ name: '', location_id: null, new_location: '', country: '', capacity: null, options: {}, selftest: true })
const errors = computed(() => page.props.errors ?? {})
const special = ['manual', 'custom']
const driver = computed(() => props.drivers.find((d) => d.key === (mode.value === 'panel' || mode.value === 'ssh' ? result.value?.driver : mode.value)))
const options = computed(() => props.drivers.filter((d) => !special.includes(d.key) && (mode.value === 'ssh') === d.auth.includes('ssh')).map((d) => ({ value: d.key, label: d.label })))
const fields = computed(() => (mode.value === 'panel' ? [
    { type: 'text', name: 'url', label: 'آدرس پنل', ltr: true, required: true, full: true, placeholder: 'https://panel.example.com:2053/secretpath', help: 'همان آدرسی که در مرورگر باز می‌کنید. پورت و مسیر مخفی را هم بنویسید. خروجی JSON نصب Outline هم پذیرفته می‌شود.' },
    { type: 'select', name: 'auth', label: 'روش ورود', required: true, options: [{ value: 'password', label: 'نام کاربری و رمز' }, { value: 'api_key', label: 'کلید API یا توکن' }] },
    { type: 'select', name: 'driver', label: 'نوع پنل', options: options.value, placeholder: 'تشخیص خودکار (پیشنهادی)' },
    { type: 'text', name: 'username', label: 'نام کاربری', ltr: true, showIf: { field: 'auth', values: ['password'] } }, { type: 'secret', name: 'password', label: 'رمز', ltr: true, showIf: { field: 'auth', values: ['password'] } }, { type: 'secret', name: 'api_key', label: 'کلید API', ltr: true, full: true, showIf: { field: 'auth', values: ['api_key'] } },
] : [
    { type: 'text', name: 'ssh_host', label: 'آدرس یا آی‌پی سرور', ltr: true, required: true, placeholder: '203.0.113.10' }, { type: 'number', name: 'ssh_port', label: 'پورت SSH', ltr: true, default: 22 }, { type: 'text', name: 'ssh_user', label: 'کاربر', ltr: true },
    { type: 'select', name: 'ssh_auth', label: 'روش ورود', required: true, options: [{ value: 'password', label: 'رمز' }, { value: 'key', label: 'کلید خصوصی' }] }, { type: 'secret', name: 'ssh_password', label: 'رمز SSH', ltr: true, showIf: { field: 'ssh_auth', values: ['password'] } }, { type: 'textarea', name: 'ssh_key', label: 'کلید خصوصی', ltr: true, full: true, showIf: { field: 'ssh_auth', values: ['key'] } },
    { type: 'select', name: 'driver', label: 'نوع سرویس', options: options.value, placeholder: 'تشخیص خودکار (پیشنهادی)' },
]))
const payload = () => {
    const i = input.value
    if (mode.value === 'panel') return { url: i.url, driver: i.driver, insecure_tls: i.insecure_tls, ...(i.auth === 'password' ? { username: i.username, password: i.password } : { api_key: i.api_key }) }
    if (mode.value === 'ssh') return { ssh_host: i.ssh_host, ssh_port: i.ssh_port, ssh_user: i.ssh_user, driver: i.driver, ...(i.ssh_auth === 'password' ? { ssh_password: i.ssh_password } : { ssh_key: i.ssh_key }) }
    return { driver: mode.value, url: i.url, api_key: i.api_key }
}
async function detect(forced) {
    if (forced) input.value.driver = forced
    busy.value = true
    result.value = null
    stage.value = 0
    const ticker = setInterval(() => (stage.value = Math.min(STAGES.length - 1, stage.value + 1)), 1300)
    try {
        result.value = await api(`${base}/servers/detect`, { method: 'POST', body: payload() })
        if (result.value.ok) { save.value.options = Object.fromEntries((props.drivers.find((d) => d.key === result.value.driver)?.options ?? []).map((f) => [f.name, f.default ?? null])); save.value.name ||= result.value.label }
    } catch (error) { result.value = { ok: false, message: error.message, hint: '', alternatives: [] } } finally { clearInterval(ticker); busy.value = false }
}
function choose(key) { mode.value = key; result.value = null; if (special.includes(key)) save.value.options = Object.fromEntries((props.drivers.find((d) => d.key === key)?.options ?? []).map((f) => [f.name, f.default ?? null])) }
const store = () => { busy.value = true; router.post(`${base}/servers`, { ...payload(), ...save.value }, { onFinish: () => (busy.value = false) }) }
const ready = computed(() => special.includes(mode.value) || result.value?.ok)
const caps = computed(() => Object.entries(result.value?.labels ?? {}).map(([k, label]) => ({ label, on: !!result.value.capabilities[k] })))
</script>

<template>
    <Head title="اتصال هوشمند سرور" text="هر اطلاعاتی دارید وارد کنید؛ نوع پنل، نسخه و قابلیت‌ها خودکار پیدا می‌شود." icon="hard-drives" color="teal"><Link :href="`${base}/r/servers`" class="btn btn-plain"><Icon name="arrow-right" size="18" />سرورها</Link></Head>
    <div class="latin mb-4 grid gap-2 sm:grid-cols-2 lg:grid-cols-4">
        <button v-for="[key, icon, title, text] in [['panel', 'browser', 'پنل تحت وب', 'Marzban، 3x-ui، Hiddify، Remnawave و …'], ['ssh', 'terminal-window', 'سرور با SSH', 'WireGuard، OpenVPN، ocserv، L2TP'], ['manual', 'archive', 'کانفیگ دستی', 'فروش کانفیگ‌هایی که خودتان دارید'], ['custom', 'code', 'درایور سفارشی', 'هر پنلی که API دارد، بدون کدنویسی']]" :key="key" type="button" class="card flex items-center gap-3 p-4 text-start transition-colors" :class="mode === key ? '!border-primary bg-primary-soft' : 'hover:bg-raised'" @click="choose(key)"><span class="tile c-teal size-11"><Icon :name="icon" size="24" /></span><span><b>{{ title }}</b><span class="block text-[12px] text-soft">{{ text }}</span></span></button>
    </div>
    <div class="grid items-start gap-4 lg:grid-cols-2">
        <form v-if="!special.includes(mode)" class="card p-5" @submit.prevent="detect()">
            <Fields v-model="input" :fields="fields" :errors="errors" />
            <label v-if="mode === 'panel'" class="mt-4 flex items-center gap-2.5 text-[13px] text-soft"><input v-model="input.insecure_tls" type="checkbox" class="size-4 accent-(--primary)">گواهی SSL این پنل Self-Signed است</label>
            <button class="btn btn-primary mt-5 w-full !h-11" :disabled="busy || (mode === 'panel' ? !input.url : !input.ssh_host)"><Icon name="magnifying-glass" size="19" />{{ busy ? 'در حال بررسی…' : 'بررسی و تشخیص' }}</button>
            <p class="mt-3 flex gap-2 text-[12.5px] text-faint"><Icon name="lock-key" size="16" />اطلاعات ورود رمزنگاری‌شده ذخیره می‌شود و دیگر نمایش داده نمی‌شود. بررسی فقط خواندنی است و چیزی را تغییر نمی‌دهد.</p>
        </form>

        <div class="space-y-4" :class="special.includes(mode) ? 'lg:col-span-2' : ''">
            <div v-if="busy && !result" class="card p-5"><p v-for="(s, i) in STAGES" :key="s" class="flex items-center gap-3 py-2" :class="i > stage ? 'text-faint' : ''"><Icon v-if="i < stage" name="check-circle" class="text-emerald-500" /><span v-else-if="i === stage" class="size-5 animate-spin rounded-full border-2 border-t-primary" /><span v-else class="size-5 rounded-full border-2" />{{ s }}</p></div>

            <div v-else-if="result && !result.ok" class="card !border-rose-500/40 p-5">
                <div class="flex items-start gap-3"><span class="tile c-rose size-11"><Icon name="plugs" size="24" /></span><div><h2 class="font-bold">{{ result.message }}</h2><p v-if="result.hint" class="mt-1 text-soft">{{ result.hint }}</p></div></div>
                <div v-if="result.alternatives?.length" class="mt-4 border-t pt-4"><p class="mb-2 text-[13px] text-soft">این پنل‌ها محتمل‌ترند. یکی را انتخاب کنید:</p><button v-for="a in result.alternatives" :key="a.driver" type="button" class="btn btn-plain me-2 mb-2" @click="detect(a.driver)">{{ a.label }}<span class="badge c-slate">{{ fa(a.score) }}٪</span></button></div>
            </div>

            <div v-else-if="result?.ok" class="card p-5">
                <div class="flex items-center gap-3"><span class="tile size-12 !rounded-2xl" :class="`c-${result.color || 'teal'}`"><Icon name="hard-drives" size="27" /></span><div class="grow"><h2 class="text-lg font-extrabold">{{ result.label }} <span v-if="result.version" class="text-[13px] font-normal text-soft">نسخه {{ result.version }}</span></h2><p class="ltr truncate !text-start text-[12.5px] text-soft">{{ result.url }}</p></div><span class="badge c-emerald">{{ fa(result.confidence) }}٪ مطمئن</span></div>
                <div class="mt-4 grid grid-cols-3 gap-2 text-center"><div v-for="[l, v] in [['پینگ', `${num(result.ping)} ms`], ['کاربران', result.users === null ? '—' : num(result.users)], [result.structure?.label ?? 'Inbound', num(result.structure?.inbounds?.length ?? 0)]]" :key="l" class="rounded-xl bg-raised p-2.5"><p class="text-[12px] text-soft">{{ l }}</p><b>{{ v }}</b></div></div>
                <p v-for="w in result.warnings" :key="w" class="mt-3 flex gap-2 rounded-xl bg-amber-500/10 p-3 text-[13px] text-amber-700 dark:text-amber-300"><Icon name="warning" size="18" />{{ w }}</p>
                <div class="mt-4 flex flex-wrap gap-1.5"><span v-for="c in caps" :key="c.label" class="badge" :class="c.on ? 'c-emerald' : 'c-slate opacity-60'"><Icon :name="c.on ? 'check' : 'x'" size="13" />{{ c.label }}</span></div>
                <p v-if="result.alternatives?.length" class="mt-4 text-[13px] text-soft">پنل دیگری است؟ <button v-for="a in result.alternatives" :key="a.driver" type="button" class="me-2 text-primary underline" @click="detect(a.driver)">{{ a.label }} ({{ fa(a.score) }}٪)</button></p>
            </div>

            <form v-if="ready" class="card p-5" @submit.prevent="store">
                <h2 class="mb-4 font-bold">ثبت سرور</h2>
                <Fields v-model="save" :errors="errors" :fields="[{ type: 'text', name: 'name', label: 'نام سرور', required: true, placeholder: 'آلمان ۱' }, { type: 'number', name: 'capacity', label: 'ظرفیت سرویس فعال', help: 'خالی یعنی نامحدود' }, { type: 'select', name: 'location_id', label: 'لوکیشن', options: locations, placeholder: 'لوکیشن تازه می‌سازم' }, ...(save.location_id ? [] : [{ type: 'text', name: 'new_location', label: 'نام لوکیشن تازه', placeholder: 'آلمان' }, { type: 'text', name: 'country', label: 'کد دو حرفی کشور', ltr: true, placeholder: 'DE', help: 'برای نمایش پرچم' }])]" />
                <div v-if="driver?.options.length" class="mt-5 border-t pt-5"><h3 class="mb-3 font-semibold">تنظیمات {{ driver.label }}</h3><Fields v-model="save.options" :fields="driver.options" :errors="errors" /></div>
                <label v-if="!special.includes(mode)" class="mt-5 flex items-center gap-2.5"><input v-model="save.selftest" type="checkbox" class="size-4 accent-(--primary)">با یک کاربر آزمایشی تست کن <span class="text-[12.5px] text-soft">(ساخته و بلافاصله حذف می‌شود)</span></label>
                <button class="btn btn-primary mt-5 w-full !h-11" :disabled="busy || !save.name"><Icon name="check" size="19" />{{ busy ? 'در حال ثبت…' : 'ثبت سرور' }}</button>
            </form>
            <div v-if="!busy && !result && !special.includes(mode)" class="card flex flex-col items-center gap-2 p-10 text-center text-soft"><Icon name="plugs-connected" size="44" class="text-faint" /><p>نتیجه تشخیص اینجا نمایش داده می‌شود: نوع پنل، نسخه، پینگ، Inboundها و قابلیت‌ها.</p></div>
        </div>
    </div>
</template>
