<script setup>
import { Link, router, usePage } from '@inertiajs/vue3'
import { computed, reactive, ref, watch } from 'vue'
import DataTable from '../../components/DataTable.vue'
import Dropdown from '../../components/Dropdown.vue'
import Empty from '../../components/Empty.vue'
import SelectField from '../../components/fields/SelectField.vue'
import Head from '../../components/Head.vue'
import Icon from '../../components/Icon.vue'
import { fa, num } from '../../lib/format'
import { dialogs, useResource } from '../../lib/resource'
import { ask } from '../../lib/ui'

const props = defineProps({ schema: { type: Object, required: true }, rows: { type: Array, required: true }, meta: { type: Object, required: true }, params: { type: Object, required: true }, trash: { type: Number, default: 0 } })
const r = useResource(props.schema)
const base = usePage().props.app.base
const state = reactive({ search: props.params.search, filters: Array.isArray(props.params.filters) ? {} : { ...props.params.filters }, sort: props.params.sort, dir: props.params.dir, trashed: props.params.trashed, per: props.meta.per })
const selected = ref([])
const arranging = ref(false)
const loading = ref(false)
const filtersOpen = ref(Object.keys(state.filters).length > 0)
const filters = computed(() => [...(props.schema.can.toggle || props.rows.some((x) => 'active' in x) ? [{ name: '_active', label: 'وضعیت', options: [{ value: '1', label: 'روشن' }, { value: '0', label: 'خاموش' }] }] : []), ...props.schema.filters])
const active = computed(() => Object.values(state.filters).filter((v) => v !== null && v !== '').length)
const query = (page = 1) => { const q = { ...(state.search ? { search: state.search } : {}), ...(active.value ? { filters: Object.fromEntries(Object.entries(state.filters).filter(([, v]) => v !== null && v !== '')) } : {}), ...(state.sort ? { sort: state.sort, dir: state.dir } : {}), ...(state.trashed ? { trashed: 1 } : {}), ...(state.per !== 20 ? { per: state.per } : {}), ...(page > 1 ? { page } : {}) }; return q }
function load(page = 1) { router.get(r.base, query(page), { preserveState: true, preserveScroll: page === 1, replace: true, only: ['rows', 'meta', 'params', 'trash', 'schema'], onStart: () => (loading.value = true), onFinish: () => { loading.value = false; selected.value = [] } }) }
let timer
watch(() => state.search, () => { clearTimeout(timer); timer = setTimeout(load, 350) })
watch(() => [JSON.stringify(state.filters), state.trashed, state.per], () => load())
function sort(name) { state.dir = state.sort === name && state.dir === 'desc' ? 'asc' : 'desc'; state.sort = name; load() }
const chosen = computed(() => props.rows.filter((x) => selected.value.includes(x.id)))
async function bulk(action, options) { if (await ask(options)) router.post(`${r.base}/bulk`, { action, ids: selected.value }, { preserveScroll: true, onSuccess: () => (selected.value = []) }) }
const exportUrl = (format) => `${r.base}/export?${new URLSearchParams([['format', format], ...(state.search ? [['search', state.search]] : []), ...Object.entries(state.filters).filter(([, v]) => v).map(([k, v]) => [`filters[${k}]`, v])])}`
const createUrl = computed(() => (props.schema.key === 'servers' ? `${base}/servers/connect` : props.schema.can.create ? `${r.base}/create` : null))
const searching = computed(() => !!(props.params.search || active.value))
</script>

