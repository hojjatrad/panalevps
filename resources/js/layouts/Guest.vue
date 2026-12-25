<script setup>
import { usePage } from '@inertiajs/vue3'
import Icon from '../components/Icon.vue'
const app = usePage().props.app
</script>

<template>
    <main class="grid min-h-dvh place-items-center p-5">
        <div class="w-full max-w-[400px]">
            <div class="mb-7 flex flex-col items-center gap-3 text-center"><img v-if="app.logo" :src="app.logo" alt="" class="size-16 rounded-2xl object-cover"><span v-else class="grid size-16 place-items-center rounded-2xl bg-primary text-white"><Icon name="shield-check" size="36" /></span><b class="text-lg">{{ app.brand }}</b></div>
            <div class="card p-6 shadow-(--shadow)"><slot /></div>
            <p class="ltr mt-5 !text-center text-[12px] text-faint">v{{ app.version }}</p>
        </div>
    </main>
</template>
