<script setup>
import { computed, onMounted, ref } from 'vue'
import { del, get, post } from '../api'
import CopyBox from '../components/CopyBox.vue'
import Icon from '../components/Icon.vue'
import Ring from '../components/Ring.vue'
import Row from '../components/Row.vue'
import Sheet from '../components/Sheet.vue'
import Switch from '../components/Switch.vue'
import { ago, bytes, days as dayText, fa, jalali, money, place, STATUS } from '../format'
import { ask, back, copy, go, refreshServices, replace, run, state, toast } from '../store'
import { tg } from '../tg'

const props = defineProps({ id: { type: Number, required: true } })
const service = ref(state.services?.find((s) => s.id === props.id) ?? null)
const stale = ref(false)
const failed = ref('')
const busy = ref(false)
const configs = ref(null)
const account = ref(null)
const reveal = ref(false)
const sheet = ref('')
const show = (name) => computed({ get: () => sheet.value === name, set: (on) => { sheet.value = on ? name : '' } })
const sheets = Object.fromEntries(['qr', 'configs', 'rename', 'transfer', 'units', 'location', 'protocol', 'app'].map((n) => [n, show(n)]))
const name = ref('')
const receiver = ref('')
const kind = ref('volume')
const units = ref(10)
const places = ref(null)
const protocols = ref(null)

const s = computed(() => service.value)
const can = computed(() => s.value?.can ?? {})
const live = computed(() => ['active', 'on_hold'].includes(s.value?.status))
const unlimited = computed(() => s.value?.usage.total === 0)
const price = computed(() => units.value * (kind.value === 'volume' ? can.value.gb_price : can.value.day_price))
const actions = computed(() => [
    can.value.volume && { key: 'volume', label: 'حجم اضافه', icon: 'database', color: 'sky', run: () => addon('volume') },
    can.value.days && { key: 'days', label: 'روز اضافه', icon: 'calendar-plus', color: 'amber', run: () => addon('days') },
    can.value.location && { key: 'location', label: 'تغییر لوکیشن', icon: 'map-pin', color: 'violet', run: move },
].filter(Boolean))

async function load() {
    try {
        const r = await get(`/services/${props.id}`)
        service.value = r.service
        stale.value = r.stale
    } catch (error) {
        failed.value = error.message
    }
}
onMounted(load)

const change = (path, body, note) => run(busy, async () => { service.value = (await post(`/services/${props.id}/${path}`, body)).service; note && toast(note); refreshServices() })
async function openConfigs(which) {
    sheet.value = which
    configs.value ??= await get(`/services/${props.id}/configs?qr=1`).catch((e) => { toast(e.message, 'error'); sheet.value = ''; return null })
}
async function openApp() {
    sheet.value = 'app'
    reveal.value = false
    account.value = await get(`/services/${props.id}/account`).catch((e) => { toast(e.message, 'error'); sheet.value = ''; return null })
}
const manage = async (action, question, note) => {
    if (question && !(await ask(question))) return
    run(busy, async () => { account.value = await post(`/services/${props.id}/account`, { action }); reveal.value = action === 'regenerate'; toast(note) })
}
async function toggle() {
    if (s.value.is_active && !(await ask({ title: 'سرویس خاموش شود؟', text: 'تا وقتی دوباره روشنش کنید، هیچ دستگاهی وصل نمی‌شود. زمان سرویس همچنان می‌گذرد.', yes: 'خاموش کن' }))) return
    change('toggle', { active: !s.value.is_active }, s.value.is_active ? 'سرویس خاموش شد' : 'سرویس روشن شد')
}
async function revoke() {
    if (!(await ask({ title: 'لینک تازه بسازم؟', text: 'لینک و کانفیگ‌های فعلی از کار می‌افتند و باید لینک تازه را در برنامه وارد کنید.', yes: 'لینک تازه', danger: true }))) return
    configs.value = null
    change('revoke', undefined, 'لینک تازه ساخته شد')
}
async function remove() {
    if (!(await ask({ title: 'سرویس حذف شود؟', text: 'این سرویس از فهرست شما پاک می‌شود.', yes: 'حذف', danger: true }))) return
    run(busy, async () => { await del(`/services/${props.id}`); await refreshServices(); toast('سرویس حذف شد'); back() })
}
const rename = () => run(busy, async () => { service.value = (await post(`/services/${props.id}/rename`, { name: name.value })).service; sheet.value = ''; toast('نام سرویس عوض شد'); refreshServices() })
const transfer = () => run(busy, async () => {
    sheet.value = ''
    if (!(await ask({ title: 'سرویس منتقل شود؟', text: `«${s.value.name}» به ${receiver.value} داده می‌شود و دیگر در حساب شما نیست.`, yes: 'انتقال', danger: true }))) return
    await post(`/services/${props.id}/transfer`, { to: receiver.value })
    await refreshServices()
    toast('سرویس منتقل شد')
    back()
})
function addon(type) { kind.value = type; units.value = type === 'volume' ? 10 : 30; sheet.value = 'units' }
const order = (body) => run(busy, async () => { const { order: made } = await post('/orders', { service_id: props.id, ...body }); sheet.value = ''; go('checkout', { id: made.id, initial: made }) })
async function openProtocols() {
    sheet.value = 'protocol'
    protocols.value = (await get(`/services/${props.id}/protocols`).catch((e) => { toast(e.message, 'error'); sheet.value = ''; return {} })).protocols ?? null
}
const switchTo = (p) => run(busy, async () => { service.value = (await post(`/services/${props.id}/protocol`, { protocol_id: p.id })).service; configs.value = null; sheet.value = ''; toast('پروتکل عوض شد؛ لینک اشتراک را در برنامه به‌روز کنید') })
async function move() {
    sheet.value = 'location'
    places.value = await get(`/services/${props.id}/locations`).catch((e) => { toast(e.message, 'error'); sheet.value = ''; return null })
}
</script>

