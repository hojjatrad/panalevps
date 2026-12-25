<script setup>
import { Link, router, usePage } from '@inertiajs/vue3'
import { computed, ref, watch } from 'vue'
import Fields from '../../components/Fields.vue'
import SelectField from '../../components/fields/SelectField.vue'
import Head from '../../components/Head.vue'
import Icon from '../../components/Icon.vue'
import { copy } from '../../lib/ui'

const props = defineProps({ groups: { type: Object, required: true }, group: { type: String, required: true }, fields: { type: Array, required: true }, values: { type: Object, required: true }, own: { type: Object, required: true }, bots: { type: [Object, Array], default: () => ({}) }, bot: { type: Number, default: null }, limited: Boolean, can_edit: Boolean, sms_url: { type: String, default: '' } })
const page = usePage()
const base = page.props.app.base
const values = ref({ ...props.values })
watch(() => props.values, (v) => (values.value = { ...v }))
const busy = ref(false)
const dirty = computed(() => JSON.stringify(values.value) !== JSON.stringify(props.values))
const tabs = computed(() => [...new Set(props.fields.map((f) => f.tab ?? ''))])
const url = (g) => `${base}/settings/${g}${props.bot ? `?bot=${props.bot}` : ''}`
const save = () => router.post(url(props.group), { values: values.value }, { preserveScroll: true, onStart: () => (busy.value = true), onFinish: () => (busy.value = false) })
const reset = (key) => router.post(`${base}/settings/reset${props.bot ? `?bot=${props.bot}` : ''}`, { key }, { preserveScroll: true })
</script>

<template>
    <Head title="تنظیمات" :text="bot ? 'این تنظیم‌ها فقط روی همین ربات اثر دارد.' : 'تنظیم‌های مشترک همه ربات‌ها. هر ربات می‌تواند مقدار خودش را داشته باشد.'" icon="gear-six" color="slate"><SelectField v-if="Object.keys(bots).length > 1 || limited" class="w-48" :model-value="bot" :options="Object.entries(bots).map(([v, l]) => ({ value: Number(v), label: l }))" placeholder="همه ربات‌ها" :clearable="!limited" @update:model-value="router.get(`${base}/settings/${group}`, $event ? { bot: $event } : {})" /></Head>
    <div class="grid items-start gap-4 lg:grid-cols-[240px_1fr]">
        <nav class="card flex gap-1 overflow-x-auto p-2 lg:sticky lg:top-20 lg:block" aria-label="بخش‌های تنظیمات"><Link v-for="(g, key) in groups" :key="key" :href="url(key)" class="menu-item !w-auto whitespace-nowrap lg:!w-full" :class="{ on: key === group, 'font-bold': key === group }"><span class="tile size-8 !rounded-lg" :class="`c-${g.color}`"><Icon :name="g.icon" size="18" /></span>{{ g.label }}</Link></nav>
        <form class="card" @submit.prevent="save">
            <div class="space-y-7 p-5 md:p-6">
                <section v-for="t in tabs" :key="t"><h2 v-if="t" class="mb-4 border-b pb-2 font-bold">{{ t }}</h2>
                    <Fields v-model="values" :fields="fields.filter((f) => (f.tab ?? '') === t)" :errors="page.props.errors" :disabled="!can_edit"><template #label="{ field }"><button v-if="can_edit && own[field.name] && bot" type="button" class="badge c-sky" title="برگشت به مقدار مشترک" @click="reset(field.name)">مخصوص این ربات<Icon name="x" size="12" /></button></template></Fields>
                    <div v-if="t === 'پیامک بانک'" class="mt-4 rounded-xl bg-raised p-4 text-[13px] text-soft"><p>در گوشی اندرویدی که پیامک بانک می‌گیرد، یک برنامه «انتقال پیامک» نصب کنید و پیامک‌ها را با روش POST به این آدرس بفرستید:</p><button type="button" class="code mt-2 text-primary" @click="copy(sms_url)">{{ sms_url }}</button><p class="mt-2">واریزها با مبلغ یکتای هر پرداخت تطبیق داده و خودکار تأیید می‌شوند.</p></div>
                </section>
            </div>
            <footer v-if="can_edit" class="sticky bottom-[58px] z-10 flex items-center gap-3 rounded-b-[18px] border-t bg-surface px-5 py-3.5 md:bottom-0"><button class="btn btn-primary" :disabled="busy || !dirty"><Icon name="check" size="18" />{{ busy ? 'در حال ذخیره…' : 'ذخیره تنظیمات' }}</button><span v-if="dirty" class="text-[12.5px] text-amber-600">تغییر ذخیره‌نشده دارید</span></footer>
        </form>
    </div>
</template>
