<script setup>
const props = defineProps({ modelValue: { type: Array, default: () => [] }, field: { type: Object, required: true }, disabled: Boolean })
const emit = defineEmits(['update:modelValue'])
const full = () => (props.modelValue ?? []).includes('*')
const has = (section, action) => full() || props.modelValue?.includes(`${section}.*`) || props.modelValue?.includes(`${section}.${action}`)
function toggle(section, action) {
    const actions = Object.keys(props.field.sections[section].actions)
    let own = actions.filter((a) => has(section, a))
    own = own.includes(action) ? own.filter((a) => a !== action) : [...own, action]
    // هر کاری به «مشاهده» همان بخش نیاز دارد
    if (own.length && actions.includes('view') && !own.includes('view')) own = action === 'view' ? [] : ['view', ...own]
    emit('update:modelValue', [...(props.modelValue ?? []).filter((p) => !p.startsWith(`${section}.`)), ...own.map((a) => `${section}.${a}`)])
}
const all = (section, on) => emit('update:modelValue', [...(props.modelValue ?? []).filter((p) => !p.startsWith(`${section}.`)), ...(!on ? [] : props.field.explicit ? Object.keys(props.field.sections[section].actions).map((a) => `${section}.${a}`) : [`${section}.*`])])
</script>

<template>
    <div v-if="full()" class="rounded-xl border bg-raised p-4 text-soft">این نقش به همه بخش‌ها دسترسی دارد و قابل محدود کردن نیست.</div>
    <div v-else class="divide-y rounded-xl border">
        <div v-for="(section, key) in field.sections" :key="key" class="flex flex-wrap items-center gap-x-4 gap-y-2 px-4 py-3">
            <label class="flex w-full items-center gap-2.5 font-bold md:w-60"><input type="checkbox" class="size-4 accent-(--primary)" :disabled="disabled" :checked="Object.keys(section.actions).every((a) => has(key, a))" :indeterminate.prop="Object.keys(section.actions).some((a) => has(key, a)) && !Object.keys(section.actions).every((a) => has(key, a))" @change="all(key, $event.target.checked)">{{ section.label }}</label>
            <label v-for="(label, action) in section.actions" :key="action" class="flex items-center gap-2 text-[13px] text-soft"><input type="checkbox" class="size-4 accent-(--primary)" :disabled="disabled" :checked="has(key, action)" @change="toggle(key, action)">{{ label }}</label>
        </div>
    </div>
</template>
