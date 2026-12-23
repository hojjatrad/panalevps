<script setup>
import { Link, router, usePage } from '@inertiajs/vue3'
import { computed, ref } from 'vue'
import SelectField from '../../components/fields/SelectField.vue'
import Head from '../../components/Head.vue'
import Icon from '../../components/Icon.vue'
import Modal from '../../components/Modal.vue'
import Toggle from '../../components/Toggle.vue'
import { api } from '../../lib/api'
import { fa, num } from '../../lib/format'
import { useResource } from '../../lib/resource'
import { toast } from '../../lib/ui'

const props = defineProps({ schema: { type: Object, required: true }, row: { type: Object, required: true }, server: { type: Object, required: true }, counts: { type: Object, required: true }, products: { type: Array, required: true }, can_import: Boolean, all_products: { type: [Object, Array], default: () => ({}) } })
const r = useResource(props.schema)
const base = usePage().props.app.base
const actions = computed(() => props.schema.actions.filter((a) => props.row.actions.includes(a.key)))
const state = computed(() => ({ up: ['وصل', 'emerald'], down: ['قطع', 'rose'] })[props.server.status] ?? ['نامشخص', 'slate'])

const list = ref(null)
const picked = ref([])
const owner = ref(null)
const product = ref(null)
const busy = ref(false)
async function find() { list.value = 'loading'; picked.value = []; try { list.value = await api(`${base}/servers/${props.server.id}/unclaimed`) } catch (e) { list.value = null; toast(e.message, 'error') } }
const run = () => router.post(`${base}/servers/${props.server.id}/import`, { ids: picked.value, user_id: owner.value, product_id: product.value }, { preserveScroll: true, onStart: () => (busy.value = true), onFinish: () => (busy.value = false), onSuccess: () => (list.value = null) })
</script>

