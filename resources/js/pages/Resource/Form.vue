<script setup>
import { Link, router, usePage } from '@inertiajs/vue3'
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import Fields from '../../components/Fields.vue'
import Head from '../../components/Head.vue'
import Icon from '../../components/Icon.vue'
import { fa } from '../../lib/format'
import { useResource } from '../../lib/resource'
import { ask, toast } from '../../lib/ui'

const props = defineProps({ schema: { type: Object, required: true }, fields: { type: Array, required: true }, values: { type: Object, required: true }, record: { type: Object, default: null } })
const page = usePage()
const r = useResource(props.schema)
const values = ref(structuredClone(JSON.parse(JSON.stringify(props.values))))
const original = JSON.stringify(props.values)
const errors = computed(() => page.props.errors ?? {})
const busy = ref(false)
const dirty = computed(() => JSON.stringify(values.value) !== original)
const editable = computed(() => props.schema.can.edit || !props.record)
const FIRST = 'اصلی'
const tabs = computed(() => [...new Set(props.fields.map((f) => f.tab ?? FIRST))])
const tab = ref(tabs.value[0])
const inTab = computed(() => props.fields.filter((f) => (f.tab ?? FIRST) === tab.value))
const badTabs = computed(() => new Set(props.fields.filter((f) => Object.keys(errors.value).some((e) => e === f.name || e.startsWith(`${f.name}.`))).map((f) => f.tab ?? FIRST)))
const wizard = computed(() => !props.record && tabs.value.length > 1)
const step = computed(() => tabs.value.indexOf(tab.value))

// پیش‌نویس فرم تازه در مرورگر می‌ماند؛ رمز و کلید در آن ذخیره نمی‌شود
const draftKey = `draft:${props.schema.key}`
const draft = ref(null)
let timer
watch(values, () => {
    if (props.record) return
    clearTimeout(timer)
    timer = setTimeout(() => dirty.value && localStorage.setItem(draftKey, JSON.stringify(Object.fromEntries(Object.entries(values.value).filter(([k]) => props.fields.find((f) => f.name === k)?.type !== 'secret')))), 600)
}, { deep: true })
onMounted(() => { if (!props.record) { try { draft.value = JSON.parse(localStorage.getItem(draftKey)) } catch { localStorage.removeItem(draftKey) } } })
const useDraft = () => { values.value = { ...values.value, ...draft.value }; draft.value = null }
const dropDraft = () => { draft.value = null; localStorage.removeItem(draftKey) }

function submit(extra = {}) {
    busy.value = true
    const options = {
        preserveScroll: true, preserveState: (p) => Object.keys(p.props.errors ?? {}).length > 0 || !!extra.stay,
        onSuccess: () => { leaving = true; clearTimeout(timer); localStorage.removeItem(draftKey) },
        onError: () => { const first = tabs.value.find((t) => badTabs.value.has(t)); if (first) tab.value = first; toast(Object.values(page.props.errors)[0], 'error') }, onFinish: () => (busy.value = false),
    }
    props.record ? router.put(`${r.base}/${props.record.id}`, { values: values.value, ...extra }, options) : router.post(r.base, { values: values.value, ...extra }, options)
}
let leaving = false
const warn = (e) => { if (dirty.value && !leaving && editable.value) { e.preventDefault(); e.returnValue = '' } }
const save = (e) => { if ((e.ctrlKey || e.metaKey) && e.code === 'KeyS') { e.preventDefault(); editable.value && submit() } }
let stop
onMounted(() => {
    addEventListener('beforeunload', warn)
    document.addEventListener('keydown', save)
    stop = router.on('before', (event) => {
        if (event.detail.visit.method !== 'get' || event.detail.visit.prefetch || !dirty.value || leaving || !props.record || !editable.value || event.detail.visit.only?.length) return
        ask({ title: 'تغییرها ذخیره نشده‌اند', text: 'اگر خارج شوید، تغییرهای این صفحه از بین می‌رود.', yes: 'خارج شو', no: 'می‌مانم', danger: true }).then((yes) => { if (yes) { leaving = true; router.visit(event.detail.visit.url) } })
        event.preventDefault()
    })
})
onBeforeUnmount(() => { removeEventListener('beforeunload', warn); document.removeEventListener('keydown', save); stop?.() })
</script>

<template>
    <Head :title="record ? record.title : `${schema.label} تازه`" :text="record ? `${schema.label} شماره ${fa(record.id)}` : schema.help" :icon="schema.icon" :color="schema.color">
        <button v-if="record && schema.can.history" type="button" class="btn btn-ghost" @click="r.history(record)"><Icon name="clock-counter-clockwise" size="18" />تاریخچه</button>
        <Link :href="record?.url ?? r.base" class="btn btn-plain"><Icon name="arrow-right" size="18" />بازگشت</Link>
    </Head>
    <div v-if="draft" class="card mb-4 flex flex-wrap items-center gap-3 !border-amber-500/40 px-4 py-3"><Icon name="note-pencil" class="text-amber-500" /><span class="grow">یک پیش‌نویس ذخیره‌نشده از دفعه قبل دارید.</span><button type="button" class="btn btn-tint c-amber btn-sm" @click="useDraft">ادامه پیش‌نویس</button><button type="button" class="btn btn-ghost btn-sm" @click="dropDraft">دور بینداز</button></div>

    <form class="card" @submit.prevent="wizard && step < tabs.length - 1 && !dirty ? null : submit()">
        <div v-if="tabs.length > 1" class="flex gap-1 overflow-x-auto border-b p-2" role="tablist">
            <button v-for="(t, i) in tabs" :key="t" type="button" role="tab" :aria-selected="tab === t" class="btn btn-sm !h-9" :class="tab === t ? 'btn-tint' : 'btn-ghost'" @click="tab = t"><span v-if="wizard" class="grid size-5 place-items-center rounded-full bg-current/15 text-[11px]">{{ fa(i + 1) }}</span>{{ t }}<span v-if="badTabs.has(t)" class="size-2 rounded-full bg-rose-500" /></button>
        </div>
        <div class="p-5 md:p-6"><Fields v-model="values" :fields="inTab" :errors="errors" :disabled="!editable" /></div>
        <footer v-if="editable" class="sticky bottom-[58px] z-10 flex flex-wrap items-center gap-2 rounded-b-[18px] border-t bg-surface px-5 py-3.5 md:bottom-0">
            <button class="btn btn-primary" :disabled="busy || (record && !dirty)"><Icon name="check" size="18" />{{ busy ? 'در حال ذخیره…' : record ? 'ذخیره تغییرها' : `ساخت ${schema.label}` }}</button>
            <button v-if="!record" type="button" class="btn btn-plain" :disabled="busy" @click="submit({ again: true })">ساخت و یکی دیگر</button>
            <template v-if="wizard"><button type="button" class="btn btn-ghost ms-auto" :disabled="step === 0" @click="tab = tabs[step - 1]"><Icon name="caret-right" size="16" />قبلی</button><button type="button" class="btn btn-ghost" :disabled="step === tabs.length - 1" @click="tab = tabs[step + 1]">بعدی<Icon name="caret-left" size="16" /></button></template>
            <span v-else-if="dirty" class="ms-auto text-[12.5px] text-amber-600">تغییر ذخیره‌نشده دارید</span>
        </footer>
    </form>
</template>
