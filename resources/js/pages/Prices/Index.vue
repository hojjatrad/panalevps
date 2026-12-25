<script setup>
import { router, usePage } from '@inertiajs/vue3'
import { computed, ref, watch } from 'vue'
import Empty from '../../components/Empty.vue'
import NumberField from '../../components/fields/NumberField.vue'
import SelectField from '../../components/fields/SelectField.vue'
import Head from '../../components/Head.vue'
import Icon from '../../components/Icon.vue'
import Toggle from '../../components/Toggle.vue'
import { fa, num } from '../../lib/format'

const props = defineProps({ bots: { type: [Object, Array], default: () => ({}) }, bot: { type: Number, default: null }, rows: { type: Array, required: true }, wholesale: Boolean, can_edit: Boolean })
const base = usePage().props.app.base
const rows = ref([])
watch(() => props.rows, (r) => (rows.value = r.map((x) => ({ ...x }))), { immediate: true })
const changed = computed(() => rows.value.filter((r, i) => String(r.price ?? '') !== String(props.rows[i]?.price ?? '') || r.hidden !== props.rows[i]?.hidden))
const profit = (r) => (Number(r.price ?? r.base) || 0) - (r.wholesale ?? 0)
const percent = ref(null)
const apply = () => rows.value.forEach((r) => { if (r.type !== 'custom' && !r.hidden) { const from = props.wholesale ? r.wholesale : r.base; r.price = Math.round((from * (1 + Number(percent.value) / 100)) / 1000) * 1000 } })
const save = () => router.post(`${base}/prices`, { bot: props.bot, rows: changed.value.map((r) => ({ id: r.id, price: r.price === null || r.price === '' ? null : Number(r.price), hidden: r.hidden })) }, { preserveScroll: true })
</script>

<template>
    <Head title="قیمت هر ربات" :text="wholesale ? 'قیمت فروش خودتان را بگذارید. قیمت عمده با هر فروش از کیف پول شما کم می‌شود و بقیه سود شماست.' : 'برای هر ربات می‌توانید قیمت جدا بگذارید یا محصولی را پنهان کنید.'" icon="percent" color="orange"><SelectField v-if="Object.keys(bots).length > 1" class="w-48" :model-value="bot" :options="Object.entries(bots).map(([v, l]) => ({ value: Number(v), label: l }))" @update:model-value="router.get(`${base}/prices`, { bot: $event })" /></Head>
    <section class="card overflow-hidden">
        <Empty v-if="!bot" icon="robot" color="sky" title="اول یک ربات اضافه کنید" /><Empty v-else-if="!rows.length" icon="package" color="orange" title="هنوز محصولی برای فروش نیست" />
        <template v-else>
            <div v-if="can_edit" class="flex flex-wrap items-center gap-2 border-b p-3"><span class="text-[13px] text-soft">همه قیمت‌ها =</span><b>{{ wholesale ? 'عمده' : 'پایه' }} +</b><div class="w-28"><NumberField v-model="percent" :field="{ type: 'decimal', suffix: '٪' }" /></div><button type="button" class="btn btn-plain btn-sm" :disabled="percent === null" @click="apply">اعمال</button><button type="button" class="btn btn-primary ms-auto" :disabled="!changed.length" @click="save"><Icon name="check" size="18" />ذخیره {{ changed.length ? `(${fa(changed.length)})` : '' }}</button></div>
            <div class="overflow-x-auto"><table class="w-full min-w-[640px]"><thead><tr class="border-b text-[12.5px] text-soft"><th class="px-4 py-3 text-start">محصول</th><th class="px-3 text-start">{{ wholesale ? 'قیمت عمده' : 'قیمت پایه' }}</th><th class="w-52 px-3 text-start">قیمت فروش در این ربات</th><th v-if="wholesale" class="px-3 text-start">سود شما</th><th class="w-24 px-3 text-start">نمایش</th></tr></thead>
                <tbody><tr v-for="r in rows" :key="r.id" class="border-b last:border-0" :class="r.hidden ? 'opacity-50' : ''"><td class="px-4 py-2.5"><b>{{ r.name }}</b><span class="block text-[12.5px] text-soft">{{ r.category }} • {{ r.spec }}</span></td><td class="px-3 whitespace-nowrap">{{ r.type === 'custom' ? '—' : num(wholesale ? r.wholesale : r.base) }}</td><td class="px-3"><span v-if="r.type === 'custom'" class="text-[12.5px] text-faint">قیمت هر گیگ ثابت است</span><NumberField v-else v-model="r.price" :field="{ type: 'money', suffix: 'تومان', placeholder: num(r.base) }" :disabled="!can_edit" /></td><td v-if="wholesale" class="px-3 whitespace-nowrap" :class="profit(r) < 0 ? 'text-rose-600' : 'text-emerald-600'">{{ r.type === 'custom' ? '—' : num(profit(r)) }}</td><td class="px-3"><Toggle :model-value="!r.hidden" :disabled="!can_edit" :label="`نمایش ${r.name}`" @update:model-value="r.hidden = !$event" /></td></tr></tbody></table></div>
        </template>
    </section>
</template>
