<script setup>
import Icon from './Icon.vue'
defineProps({ icon: { type: String, default: '' }, color: { type: String, default: 'primary' }, title: { type: String, default: '' }, note: { type: String, default: '' }, danger: Boolean, plain: Boolean })
</script>

<template>
    <component :is="plain ? 'div' : 'button'" :type="plain ? undefined : 'button'" class="flex min-h-[56px] w-full items-center gap-3 px-4 py-2.5 text-start" :class="[danger ? 'text-rose-500' : '', plain ? '' : 'active:bg-raised']">
        <span v-if="icon" class="tile size-9 shrink-0" :class="'c-' + (danger ? 'rose' : color)"><Icon :name="icon" size="20" /></span>
        <span class="min-w-0 flex-1"><span class="block text-[15px] font-medium leading-6">{{ title }}</span><span v-if="note" class="block text-[12.5px] leading-5 text-faint">{{ note }}</span></span>
        <slot><Icon v-if="!plain" name="caret-left" size="14" class="text-faint" /></slot>
    </component>
</template>
