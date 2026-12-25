<script setup>
import { router, usePage } from '@inertiajs/vue3'
import { computed, ref } from 'vue'
import Empty from '../../components/Empty.vue'
import HtmlField from '../../components/fields/HtmlField.vue'
import SelectField from '../../components/fields/SelectField.vue'
import Head from '../../components/Head.vue'
import Icon from '../../components/Icon.vue'
import { fa } from '../../lib/format'

const props = defineProps({ rows: { type: Array, required: true }, groups: { type: Object, required: true }, bots: { type: [Object, Array], default: () => ({}) }, bot: { type: Number, default: null }, limited: Boolean, can_edit: Boolean })
const page = usePage()
const base = page.props.app.base
const group = ref(Object.keys(props.groups)[0])
const search = ref('')
const changed = ref(false)
const editing = ref(null)
const value = ref('')
const busy = ref(false)
const plain = (t) => t.replace(/<[^>]+>/g, '')
const shown = computed(() => props.rows.filter((r) => (search.value ? plain(r.value).includes(search.value) || r.key.includes(search.value) : r.group === group.value) && (!changed.value || r.changed)))
const count = (g) => props.rows.filter((r) => r.group === g && r.changed).length
const open = (row) => { page.props.errors = {}; editing.value = editing.value === row.key ? null : row.key; value.value = row.value }
const save = (row, text) => router.post(`${base}/texts`, { key: row.key, value: text, bot: props.bot }, { preserveScroll: true, preserveState: true, onStart: () => (busy.value = true), onFinish: () => (busy.value = false), onSuccess: () => (editing.value = null) })
</script>

<template>
    <Head title="متن‌های ربات" text="هر پیام و دکمه ربات را بدون کدنویسی تغییر دهید. متغیرهای داخل {} خودکار پر می‌شوند." icon="text-aa" color="sky"><SelectField v-if="Object.keys(bots).length > 1 || limited" class="w-48" :model-value="bot" :options="Object.entries(bots).map(([v, l]) => ({ value: Number(v), label: l }))" placeholder="همه ربات‌ها" :clearable="!limited" @update:model-value="router.get(`${base}/texts`, $event ? { bot: $event } : {})" /></Head>
    <div class="grid items-start gap-4 lg:grid-cols-[230px_1fr]">
        <nav class="card flex gap-1 overflow-x-auto p-2 lg:sticky lg:top-20 lg:block" aria-label="گروه متن‌ها"><button v-for="(label, key) in groups" :key="key" type="button" class="menu-item !w-auto whitespace-nowrap lg:!w-full" :class="{ on: group === key && !search }" @click="group = key; search = ''"><span class="grow">{{ label }}</span><span v-if="count(key)" class="badge c-sky !px-1.5">{{ fa(count(key)) }}</span></button></nav>
        <section class="card overflow-hidden">
            <div class="flex flex-wrap items-center gap-3 border-b p-3"><div class="input flex grow items-center gap-2 !py-0 sm:max-w-sm"><Icon name="magnifying-glass" size="18" class="text-faint" /><input v-model="search" type="search" class="h-10 w-full bg-transparent outline-none" placeholder="جستجو در همه متن‌ها"></div><label class="flex items-center gap-2 text-[13px] text-soft"><input v-model="changed" type="checkbox" class="size-4 accent-(--primary)">فقط تغییرداده‌شده‌ها</label></div>
            <ul class="divide-y"><li v-for="row in shown" :key="row.key">
                <button type="button" class="flex w-full items-start gap-3 px-4 py-3 text-start hover:bg-raised" @click="open(row)"><div class="min-w-0 grow"><p class="line-clamp-2 whitespace-pre-line">{{ plain(row.value) }}</p><p class="code mt-0.5 text-faint">{{ row.key }}</p></div><span v-if="row.changed" class="badge c-sky">تغییر کرده</span><Icon :name="editing === row.key ? 'caret-up' : 'pencil-simple'" size="18" class="mt-1 text-faint" /></button>
                <div v-if="editing === row.key" class="space-y-3 bg-raised/50 px-4 pt-1 pb-4"><HtmlField v-model="value" :vars="row.vars" :rows="row.long ? 8 : 2" :disabled="!can_edit" :bad="!!page.props.errors.value" /><p v-if="page.props.errors.value" class="text-[12.5px] text-rose-600" role="alert">{{ page.props.errors.value }}</p><div v-if="can_edit" class="flex flex-wrap gap-2"><button type="button" class="btn btn-primary btn-sm" :disabled="busy || value === row.value" @click="save(row, value)">ذخیره</button><button type="button" class="btn btn-plain btn-sm" @click="editing = null">انصراف</button><button v-if="row.changed" type="button" class="btn btn-ghost btn-sm ms-auto" :disabled="busy" @click="save(row, '')"><Icon name="arrow-counter-clockwise" size="16" />برگشت به متن اولیه</button></div></div>
            </li></ul>
            <Empty v-if="!shown.length" icon="text-aa" color="sky" title="متنی پیدا نشد" />
        </section>
    </div>
</template>
