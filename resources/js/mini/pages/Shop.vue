<script setup>
import { computed, onMounted, ref } from 'vue'
import { get } from '../api'
import Empty from '../components/Empty.vue'
import Icon from '../components/Icon.vue'
import { days, fa, money, volume } from '../format'
import { go, state } from '../store'

const failed = ref('')
const shop = computed(() => state.shop)
const brand = ref(state.shopView?.brand ?? null)
const category = ref(state.shopView?.category ?? null)
async function load() {
    failed.value = ''
    try { state.shop = await get('/shop') } catch (error) { if (!state.shop) failed.value = error.message }
}
onMounted(load)

const tests = computed(() => shop.value.products.filter((p) => p.type === 'test'))
// دسته‌ای که خودش و زیردسته‌هایش محصولی ندارند نشان داده نمی‌شود
const filled = computed(() => {
    const kids = (id) => shop.value.categories.filter((c) => c.parent_id === id)
    const has = (id) => shop.value.products.some((p) => p.category_id === id && p.type !== 'test') || kids(id).some((c) => has(c.id))
    return shop.value.categories.filter((c) => has(c.id))
})
const brands = computed(() => shop.value.brands.filter((b) => filled.value.some((c) => c.brand_id === b.id)))
const roots = computed(() => filled.value.filter((c) => c.parent_id === null && (brand.value === null || c.brand_id === brand.value)))
const chosen = computed(() => filled.value.find((c) => c.id === category.value) ?? null)
const top = computed(() => { let c = chosen.value; while (c?.parent_id) c = filled.value.find((x) => x.id === c.parent_id) ?? null; return c })
const children = computed(() => (top.value ? filled.value.filter((c) => c.parent_id === top.value.id) : []))
const inside = (id) => [id, ...filled.value.filter((c) => c.parent_id === id).flatMap((c) => inside(c.id))]
const products = computed(() => {
    const ids = chosen.value ? inside(chosen.value.id) : roots.value.flatMap((c) => inside(c.id))
    return shop.value.products.filter((p) => p.type !== 'test' && (ids.includes(p.category_id) || (p.category_id === null && !chosen.value && brand.value === null)))
})
const pickBrand = (id) => { brand.value = id; category.value = null; state.shopView = { brand: id, category: null } }
const pick = (id) => { category.value = id; state.shopView = { brand: brand.value, category: id } }
const off = (p) => (p.old_price ? Math.round((1 - p.price / p.old_price) * 100) : 0)
const facts = (p) => (p.type === 'custom' ? ['حجم و زمان به انتخاب شما'] : [volume(p.volume), days(p.days), p.device_limit ? `${fa(p.device_limit)} دستگاه` : ''].filter(Boolean))
</script>

<template>
    <div class="space-y-4 p-4">
        <h1 class="px-1 text-[22px] font-extrabold">خرید سرویس</h1>
        <div v-if="failed" class="card p-6 text-center"><p class="text-[14px] text-soft">{{ failed }}</p><button type="button" class="big big-plain mt-4" @click="load">دوباره</button></div>
        <div v-else-if="!shop" class="space-y-3"><div class="skeleton h-10 !rounded-full" /><div v-for="i in 4" :key="i" class="skeleton h-28 !rounded-[22px]" /></div>
        <template v-else>
            <button v-for="t in tests" :key="t.id" type="button" class="card flex w-full items-center gap-3 border-dashed !border-primary/50 p-4 text-start active:bg-raised" @click="go('product', { id: t.id })">
                <span class="tile c-primary size-11"><Icon name="flask" size="24" /></span><span class="min-w-0 flex-1"><span class="block text-[15px] font-bold">{{ t.name }}</span><span class="block text-[13px] text-soft">{{ volume(t.volume) }} · {{ days(t.days) }} · رایگان</span></span><Icon name="caret-left" size="14" class="text-faint" />
            </button>
            <div v-if="brands.length > 1" class="chips"><button type="button" class="chip" :class="brand === null ? 'on' : ''" @click="pickBrand(null)">همه برندها</button><button v-for="b in brands" :key="b.id" type="button" class="chip" :class="brand === b.id ? 'on' : ''" @click="pickBrand(b.id)">{{ b.name }}</button></div>
            <div v-if="roots.length > 1" class="chips"><button type="button" class="chip" :class="!top ? 'on' : ''" @click="pick(null)">همه</button><button v-for="c in roots" :key="c.id" type="button" class="chip" :class="top?.id === c.id ? 'on' : ''" @click="pick(c.id)">{{ c.emoji }} {{ c.name }}</button></div>
            <div v-if="children.length" class="chips"><button v-for="c in children" :key="c.id" type="button" class="chip chip-sm" :class="chosen?.id === c.id ? 'on' : ''" @click="pick(chosen?.id === c.id ? top.id : c.id)">{{ c.emoji }} {{ c.name }}</button></div>
            <p v-if="chosen?.description" class="px-1 text-[13.5px] leading-6 text-soft">{{ chosen.description }}</p>

            <div class="space-y-3">
                <button v-for="p in products" :key="p.id" type="button" class="card relative w-full overflow-hidden p-4 text-start active:bg-raised disabled:opacity-60" :disabled="p.stock === 0" @click="go('product', { id: p.id })">
                    <span v-if="off(p)" class="absolute end-0 top-0 rounded-es-2xl bg-rose-500 px-3 py-0.5 text-[12.5px] font-bold text-white">{{ fa(off(p)) }}٪ تخفیف</span>
                    <span class="block text-[16px] font-bold" :class="off(p) ? 'pe-20' : ''">{{ p.name }}</span>
                    <span class="mt-2 flex flex-wrap gap-1.5"><span v-for="x in facts(p)" :key="x" class="rounded-lg bg-raised px-2.5 py-0.5 text-[12.5px] text-soft">{{ x }}</span></span>
                    <span class="mt-3 flex items-end justify-between">
                        <span><s v-if="p.old_price" class="block text-[12.5px] text-faint">{{ money(p.old_price) }}</s><b class="text-[17px]" :class="off(p) ? 'text-rose-500' : ''">{{ p.type === 'custom' ? 'محاسبه قیمت' : money(p.price) }}</b></span>
                        <span v-if="p.stock === 0" class="badge c-gray">تمام شد</span><span v-else-if="p.stock !== null && p.stock <= 5" class="badge c-amber">{{ fa(p.stock) }} عدد مانده</span>
                        <span v-else class="grid size-9 place-items-center rounded-full bg-primary text-on-primary"><Icon name="arrow-left" size="17" /></span>
                    </span>
                </button>
            </div>
            <div v-if="!products.length && !tests.length" class="card"><Empty icon="storefront" title="فعلاً پلنی برای فروش نیست" text="به‌زودی پلن‌های تازه اضافه می‌شود." /></div>
        </template>
    </div>
</template>
