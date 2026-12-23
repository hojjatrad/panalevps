<script setup>
import { router, usePage } from '@inertiajs/vue3'
import { computed, ref } from 'vue'
import Head from '../../components/Head.vue'
import Icon from '../../components/Icon.vue'
import Modal from '../../components/Modal.vue'
import Toggle from '../../components/Toggle.vue'
import { fa } from '../../lib/format'
import { ask } from '../../lib/ui'

const props = defineProps({ modules: { type: Array, required: true }, can_edit: Boolean, owner: Boolean })
const page = usePage()
const base = `${page.props.app.base}/modules`
const TYPES = { gateway: 'درگاه‌های پرداخت', panel: 'پنل‌های VPN', feature: 'امکانات' }
const groups = computed(() => Object.entries(TYPES).map(([type, label]) => [label, props.modules.filter((m) => (TYPES[m.type] ? m.type : 'feature') === type)]).filter(([, l]) => l.length))
const upload = ref(null)
const busy = ref(false)
const install = () => router.post(base, { file: upload.value.file, current: upload.value.current }, { forceFormData: true, onStart: () => (busy.value = true), onFinish: () => (busy.value = false), onSuccess: () => (upload.value = null) })
async function remove(m) { if (await ask({ title: `حذف ماژول «${m.name}»؟`, text: 'فایل‌های ماژول پاک می‌شود. داده‌هایش در دیتابیس می‌ماند.', yes: 'حذف کن', danger: true })) router.delete(`${base}/${m.id}`) }
</script>

<template>
    <Head title="ماژول‌ها" text="هر درگاه، پنل و امکان یک ماژول جداست. فقط آنچه لازم دارید روشن بماند." icon="puzzle-piece" color="slate"><button v-if="owner" type="button" class="btn btn-primary" @click="upload = { file: null, current: '' }"><Icon name="upload-simple" size="18" />نصب ماژول</button></Head>
    <section v-for="[label, list] in groups" :key="label" class="mb-6"><h2 class="mb-3 font-bold">{{ label }}</h2><div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-3"><article v-for="m in list" :key="m.id" class="card flex flex-col p-4" :class="m.enabled ? '' : 'opacity-65'"><div class="flex items-start gap-3"><span class="tile size-11" :class="`c-${m.color}`"><Icon :name="m.icon" size="24" /></span><div class="min-w-0 grow"><h3 class="font-bold">{{ m.name }}</h3><p class="text-[12px] text-faint">نسخه {{ fa(m.version) }}<template v-if="m.author"> • {{ m.author }}</template><template v-if="m.used"> • {{ fa(m.used) }} مورد فعال</template></p></div><Toggle :model-value="m.enabled" :disabled="!can_edit" :label="m.name" @update:model-value="router.post(`${base}/${m.id}/toggle`, { active: $event }, { preserveScroll: true })" /></div>
        <p class="mt-2.5 text-[13px] text-soft">{{ m.description }}</p><p v-if="m.failure" class="mt-2 flex gap-1.5 text-[12.5px] text-rose-600" role="alert"><Icon name="warning-circle" size="16" />این ماژول بالا نیامد: {{ m.failure }}</p><p v-if="m.warning" class="mt-2 flex gap-1.5 text-[12.5px] text-amber-600"><Icon name="warning" size="16" />{{ m.warning }}</p><div v-if="m.items.length" class="mt-auto flex flex-wrap gap-1 pt-3"><span v-for="i in m.items" :key="i" class="badge c-slate !text-[11px]">{{ i }}</span></div><button v-if="m.removable && owner" type="button" class="btn btn-ghost btn-sm mt-2 self-start !text-rose-600" @click="remove(m)"><Icon name="trash" size="16" />حذف ماژول</button></article></div></section>
    <Modal :open="!!upload" title="نصب ماژول از فایل" icon="puzzle-piece" color="amber" @close="upload = null"><form v-if="upload" id="module-form" class="space-y-4" @submit.prevent="install"><p class="flex gap-2 rounded-xl bg-amber-500/10 p-3 text-[13px] text-amber-700 dark:text-amber-300"><Icon name="warning" size="19" />ماژول به همه اطلاعات سیستم دسترسی دارد. فقط ماژولی را نصب کنید که به سازنده‌اش اعتماد دارید.</p><label class="flex items-center gap-3 rounded-xl border border-dashed p-4 hover:border-primary"><Icon name="file-zip" size="26" class="text-amber-500" /><span class="grow truncate">{{ upload.file?.name ?? 'فایل ZIP ماژول' }}</span><input type="file" class="sr-only" accept=".zip" @change="upload.file = $event.target.files[0]"></label><p v-if="page.props.errors.file" class="text-[12.5px] text-rose-600">{{ page.props.errors.file }}</p><div><label for="m-pass" class="mb-1.5 block font-semibold">رمز شما برای تأیید</label><input id="m-pass" v-model="upload.current" type="password" class="input ltr" autocomplete="current-password" required><p v-if="page.props.errors.current" class="mt-1 text-[12.5px] text-rose-600">{{ page.props.errors.current }}</p></div></form><template #footer><button type="button" class="btn btn-plain" @click="upload = null">انصراف</button><button form="module-form" class="btn btn-primary" :disabled="!upload?.file || busy">{{ busy ? 'در حال نصب…' : 'نصب' }}</button></template></Modal>
</template>
