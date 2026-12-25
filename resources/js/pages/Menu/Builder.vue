<script setup>
import { router, usePage } from '@inertiajs/vue3'
import Sortable from 'sortablejs'
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import Fields from '../../components/Fields.vue'
import SelectField from '../../components/fields/SelectField.vue'
import Head from '../../components/Head.vue'
import Icon from '../../components/Icon.vue'
import Modal from '../../components/Modal.vue'
import TelegramText from '../../components/TelegramText.vue'
import Toggle from '../../components/Toggle.vue'
import { ask, toast } from '../../lib/ui'

const props = defineProps({ bots: { type: [Object, Array], default: () => ({}) }, bot: { type: Number, default: null }, limited: Boolean, inherited: Boolean, buttons: { type: Array, required: true }, fields: { type: Array, required: true }, defaults: { type: Object, required: true }, actions: { type: Object, required: true }, brand: { type: String, default: '' }, text: { type: String, default: '' }, can_edit: Boolean })
const page = usePage()
const base = page.props.app.base
const parent = ref(null)
const keyboard = ref('inline')
const editing = ref(null)
const values = ref({})
const busy = ref(false)
const board = ref(null)
const locked = computed(() => !props.can_edit || props.inherited)
const crumbs = computed(() => { const list = []; let id = parent.value; while (id) { const b = props.buttons.find((x) => x.id === id); if (!b) break; list.unshift(b); id = b.parent } return list })
const rows = computed(() => { const map = new Map(); props.buttons.filter((b) => (b.parent ?? null) === parent.value && b.keyboard === keyboard.value).forEach((b) => map.set(b.row, [...(map.get(b.row) ?? []), b])); return [...map.entries()].sort((a, b) => a[0] - b[0]).map(([, list]) => list.sort((a, b) => a.sort - b.sort)) })

// چیدمان با کشیدن: هر سطر یک فهرست جداست و یک سطر خالی در پایین برای ساخت سطر تازه وجود دارد
let sorters = []
let version = ref(0)
async function setup() {
    sorters.forEach((s) => s.destroy())
    sorters = []
    await nextTick()
    if (locked.value || !board.value) return
    sorters = [...board.value.querySelectorAll('[data-row]')].map((el) => Sortable.create(el, { group: 'menu', animation: 150, ghostClass: 'opacity-40', delay: 120, delayOnTouchOnly: true, onEnd: arrange }))
}
function arrange() {
    const next = [...board.value.querySelectorAll('[data-row]')].map((el) => [...el.querySelectorAll('[data-id]')].map((c) => Number(c.dataset.id))).filter((r) => r.length)
    if (next.some((r) => r.length > 8)) { toast('تلگرام در هر سطر حداکثر ۸ دکمه نشان می‌دهد.', 'error'); version.value++; return }
    router.post(`${base}/menu/arrange`, { rows: next }, { preserveScroll: true, preserveState: true, onFinish: () => version.value++ })
}
watch(() => [props.buttons, parent.value, keyboard.value, version.value], setup)
onMounted(setup)
onBeforeUnmount(() => sorters.forEach((s) => s.destroy()))