<template>
    <div v-if="failed" class="p-4"><div class="card p-6 text-center"><p class="text-[14.5px] text-soft">{{ failed }}</p><button type="button" class="big big-plain mt-4" @click="failed = ''; load()">دوباره</button></div></div>
    <div v-else-if="!s" class="space-y-4 p-4"><div class="skeleton h-64 !rounded-[26px]" /><div class="skeleton h-40 !rounded-[22px]" /></div>
    <div v-else class="space-y-4 p-4">
        <section class="card flex flex-col items-center px-5 pb-5 pt-6">
            <div class="flex max-w-full items-center gap-2"><h1 class="truncate text-[18px] font-bold">{{ s.name }}</h1><span class="badge" :class="'c-' + STATUS[s.status]">{{ s.status_label }}</span></div>
            <Ring class="my-5" :percent="s.usage.percent" :unlimited="unlimited" :size="168" :width="14">
                <span class="block text-[12.5px] text-faint">{{ unlimited ? 'مصرف‌شده' : 'باقی‌مانده' }}</span>
                <span class="block text-[21px] font-extrabold leading-8">{{ unlimited ? bytes(s.usage.used) : bytes(s.usage.remaining) }}</span>
                <span class="block text-[12.5px] text-faint">{{ unlimited ? 'حجم نامحدود' : `از ${bytes(s.usage.total)}` }}</span>
            </Ring>
            <dl class="grid w-full grid-cols-3 divide-x divide-line text-center">
                <div><dt class="text-[12px] text-faint">زمان مانده</dt><dd class="text-[14.5px] font-bold">{{ s.time.days_left === null ? (s.status === 'on_hold' ? dayText(s.time.days) : 'نامحدود') : `${fa(s.time.days_left)} روز` }}</dd></div>
                <div><dt class="text-[12px] text-faint">لوکیشن</dt><dd class="truncate px-1 text-[14.5px] font-bold">{{ place(s.location) || '—' }}</dd></div>
                <div><dt class="text-[12px] text-faint">دستگاه</dt><dd class="text-[14.5px] font-bold">{{ s.device_limit ? fa(s.device_limit) : 'نامحدود' }}</dd></div>
            </dl>
            <p class="mt-4 text-[12.5px] text-faint">
                <template v-if="s.status === 'on_hold'">زمان با اولین اتصال شروع می‌شود</template>
                <template v-else-if="s.time.expires_at">انقضا: {{ jalali(s.time.expires_at) }}</template>
                <template v-if="s.online"> · <span class="text-emerald-500">آنلاین</span></template><template v-else-if="s.online_at"> · آخرین اتصال {{ ago(s.online_at) }}</template>
            </p>
            <p v-if="stale" class="c-amber mt-3 w-full rounded-xl p-2.5 text-center text-[12.5px]" style="background: color-mix(in oklab, var(--c) 13%, var(--surface))">سرور همین حالا پاسخ نداد؛ این عددها از {{ ago(s.synced_at) || 'قبل' }} است.</p>
        </section>

        <p v-if="s.disabled_by_support" class="rounded-2xl bg-rose-500/10 p-4 text-[13.5px] leading-6 text-rose-500">این سرویس را پشتیبانی خاموش کرده است. برای پیگیری تیکت بفرستید.</p>

        <section v-if="s.subscription_url" class="card p-4">
            <div class="grid grid-cols-2 gap-2.5">
                <button type="button" class="big big-primary" @click="copy(s.subscription_url, 'لینک اشتراک کپی شد')"><Icon name="copy" size="19" /> کپی لینک</button>
                <button type="button" class="big big-plain" @click="tg.open(s.subscription_url)"><Icon name="plugs-connected" size="20" /> اتصال سریع</button>
                <button type="button" class="big big-plain" @click="openConfigs('qr')"><Icon name="qr-code" size="20" /> کیوآر</button>
                <button type="button" class="big big-plain" @click="openConfigs('configs')"><Icon name="list-dashes" size="19" /> کانفیگ‌ها</button>
            </div>
            <button type="button" class="mt-3 flex w-full items-center justify-center gap-2 py-1 text-[13.5px] font-medium text-primary" @click="go('help', { service: true })"><Icon name="graduation-cap" size="18" /> چطور وصل شوم؟</button>
        </section>

        <button v-if="can.renew" type="button" class="big big-tint" @click="go('renew', { id })"><Icon name="arrows-clockwise" size="19" /> تمدید سرویس</button>
        <section v-if="actions.length" class="grid gap-2.5" :style="{ gridTemplateColumns: `repeat(${actions.length}, minmax(0, 1fr))` }">
            <button v-for="a in actions" :key="a.key" type="button" class="card flex flex-col items-center gap-2 px-1 py-3.5 text-[12.5px] font-medium active:bg-raised" :class="'c-' + a.color" @click="a.run"><span class="tile size-11"><Icon :name="a.icon" size="24" /></span>{{ a.label }}</button>
        </section>

        <section class="card divide-y divide-line overflow-hidden">
            <Row v-if="can.toggle" icon="pulse" color="green" title="سرویس روشن باشد" :note="s.is_active ? 'همه دستگاه‌ها وصل می‌شوند' : 'هیچ دستگاهی وصل نمی‌شود'" @click="toggle"><Switch :on="s.is_active" :busy="busy" /></Row>
            <Row v-if="can.auto_renew" icon="arrows-clockwise" color="sky" title="تمدید خودکار" note="پیش از پایان، از کیف پول تمدید می‌شود" @click="change('auto-renew', { on: !s.auto_renew }, s.auto_renew ? 'تمدید خودکار خاموش شد' : 'تمدید خودکار روشن شد')"><Switch :on="s.auto_renew" :busy="busy" /></Row>
            <Row v-if="live" icon="device-mobile" color="violet" title="حساب نرم‌افزار" note="نام کاربری و رمز ورود به برنامه" @click="openApp" />
            <Row icon="pencil-simple" color="slate" title="تغییر نام" :note="s.product?.name ? `پلن: ${s.product.name}` : ''" @click="name = s.name; sheet = 'rename'" />
            <Row v-if="can.revoke" icon="link-break" color="amber" title="ساخت لینک تازه" note="اگر لینک دست کس دیگری افتاده" @click="revoke" />
            <Row v-if="can.protocol" icon="swap" color="teal" title="تغییر پروتکل" note="اگر روی اینترنت شما کند است" @click="openProtocols" />
            <Row v-if="can.transfer" icon="arrows-left-right" color="indigo" title="انتقال به کاربر دیگر" @click="receiver = ''; sheet = 'transfer'" />
            <Row v-if="can.delete" icon="trash" title="حذف سرویس" danger @click="remove" />
        </section>

        <Sheet v-model="sheets.qr.value" title="کیوآر اتصال">
            <div v-if="!configs" class="skeleton mx-auto size-64" />
            <template v-else>
                <img v-if="configs.qr" :src="configs.qr" alt="کیوآر لینک اشتراک" class="mx-auto w-64 rounded-[22px] bg-white p-3">
                <p class="mx-auto my-4 max-w-xs text-center text-[13.5px] leading-6 text-soft">در برنامه VPN گوشی دیگر، گزینه اسکن کیوآر را بزنید و دوربین را روبه‌روی این تصویر بگیرید.</p>
                <button type="button" class="big big-plain" @click="copy(configs.subscription_url, 'لینک اشتراک کپی شد')"><Icon name="copy" size="19" /> کپی لینک اشتراک</button>
            </template>
        </Sheet>
        <Sheet v-model="sheets.configs.value" title="کانفیگ‌ها">
            <div v-if="!configs" class="space-y-2"><div v-for="i in 3" :key="i" class="skeleton h-16" /></div>
            <template v-else>
                <p v-if="!configs.configs.length" class="py-6 text-center text-[14px] text-soft">این سرویس کانفیگ جدا ندارد؛ از لینک اشتراک استفاده کنید.</p>
                <div v-else class="space-y-2">
                    <button v-for="(c, i) in configs.configs" :key="i" type="button" class="flex w-full items-center gap-3 rounded-2xl bg-raised px-4 py-3 text-start active:opacity-70" @click="copy(c.config, 'کانفیگ کپی شد')">
                        <span class="min-w-0 flex-1"><span class="block truncate text-[14.5px] font-semibold" dir="auto">{{ c.name || `کانفیگ ${fa(i + 1)}` }}</span><span class="ltr block text-[12px] uppercase text-faint">{{ c.type }}</span></span><Icon name="copy" size="19" class="text-primary" />
                    </button>
                    <button v-if="configs.configs.length > 1" type="button" class="big big-plain" @click="copy(configs.configs.map((c) => c.config).join('\n'), 'همه کانفیگ‌ها کپی شد')">کپی همه</button>
                </div>
            </template>
        </Sheet>
        <Sheet v-model="sheets.rename.value" title="نام سرویس">
            <form class="space-y-3" @submit.prevent="rename"><input v-model="name" type="text" maxlength="40" class="input h-13 text-[16px]" placeholder="مثلاً گوشی مامان" aria-label="نام سرویس"><button type="submit" class="big big-primary" :disabled="busy || !name.trim()">ذخیره</button></form>
        </Sheet>
        <Sheet v-model="sheets.transfer.value" title="انتقال سرویس">
            <form class="space-y-3" @submit.prevent="transfer"><p class="text-[13.5px] leading-6 text-soft">آیدی عددی یا نام کاربری گیرنده را بنویسید. او باید قبلاً همین ربات را شروع کرده باشد.</p><input v-model="receiver" type="text" class="input ltr h-13 text-[16px]" placeholder="@username" aria-label="گیرنده" autocomplete="off"><button type="submit" class="big big-primary" :disabled="busy || !receiver.trim()">ادامه</button></form>
        </Sheet>
        <Sheet v-model="sheets.units.value" :title="kind === 'volume' ? 'حجم اضافه' : 'روز اضافه'">
            <div class="flex items-center justify-between rounded-2xl bg-raised p-2">
                <button type="button" class="grid size-12 place-items-center rounded-xl bg-surface" aria-label="بیشتر" @click="units += kind === 'volume' ? 5 : 10"><Icon name="plus" size="18" /></button>
                <span class="text-center"><b class="block text-[24px] leading-8">{{ fa(units) }}</b><span class="text-[12.5px] text-faint">{{ kind === 'volume' ? 'گیگابایت' : 'روز' }}</span></span>
                <button type="button" class="grid size-12 place-items-center rounded-xl bg-surface disabled:opacity-40" aria-label="کمتر" :disabled="units <= (kind === 'volume' ? 5 : 10)" @click="units -= kind === 'volume' ? 5 : 10"><Icon name="minus" size="18" /></button>
            </div>
            <div class="mt-3 grid grid-cols-4 gap-2"><button v-for="n in kind === 'volume' ? [10, 20, 50, 100] : [10, 30, 60, 90]" :key="n" type="button" class="chip justify-center" :class="units === n ? 'on' : ''" @click="units = n">{{ fa(n) }}</button></div>
            <button type="button" class="big big-primary mt-4" :disabled="busy" @click="order({ type: kind, units })">ادامه · {{ money(price) }}</button>
        </Sheet>
        <Sheet v-model="sheets.location.value" title="لوکیشن تازه">
            <div v-if="!places" class="space-y-2"><div v-for="i in 3" :key="i" class="skeleton h-14" /></div>
            <template v-else>
                <p class="mb-3 text-[13.5px] leading-6 text-soft">{{ places.price ? `هزینه جابه‌جایی ${money(places.price)} است.` : 'جابه‌جایی رایگان است.' }} حجم و زمان باقی‌مانده حفظ می‌شود ولی لینک عوض می‌شود.</p>
                <p v-if="!places.locations.length" class="py-6 text-center text-[14px] text-soft">فعلاً لوکیشن دیگری برای این پلن نیست.</p>
                <div v-else class="card divide-y divide-line overflow-hidden"><Row v-for="p in places.locations" :key="p.server_id" :title="place(p)" @click="order({ type: 'location', server_id: p.server_id })" /></div>
            </template>
        </Sheet>
        <Sheet v-model="sheets.protocol.value" title="پروتکل تازه">
            <div v-if="!protocols" class="space-y-2"><div v-for="i in 3" :key="i" class="skeleton h-14" /></div>
            <template v-else>
                <p class="mb-3 text-[13.5px] leading-6 text-soft">حجم، زمان و لینک اشتراک همان می‌ماند. بعد از تغییر، در برنامه گزینه به‌روزرسانی لینک را بزنید.</p>
                <div class="card divide-y divide-line overflow-hidden"><Row v-for="p in protocols" :key="p.id" :title="p.name" :note="(p.protocol ?? '').toUpperCase()" @click="switchTo(p)" /></div>
            </template>
        </Sheet>
        <Sheet v-model="sheets.app.value" title="حساب نرم‌افزار">
            <div v-if="!account" class="space-y-2"><div v-for="i in 2" :key="i" class="skeleton h-16" /></div>
            <div v-else class="space-y-2.5">
                <p class="text-[13.5px] leading-6 text-soft">با این نام کاربری و رمز وارد نرم‌افزار اختصاصی شوید؛ با عوض شدن سرور هم تغییر نمی‌کنند.</p>
                <CopyBox label="نام کاربری" :value="account.username" />
                <div v-if="account.password" class="relative"><CopyBox label="رمز" :value="account.password" :show="reveal ? account.password : '••••••••'" /><button type="button" class="absolute inset-y-0 end-12 px-2 text-soft" :aria-label="reveal ? 'پنهان کردن رمز' : 'نمایش رمز'" @click="reveal = !reveal"><Icon :name="reveal ? 'eye-slash' : 'eye'" size="19" /></button></div>
                <p v-else class="rounded-2xl bg-raised px-4 py-3 text-[13px] text-soft">رمز فعلی قابل نمایش نیست؛ اگر فراموش کرده‌اید رمز تازه بسازید.</p>
                <p class="px-1 text-[12.5px] text-faint">{{ fa(account.devices) }} دستگاه واردشده از {{ fa(account.max_devices) }}</p>
                <div class="grid grid-cols-2 gap-2.5">
                    <button type="button" class="big big-plain" :disabled="busy" @click="manage('regenerate', { title: 'رمز تازه بسازم؟', text: 'همه دستگاه‌ها از برنامه خارج می‌شوند.', yes: 'رمز تازه' }, 'رمز تازه ساخته شد')">رمز تازه</button>
                    <button type="button" class="big big-plain" :disabled="busy" @click="manage('logout', null, 'همه دستگاه‌ها خارج شدند')">خروج همه</button>
                </div>
                <button type="button" class="w-full py-2 text-[13.5px] font-medium" :class="account.active ? 'text-rose-500' : 'text-primary'" :disabled="busy" @click="manage(account.active ? 'disable' : 'enable', null, account.active ? 'ورود به برنامه بسته شد' : 'ورود به برنامه باز شد')">{{ account.active ? 'بستن ورود به برنامه' : 'باز کردن ورود به برنامه' }}</button>
            </div>
        </Sheet>
    </div>
</template>
