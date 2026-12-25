<script setup>
import { usePage } from '@inertiajs/vue3'
import Icon from '../Icon.vue'

const props = defineProps({ modelValue: { type: Array, default: () => [] }, field: { type: Object, required: true }, disabled: Boolean })
const emit = defineEmits(['update:modelValue'])
const base = usePage().props.app.base
const find = (id) => (props.modelValue ?? []).find((s) => s.id === id)
const toggle = (id) => emit('update:modelValue', find(id) ? props.modelValue.filter((s) => s.id !== id) : [...(props.modelValue ?? []), { id, inbounds: [] }])
const inbound = (id, key) => emit('update:modelValue', props.modelValue.map((s) => (s.id !== id ? s : { ...s, inbounds: s.inbounds.map(String).includes(String(key)) ? s.inbounds.filter((k) => String(k) !== String(key)) : [...s.inbounds, key] })))
</script>

<template>
    <div class="grid gap-2 md:grid-cols-2">
        <div v-for="server in field.servers" :key="server.id" class="rounded-xl border p-3 transition-colors" :class="find(server.id) ? 'border-primary bg-primary-soft' : ''">
            <label class="flex items-center gap-3"><input type="checkbox" class="size-4 accent-(--primary)" :checked="!!find(server.id)" :disabled="disabled" @change="toggle(server.id)">
                <span class="grow"><b>{{ server.name }}</b><span class="block text-[12px] text-soft">{{ server.location ?? 'بدون لوکیشن' }}</span></span><span v-if="!server.active" class="badge c-slate">خاموش</span></label>
            <div v-if="find(server.id) && server.inbounds.length" class="mt-2.5 flex flex-wrap gap-1.5 border-t pt-2.5">
                <button v-for="i in server.inbounds" :key="i.id" type="button" :disabled="disabled" class="badge ltr !text-[11.5px]" :title="i.off ? 'خاموش است؛ سرویس تازه روی آن ساخته نمی‌شود' : ''" :class="(i.off ? 'line-through opacity-60 ' : '') + (find(server.id).inbounds.map(String).includes(String(i.id)) ? 'c-primary ring-1 ring-primary' : 'c-slate')" @click="inbound(server.id, i.id)">{{ i.name }}<small v-if="i.protocol" class="opacity-70">{{ i.protocol }}</small></button>
            </div>
        </div>
        <a v-if="!field.servers?.length" :href="`${base}/servers/connect`" class="flex items-center gap-3 rounded-xl border border-dashed p-4 text-soft hover:text-ink md:col-span-2"><Icon name="hard-drives" />هنوز سروری ندارید. اول یک سرور وصل کنید.</a>
    </div>
</template>
