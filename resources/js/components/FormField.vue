<script setup>
import { usePage } from '@inertiajs/vue3'
import { computed, ref } from 'vue'
import DateField from './fields/DateField.vue'
import HtmlField from './fields/HtmlField.vue'
import ImageField from './fields/ImageField.vue'
import NumberField from './fields/NumberField.vue'
import PermissionsField from './fields/PermissionsField.vue'
import SelectField from './fields/SelectField.vue'
import ServersField from './fields/ServersField.vue'
import TagsField from './fields/TagsField.vue'
import Icon from './Icon.vue'
import Toggle from './Toggle.vue'

const props = defineProps({ field: { type: Object, required: true }, modelValue: { type: [String, Number, Boolean, Array, Object], default: null }, error: { type: String, default: '' }, errors: { type: Object, default: () => ({}) }, disabled: Boolean })
const emit = defineEmits(['update:modelValue'])
const f = computed(() => props.field)
const base = usePage().props.app.base
const id = computed(() => `f-${f.value.name.replace(/\W/g, '-')}`)
const visible = ref(false)
const touched = ref(false)
const EMOJI = '🛒 🛍 📡 💰 🎁 🎓 💬 👤 👥 🤝 ❓ 📜 🎉 🎡 ⭐️ 🔥 ⚡️ 🚀 🌍 🇩🇪 🇳🇱 🇫🇮 🇹🇷 🇺🇸 🇬🇧 🇫🇷 🇦🇪 📱 💻 🔐 🛡 ✅ 📢 🎯 💎 👑 🏅 🥇 🥈 🥉 💳 🪙 📦 🏷 🔗 ⏳ 📊 🧾 🎟 🆓'.split(' ')

// خطای خالی بودن همان لحظه دیده می‌شود؛ بقیه را سرور بررسی می‌کند
const local = computed(() => (touched.value && f.value.required && (props.modelValue === null || props.modelValue === '' || (Array.isArray(props.modelValue) && !props.modelValue.length)) ? `«${f.value.label}» را وارد کنید.` : ''))
const problem = computed(() => props.error || local.value)
const set = (value) => emit('update:modelValue', value)
const rows = computed(() => props.modelValue ?? [])
const addRow = () => set([...rows.value, Object.fromEntries(f.value.fields.map((c) => [c.name, c.default ?? (c.type === 'toggle' ? false : null)]))])
const setRow = (i, name, value) => set(rows.value.map((row, k) => (k === i ? { ...row, [name]: value } : row)))
// مقدار محرمانه ذخیره‌شده به مرورگر نمی‌آید. کلیک روی فیلد آن را خالی می‌کند ولی اگر چیزی نوشته نشود، مقدار قبلی دست نمی‌خورد
const MASK = '••••••••'
const saved = ref(false)
const unmask = () => { if (props.modelValue === MASK) { saved.value = true; set('') } }
const remask = () => { touched.value = true; if (saved.value && !props.modelValue) set(MASK); saved.value = false }
const cleanOptions = computed(() => (f.value.options ?? []).filter((o) => o.value !== ''))
const blank = computed(() => f.value.options?.find((o) => o.value === '')?.label)
</script>