function edit(button) { page.props.errors = {}; editing.value = button; values.value = { ...button.values } }
function create() { editing.value = { id: null }; values.value = { ...props.defaults, keyboard: keyboard.value, parent_id: parent.value, bot_id: props.bot, action: 'text', row: Math.max(-1, ...rows.value.flat().map((b) => b.row)) + 1 } }
const options = { preserveScroll: true, preserveState: true, onStart: () => (busy.value = true), onFinish: () => (busy.value = false), onSuccess: () => (editing.value = null) }
const save = () => (editing.value.id ? router.put(`${base}/r/buttons/${editing.value.id}`, { values: values.value, stay: true }, options) : router.post(`${base}/r/buttons`, { values: values.value, stay: true }, options))
const toggle = (b, active) => router.post(`${base}/r/buttons/${b.id}/toggle`, { active }, { preserveScroll: true, preserveState: true })
async function remove() { if (await ask({ title: `حذف «${editing.value.caption}»؟`, yes: 'حذف کن', danger: true })) router.delete(`${base}/r/buttons/${editing.value.id}`, options) }
const switchBot = (id) => router.get(`${base}/menu`, id ? { bot: id } : {})
async function customize() { if (await ask({ title: 'منوی جدا برای این ربات؟', text: 'یک نسخه از منوی مشترک برای این ربات ساخته می‌شود و از این به بعد جدا ویرایش می‌شود.', yes: 'بساز' })) router.post(`${base}/menu/customize`, { bot: props.bot }) }
async function reset() { if (await ask({ title: 'برگشت به منوی مشترک؟', text: 'منوی اختصاصی این ربات حذف می‌شود.', yes: 'برگرد', danger: true })) router.post(`${base}/menu/reset`, { bot: props.bot }) }
const visibleFields = computed(() => props.fields.filter((f) => !['row', 'sort', ...(props.limited ? ['bot_id'] : [])].includes(f.name)))
const styleOf = (b) => ({ success: 'bg-emerald-500 text-white', danger: 'bg-rose-500 text-white', primary: 'bg-sky-500 text-white' })[b.style] ?? 'bg-[#dbe7f3] text-[#1d5c8c] dark:bg-[#22303f] dark:text-[#8ec1ee]'
</script>

