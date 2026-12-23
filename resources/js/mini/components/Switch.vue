<script setup>
defineProps({ on: Boolean, busy: Boolean })
</script>

<template>
    <span role="switch" :aria-checked="on" class="relative h-[30px] w-[50px] shrink-0 rounded-full transition-colors" :class="[on ? 'bg-primary' : 'bg-line', busy ? 'animate-pulse' : '']">
        <span class="absolute top-[3px] size-6 rounded-full bg-white shadow transition-all" :class="on ? 'start-[23px]' : 'start-[3px]'" />
    </span>
</template>