<template>
    <Head :title="schema.plural" :text="schema.help" :icon="schema.icon" :color="schema.color">
        <a v-for="l in schema.links" :key="l.url" :href="l.url" target="_blank" rel="noopener" class="btn btn-ghost"><Icon :name="l.icon" size="18" />{{ l.label }}</a>
        <button v-if="trash || state.trashed" type="button" class="btn" :class="state.trashed ? 'btn-tint c-rose' : 'btn-ghost'" @click="state.trashed = !state.trashed"><Icon name="trash" size="18" />{{ state.trashed ? 'خروج از سطل زباله' : `سطل زباله (${fa(trash)})` }}</button>
        <Dropdown v-if="!state.trashed"><template #trigger="{ toggle }"><button type="button" class="btn btn-plain" @click="toggle"><Icon name="dots-three" size="20" />بیشتر</button></template>
            <button v-if="schema.can.sort" type="button" class="menu-item" @click="arranging = !arranging"><Icon name="arrows-down-up" size="18" />{{ arranging ? 'پایان چیدمان' : 'تغییر ترتیب' }}</button>
            <a class="menu-item" :href="exportUrl('xlsx')"><Icon name="file-xls" size="18" />خروجی اکسل</a><a class="menu-item" :href="exportUrl('json')"><Icon name="file-text" size="18" />خروجی JSON</a>
            <button v-if="schema.can.import" type="button" class="menu-item" @click="dialogs.importing = { base: r.base, schema }"><Icon name="file-arrow-up" size="18" />ورود از فایل</button></Dropdown>
        <Link v-if="createUrl && !state.trashed" :href="createUrl" class="btn btn-primary"><Icon name="plus" size="18" />{{ schema.label }} تازه</Link>
    </Head>

    <section class="card overflow-hidden">
        <div class="flex flex-wrap items-center gap-2 border-b p-3">
            <div class="input flex min-w-44 grow items-center gap-2 !py-0 md:max-w-sm"><Icon name="magnifying-glass" size="18" class="text-faint" /><input v-model="state.search" type="search" class="h-10 w-full bg-transparent outline-none" :placeholder="`جستجو در ${schema.plural}`" aria-label="جستجو"><span v-if="loading" class="size-4 animate-spin rounded-full border-2 border-t-primary" /></div>
            <button v-if="filters.length" type="button" class="btn btn-plain" :class="{ '!border-primary !text-primary': active }" @click="filtersOpen = !filtersOpen"><Icon name="funnel" size="18" />فیلتر<span v-if="active" class="badge c-primary !px-1.5">{{ fa(active) }}</span></button>
            <button v-if="arranging" type="button" class="btn btn-tint c-emerald" @click="arranging = false"><Icon name="check" size="18" />پایان چیدمان</button>
            <span class="ms-auto text-[13px] text-soft">{{ num(meta.total) }} {{ schema.label }}</span>
        </div>
        <div v-if="filtersOpen && filters.length" class="grid gap-2 border-b bg-raised/50 p-3 sm:grid-cols-2 lg:grid-cols-4"><SelectField v-for="f in filters" :key="f.name" :model-value="state.filters[f.name] ?? null" :options="f.options" :placeholder="f.label" clearable @update:model-value="state.filters[f.name] = $event" /></div>

        <div v-if="selected.length" class="flex flex-wrap items-center gap-1.5 border-b bg-primary-soft px-4 py-2.5">
            <b class="me-2">{{ num(selected.length) }} انتخاب‌شده</b>
            <template v-if="state.trashed"><button type="button" class="btn btn-plain btn-sm" @click="bulk('restore', { title: 'بازگرداندن همه؟', yes: 'بازگردان' })">بازگردانی</button></template>
            <template v-else>
                <template v-if="schema.can.toggle"><button type="button" class="btn btn-plain btn-sm" @click="bulk('enable', { title: `روشن کردن ${num(selected.length)} مورد؟`, yes: 'روشن کن' })">روشن</button><button type="button" class="btn btn-plain btn-sm" @click="bulk('disable', { title: `خاموش کردن ${num(selected.length)} مورد؟`, text: 'همان لحظه در ربات اعمال می‌شود.', yes: 'خاموش کن' })">خاموش</button></template>
                <button v-for="a in schema.actions.filter((x) => x.bulk)" :key="a.key" type="button" class="btn btn-plain btn-sm" @click="r.run(a, chosen)"><Icon :name="a.icon" size="16" />{{ a.label }}</button>
                <button v-if="schema.can.delete" type="button" class="btn btn-tint c-rose btn-sm" @click="bulk('trash', { title: `حذف ${num(selected.length)} مورد؟`, yes: 'حذف کن', danger: true })"><Icon name="trash" size="16" />حذف</button>
            </template>
            <button type="button" class="btn btn-ghost btn-sm ms-auto" @click="selected = []">لغو انتخاب</button>
        </div>

        <DataTable v-if="rows.length" v-model:selected="selected" :schema="schema" :rows="rows" :sort="state.sort" :dir="state.dir" :trashed="state.trashed" :arranging="arranging" :class="{ 'opacity-60': loading }" @sort="sort" @order="router.post(`${r.base}/reorder`, { ids: $event }, { preserveScroll: true, preserveState: true })" />
        <Empty v-else-if="searching" icon="magnifying-glass" title="چیزی با این جستجو پیدا نشد" text="عبارت کوتاه‌تری بنویسید یا فیلترها را بردارید."><button type="button" class="btn btn-plain" @click="state.search = ''; state.filters = {}">پاک کردن جستجو</button></Empty>
        <Empty v-else :icon="state.trashed ? 'trash' : schema.icon" :color="schema.color" :title="state.trashed ? 'سطل زباله خالی است' : `هنوز ${schema.label} ثبت نشده است`" :text="state.trashed ? '' : schema.help"><Link v-if="createUrl && !state.trashed" :href="createUrl" class="btn btn-primary"><Icon name="plus" size="18" />{{ schema.label }} تازه</Link></Empty>

        <footer v-if="meta.pages > 1 || meta.total > 20" class="flex flex-wrap items-center justify-between gap-3 border-t px-4 py-3 text-[13px] text-soft">
            <span>{{ num(meta.from) }} تا {{ num(meta.to) }} از {{ num(meta.total) }}</span>
            <div class="flex items-center gap-1"><button type="button" class="btn btn-plain btn-sm" :disabled="meta.page <= 1" @click="load(meta.page - 1)"><Icon name="caret-right" size="16" />قبلی</button><span class="px-3">صفحه {{ num(meta.page) }} از {{ num(meta.pages) }}</span><button type="button" class="btn btn-plain btn-sm" :disabled="meta.page >= meta.pages" @click="load(meta.page + 1)">بعدی<Icon name="caret-left" size="16" /></button></div>
            <label class="flex items-center gap-2">در هر صفحه<select v-model.number="state.per" class="rounded-lg border bg-surface px-2 py-1"><option v-for="n in [20, 50, 100, 200]" :key="n" :value="n">{{ fa(n) }}</option></select></label>
        </footer>
    </section>
</template>