<template>
    <Head title="منوساز" text="دکمه‌ها را بکشید تا جابه‌جا شوند. هر تغییر همان لحظه در ربات اعمال می‌شود." icon="squares-four" color="sky">
        <SelectField v-if="Object.keys(bots).length > 1 || limited" class="w-48" :model-value="bot" :options="Object.entries(bots).map(([v, l]) => ({ value: Number(v), label: l }))" placeholder="منوی مشترک همه" :clearable="!limited" @update:model-value="switchBot" />
        <button v-if="bot && !inherited && can_edit" type="button" class="btn btn-ghost" @click="reset">برگشت به منوی مشترک</button>
        <button v-if="!locked" type="button" class="btn btn-primary" @click="create"><Icon name="plus" size="18" />دکمه تازه</button>
    </Head>
    <div v-if="inherited" class="card mb-4 flex flex-wrap items-center gap-3 !border-sky-500/40 px-4 py-3"><Icon name="info" class="text-sky-500" /><span class="grow">این ربات از منوی مشترک استفاده می‌کند.</span><button v-if="can_edit" type="button" class="btn btn-tint c-sky btn-sm" @click="customize">ساخت منوی جدا</button></div>
    <div class="grid items-start gap-5 lg:grid-cols-[1fr_360px]">
        <section class="card p-5">
            <div class="mb-4 flex flex-wrap items-center gap-2">
                <div class="flex rounded-xl bg-raised p-1"><button v-for="[k, l] in [['inline', 'زیر پیام'], ['reply', 'پایین صفحه']]" :key="k" type="button" class="rounded-lg px-4 py-1.5 text-[13px]" :class="keyboard === k ? 'bg-surface font-bold shadow-sm' : 'text-soft'" @click="keyboard = k; parent = null">{{ l }}</button></div>
                <nav class="flex flex-wrap items-center gap-1 text-[13px]"><button type="button" class="btn btn-ghost btn-sm" @click="parent = null">منوی اصلی</button><template v-for="c in crumbs" :key="c.id"><Icon name="caret-left" size="14" class="text-faint" /><button type="button" class="btn btn-ghost btn-sm" @click="parent = c.id">{{ c.caption }}</button></template></nav>
            </div>
            <div ref="board" :key="`${parent}-${keyboard}-${version}-${buttons.length}`" class="space-y-2">
                <div v-for="(row, i) in rows" :key="i" data-row class="flex min-h-14 gap-2 rounded-2xl border border-dashed p-2">
                    <div v-for="b in row" :key="b.id" :data-id="b.id" class="flex min-w-0 grow basis-0 items-center gap-2 rounded-xl border bg-surface px-3 py-2" :class="[locked ? '' : 'cursor-grab', b.active ? '' : 'opacity-50']">
                        <button type="button" class="min-w-0 grow text-start" @click="locked ? null : edit(b)"><b class="block truncate" :class="b.style ? `text-${{ success: 'emerald', danger: 'rose', primary: 'sky' }[b.style]}-600` : ''">{{ b.caption }}</b><small class="block truncate text-faint">{{ actions[b.action] }}<template v-if="b.conditions"> • شرطی</template></small></button>
                        <button v-if="b.action === 'submenu'" type="button" class="btn btn-ghost btn-icon !size-8" aria-label="باز کردن زیرمنو" @click="parent = b.id"><Icon name="folder-open" size="18" /></button>
                        <Toggle v-if="!locked" :model-value="b.active" :label="b.caption" @update:model-value="toggle(b, $event)" />
                    </div>
                </div>
                <div v-if="!locked" data-row class="grid min-h-14 place-items-center rounded-2xl border border-dashed text-[13px] text-faint">برای سطر تازه، دکمه را اینجا رها کنید</div>
                <p v-if="!rows.length && locked" class="py-8 text-center text-soft">دکمه‌ای در این منو نیست.</p>
            </div>
        </section>

        <aside class="mx-auto w-full max-w-[360px] lg:sticky lg:top-20">
            <p class="mb-2 text-center text-[13px] text-soft">پیش‌نمایش زنده تلگرام</p>
            <div class="overflow-hidden rounded-[34px] border-[9px] border-[#1c1d24] bg-[#cfdceb] shadow-xl dark:bg-[#0e1621]">
                <div class="flex items-center gap-3 bg-surface px-4 py-3"><span class="grid size-9 place-items-center rounded-full bg-primary font-bold text-white">{{ (brand || 'ر').slice(0, 1) }}</span><div class="leading-tight"><b class="block text-[14px]">{{ brand || 'ربات شما' }}</b><small class="text-faint">ربات</small></div></div>
                <div class="flex min-h-[420px] flex-col justify-end gap-1 p-3">
                    <TelegramText :html="parent ? (crumbs.at(-1)?.values['payload.text'] || `<b>${crumbs.at(-1)?.caption}</b>`) : text" />
                    <template v-if="keyboard === 'inline'"><div v-for="(row, i) in rows" :key="i" class="flex gap-1"><button v-for="b in row.filter((x) => x.active)" :key="b.id" type="button" class="min-w-0 grow basis-0 truncate rounded-lg px-2 py-2 text-[13px] font-semibold" :class="styleOf(b)" @click="b.action === 'submenu' ? (parent = b.id) : null">{{ b.caption }}</button></div><button v-if="parent" type="button" class="rounded-lg px-2 py-2 text-[13px] font-semibold" :class="styleOf({})" @click="parent = crumbs.at(-1)?.parent ?? null">⬅️ بازگشت</button></template>
                </div>
                <div v-if="keyboard === 'reply'" class="space-y-1 bg-surface p-2"><div v-for="(row, i) in rows" :key="i" class="flex gap-1"><span v-for="b in row.filter((x) => x.active)" :key="b.id" class="min-w-0 grow basis-0 truncate rounded-lg px-2 py-2.5 text-center text-[13px] font-semibold" :class="b.style ? styleOf(b) : 'bg-raised'">{{ b.caption }}</span></div></div>
            </div>
        </aside>
    </div>
    <Modal :open="!!editing" :title="editing?.id ? `ویرایش «${editing.caption}»` : 'دکمه تازه'" icon="cursor-click" color="sky" wide @close="editing = null">
        <form id="button-form" @submit.prevent="save"><Fields v-if="editing" v-model="values" :fields="visibleFields" :errors="page.props.errors" /></form>
        <template #footer><button v-if="editing?.id && !editing.system" type="button" class="btn btn-ghost me-auto !text-rose-600" @click="remove"><Icon name="trash" size="18" />حذف</button><span v-else-if="editing?.system" class="me-auto text-[12.5px] text-faint">دکمه پیش‌فرض حذف نمی‌شود، ولی خاموش می‌شود.</span><button type="button" class="btn btn-plain" @click="editing = null">انصراف</button><button form="button-form" class="btn btn-primary" :disabled="busy">ذخیره</button></template>
    </Modal>
</template>