<template>
    <div :class="f.full || ['repeater', 'servers', 'permissions', 'html'].includes(f.type) ? 'sm:col-span-2' : ''">
        <!-- کلید روشن و خاموش کنار برچسب -->
        <div v-if="f.type === 'toggle'" class="flex items-start justify-between gap-4 rounded-xl border px-4 py-3">
            <div><label :for="id" class="font-semibold">{{ f.label }}</label><p v-if="f.help" class="text-[12.5px] text-soft">{{ f.help }}</p><p v-if="problem" class="text-[12.5px] text-rose-600">{{ problem }}</p></div>
            <Toggle :id="id" :model-value="!!modelValue" :disabled="disabled" :label="f.label" class="mt-1" @update:model-value="set" />
        </div>
        <template v-else>
            <div class="mb-1.5 flex items-center gap-1.5"><label :for="id" class="font-semibold">{{ f.label }}<span v-if="f.required" class="ms-0.5 text-rose-500">*</span></label><slot name="label" /></div>

            <NumberField v-if="['number', 'money', 'decimal', 'gb'].includes(f.type)" :id="id" :model-value="modelValue" :field="f" :disabled="disabled" :bad="!!problem" @update:model-value="set" @blur="touched = true" />
            <SelectField v-else-if="f.type === 'select'" :id="id" :model-value="modelValue" :options="cleanOptions" :groups="f.groups" :placeholder="blank ?? f.placeholder ?? 'انتخاب کنید'" :clearable="!f.required" :disabled="disabled" :bad="!!problem" @update:model-value="set($event ?? (blank !== undefined ? '' : null))" @blur="touched = true" />
            <SelectField v-else-if="f.type === 'relation'" :id="id" :model-value="modelValue" :options="f.options" :placeholder="f.placeholder ?? 'انتخاب کنید'" :clearable="!f.required" :disabled="disabled" :bad="!!problem" @update:model-value="set" @blur="touched = true" />
            <SelectField v-else-if="f.type === 'multi'" :id="id" multiple :model-value="modelValue ?? []" :options="f.options" :placeholder="f.placeholder ?? 'همه'" :disabled="disabled" :bad="!!problem" @update:model-value="set" />
            <SelectField v-else-if="f.type === 'user'" :id="id" :model-value="modelValue" :remote="`${base}/users/pick`" placeholder="نام، نام کاربری یا آیدی عددی" :clearable="!f.required" :disabled="disabled" :bad="!!problem" @update:model-value="set" @blur="touched = true" />
            <DateField v-else-if="f.type === 'date'" :id="id" :model-value="modelValue" :disabled="disabled" :bad="!!problem" @update:model-value="set" />
            <HtmlField v-else-if="f.type === 'html'" :id="id" :model-value="modelValue ?? ''" :disabled="disabled" :bad="!!problem" @update:model-value="set" @blur="touched = true" />
            <ImageField v-else-if="f.type === 'image'" :id="id" :model-value="modelValue" :square="/logo/.test(f.name)" :disabled="disabled" :bad="!!problem" @update:model-value="set" />
            <TagsField v-else-if="f.type === 'tags'" :id="id" :model-value="modelValue ?? []" :ltr="f.ltr" :disabled="disabled" :bad="!!problem" @update:model-value="set" />
            <ServersField v-else-if="f.type === 'servers'" :model-value="modelValue ?? []" :field="f" :disabled="disabled" @update:model-value="set" />
            <PermissionsField v-else-if="f.type === 'permissions'" :model-value="modelValue ?? []" :field="f" :disabled="disabled" @update:model-value="set" />
            <div v-else-if="f.type === 'color'" class="input flex items-center gap-3" :class="{ bad: problem }">
                <input :id="id" type="color" class="size-7 shrink-0 cursor-pointer rounded-lg border-0 bg-transparent p-0" :value="modelValue ?? '#6366f1'" :disabled="disabled" @input="set($event.target.value)"><span class="code grow">{{ modelValue }}</span>
                <span class="flex gap-1"><button v-for="c in ['#6366f1', '#0ea5e9', '#10b981', '#f59e0b', '#f43f5e', '#111827']" :key="c" type="button" class="size-5 rounded-full" :style="{ background: c }" :aria-label="c" :disabled="disabled" @click="set(c)" /></span>
            </div>
            <div v-else-if="f.type === 'emoji'">
                <div class="input flex items-center gap-2" :class="{ bad: problem }"><input :id="id" :value="modelValue" :disabled="disabled" class="w-full bg-transparent text-lg outline-none" maxlength="8" placeholder="😀" @input="set($event.target.value || null)"><button type="button" class="btn btn-ghost btn-sm" :disabled="disabled" @click="visible = !visible">انتخاب</button></div>
                <div v-if="visible" class="mt-2 flex flex-wrap gap-1 rounded-xl border p-2"><button v-for="e in EMOJI" :key="e" type="button" class="size-9 rounded-lg text-xl hover:bg-raised" @click="set(e); visible = false">{{ e }}</button></div>
            </div>
            <div v-else-if="f.type === 'secret'" class="input flex items-center gap-2 !py-0" :class="{ bad: problem }">
                <input :id="id" :type="visible ? 'text' : 'password'" :value="modelValue" :disabled="disabled" autocomplete="new-password" spellcheck="false" class="ltr h-10 w-full bg-transparent outline-none" :placeholder="f.placeholder" @focus="unmask" @input="set($event.target.value)" @blur="remask">
                <button v-if="modelValue === MASK && !f.required" type="button" class="text-[12px] text-faint hover:text-rose-600" @click="saved = false; set(null)">پاک کردن</button>
                <button v-if="modelValue !== MASK" type="button" class="text-faint hover:text-ink" :aria-label="visible ? 'پنهان کردن' : 'نمایش'" @click="visible = !visible"><Icon :name="visible ? 'eye-slash' : 'eye'" size="18" /></button>
            </div>
            <div v-else-if="f.type === 'repeater'" class="space-y-2">
                <div v-for="(row, i) in rows" :key="i" class="flex items-start gap-2 rounded-xl border p-3">
                    <div class="grid grow gap-3" :class="f.fields.length > 2 ? 'sm:grid-cols-2 lg:grid-cols-4' : 'sm:grid-cols-2'"><FormField v-for="child in f.fields" :key="child.name" :field="{ ...child, name: `${f.name}-${i}-${child.name}` }" :model-value="row[child.name]" :disabled="disabled" :error="errors[`${f.name}.${i}.${child.name}`]" @update:model-value="setRow(i, child.name, $event)" /></div>
                    <button type="button" class="btn btn-ghost btn-icon mt-7" aria-label="حذف ردیف" :disabled="disabled" @click="set(rows.filter((_, k) => k !== i))"><Icon name="trash" size="18" /></button>
                </div>
                <button type="button" class="btn btn-plain btn-sm" :disabled="disabled" @click="addRow"><Icon name="plus" size="16" />افزودن ردیف</button>
            </div>
            <textarea v-else-if="f.type === 'textarea'" :id="id" :value="modelValue" rows="3" :disabled="disabled" class="input resize-y" :class="[{ bad: problem }, f.ltr ? 'ltr code' : '']" :placeholder="f.placeholder" @input="set($event.target.value)" @blur="touched = true" />
            <input v-else :id="id" type="text" :value="modelValue" :disabled="disabled" class="input" :class="[{ bad: problem }, f.ltr ? 'ltr' : '']" :placeholder="f.placeholder" autocomplete="off" @input="set($event.target.value)" @blur="touched = true">

            <p v-if="problem" class="mt-1 text-[12.5px] text-rose-600" role="alert">{{ problem }}</p>
            <p v-if="f.warnings?.[modelValue]" class="mt-1.5 flex gap-1.5 rounded-lg bg-amber-500/10 p-2 text-[12.5px] text-amber-700 dark:text-amber-300"><Icon name="warning" size="17" />{{ f.warnings[modelValue] }}</p>
            <p v-if="f.help" class="mt-1 text-[12.5px] text-faint">{{ f.help }}</p>
        </template>
    </div>
</template>
