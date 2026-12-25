<script setup>
import { Head, Link, useForm, usePage } from '@inertiajs/vue3'
import { ref } from 'vue'

const base = usePage().props.app.base
const form = useForm({ code: '' })
const recovery = ref(false)
</script>

<template>
    <Head title="ورود دومرحله‌ای" />
    <h1 class="mb-1 text-lg font-extrabold">ورود دومرحله‌ای</h1>
    <p class="mb-5 text-soft">{{ recovery ? 'یکی از کدهای بازیابی را وارد کنید. هر کد فقط یک بار کار می‌کند.' : 'کد ۶ رقمی برنامه احراز هویت (مثل Google Authenticator) را وارد کنید.' }}</p>
    <form class="space-y-4" @submit.prevent="form.post(`${base}/login/verify`, { onError: () => form.reset() })">
        <div><label for="code" class="sr-only">کد</label><input id="code" :key="recovery" v-model="form.code" class="input ltr !text-center !text-xl tracking-[.3em]" :class="{ bad: form.errors.code }" :inputmode="recovery ? 'text' : 'numeric'" :maxlength="recovery ? 11 : 7" autocomplete="one-time-code" autofocus required><p v-if="form.errors.code" class="mt-1.5 text-[12.5px] text-rose-600" role="alert">{{ form.errors.code }}</p></div>
        <button class="btn btn-primary w-full !h-11" :disabled="form.processing">تأیید و ورود</button>
    </form>
    <div class="mt-4 flex justify-between text-[13px]"><button type="button" class="text-primary" @click="recovery = !recovery">{{ recovery ? 'ورود با کد برنامه' : 'به گوشی دسترسی ندارم' }}</button><Link :href="`${base}/login`" class="text-soft">بازگشت</Link></div>
</template>