<template>
    <Head :title="server.name" :text="`${server.driver}${server.version ? ` نسخه ${server.version}` : ''} • ${server.location ?? 'بدون لوکیشن'}`" icon="hard-drives" color="teal"><span class="badge !py-1" :class="`c-${state[1]}`"><span class="size-2 rounded-full bg-(--c)" />{{ state[0] }}</span><Link :href="`${base}/r/servers`" class="btn btn-ghost"><Icon name="arrow-right" size="18" />سرورها</Link><button v-if="schema.can.edit" type="button" class="btn btn-plain" @click="r.edit(row)"><Icon name="pencil-simple" size="18" />ویرایش</button></Head>
    <p v-if="server.error" class="mb-4 flex gap-2 rounded-xl bg-rose-500/10 p-3.5 text-rose-700 dark:text-rose-300"><Icon name="warning-circle" /><span><b>آخرین خطا:</b> {{ server.error }}</span></p>
    <div class="mb-4 grid grid-cols-2 gap-3 lg:grid-cols-5"><div v-for="[l, v] in [['سرویس فعال', `${num(counts.live)}${server.capacity ? ` از ${num(server.capacity)}` : ''}`], ['کل سرویس‌ها', num(counts.all)], ['مصرف کل', counts.used], ['پینگ', server.ping ? `${num(server.ping)} ms` : '—'], ['آخرین بررسی', server.checked]]" :key="l" class="card p-4"><p class="text-[12.5px] text-soft">{{ l }}</p><p class="text-lg font-extrabold">{{ v }}</p></div></div>
    <div class="grid items-start gap-4 lg:grid-cols-[1fr_300px]">
        <div class="space-y-4">
            <section class="card p-5"><div class="mb-3 flex items-center justify-between"><h2 class="font-bold">{{ server.label }}ها <span class="text-faint">({{ fa(server.inbounds.length) }})</span></h2><Link :href="`${base}/r/inbounds?server_id=${server.id}`" class="btn btn-ghost btn-sm"><Icon name="gear-six" size="16" />مدیریت</Link></div><p v-if="!server.inbounds.length" class="text-soft">ساختار پنل خوانده نشده است. «تشخیص دوباره پنل» را بزنید.</p><div v-else class="grid gap-2 sm:grid-cols-2"><div v-for="i in server.inbounds" :key="i.id" class="flex items-center gap-3 rounded-xl border px-3.5 py-2.5" :class="i.sells ? '' : 'opacity-60'"><span class="size-2 shrink-0 rounded-full" :class="i.sells ? 'bg-emerald-500' : 'bg-faint'" :title="i.sells ? 'برای فروش باز است' : 'برای فروش بسته است'" /><span class="ltr grow truncate !text-start font-semibold">{{ i.name }}</span><span v-if="i.protocol" class="badge c-sky">{{ i.protocol }}</span><span v-if="i.port" class="code text-faint">{{ i.port }}</span></div></div></section>
            <section class="card p-5"><h2 class="mb-3 font-bold">قابلیت‌ها</h2><div class="flex flex-wrap gap-1.5"><span v-for="(label, key) in server.labels" :key="key" class="badge" :class="server.capabilities[key] ? 'c-emerald' : 'c-slate opacity-60'"><Icon :name="server.capabilities[key] ? 'check' : 'x'" size="13" />{{ label }}</span></div><p class="mt-3 text-[12.5px] text-faint">ربات فقط گزینه‌هایی را به کاربر نشان می‌دهد که این پنل پشتیبانی می‌کند.</p></section>
            <section class="card p-5"><h2 class="mb-3 font-bold">محصولات روی این سرور</h2><p v-if="!products.length" class="text-soft">هنوز محصولی به این سرور وصل نیست، پس چیزی روی آن فروخته نمی‌شود. <Link :href="`${base}/r/products/create`" class="text-primary">ساخت محصول</Link></p><div v-else class="flex flex-wrap gap-2"><Link v-for="p in products" :key="p.id" :href="`${base}/r/products/${p.id}/edit`" class="badge !py-1" :class="p.active ? 'c-orange' : 'c-slate'">{{ p.name }}</Link></div></section>
        </div>
        <aside class="card space-y-2 p-5">
            <div v-if="schema.can.toggle" class="flex items-center justify-between pb-2"><b>سرور فعال</b><Toggle :model-value="server.active" label="سرور فعال" @update:model-value="r.toggle(row, $event)" /></div>
            <button v-for="a in actions" :key="a.key" type="button" class="btn btn-plain w-full !justify-start" @click="r.run(a, row)"><Icon :name="a.icon" size="18" class="text-teal-500" />{{ a.label }}</button>
            <button v-if="can_import" type="button" class="btn btn-plain w-full !justify-start" @click="find"><Icon name="user-plus" size="18" class="text-teal-500" />ورود کاربران موجود پنل</button>
            <p class="ltr border-t pt-3 text-[12px] break-all text-faint">{{ server.url }}</p>
        </aside>
    </div>
    <Modal :open="!!list" title="کاربران ثبت‌نشده روی پنل" icon="user-plus" color="teal" wide @close="list = null">
        <div v-if="list === 'loading'" class="space-y-3"><div v-for="i in 5" :key="i" class="skeleton h-9" /></div>
        <p v-else-if="!list?.rows.length" class="py-8 text-center text-soft">همه کاربران این پنل از قبل در سیستم ثبت شده‌اند.</p>
        <template v-else>
            <p class="mb-3 text-soft">{{ num(list.total) }} کاربر روی پنل هست که در سیستم نیست. انتخاب کنید و مالکشان را مشخص کنید. کاربران خودشان هم می‌توانند با فرستادن لینک در ربات، سرویسشان را وصل کنند.</p>
            <div class="mb-3 grid gap-3 sm:grid-cols-2"><SelectField v-model="owner" :remote="`${base}/users/pick`" placeholder="مالک سرویس‌ها" /><SelectField v-model="product" :options="Object.entries(all_products).map(([value, label]) => ({ value: Number(value), label }))" placeholder="محصول برای تمدید (اختیاری)" clearable /></div>
            <div class="max-h-80 overflow-y-auto rounded-xl border"><label class="flex items-center gap-3 border-b bg-raised px-4 py-2"><input type="checkbox" class="size-4 accent-(--primary)" :checked="picked.length === list.rows.length" @change="picked = $event.target.checked ? list.rows.map((x) => x.id) : []">همه</label><label v-for="u in list.rows" :key="u.id" class="flex items-center gap-3 border-b px-4 py-2 last:border-0 hover:bg-raised"><input v-model="picked" type="checkbox" :value="u.id" class="size-4 accent-(--primary)"><span class="ltr grow !text-start font-semibold">{{ u.name }}</span><span class="text-[12.5px] text-soft">{{ u.used }} از {{ u.volume }}</span><span class="text-[12.5px] text-faint">{{ u.expire }}</span></label></div>
        </template>
        <template v-if="list?.rows?.length" #footer><button type="button" class="btn btn-primary" :disabled="!picked.length || !owner || busy" @click="run">{{ busy ? 'در حال ورود…' : `ورود ${num(picked.length)} سرویس` }}</button></template>
    </Modal>
</template>
