<script setup>
import { Head, useForm, usePage } from '@inertiajs/vue3'
import { ref } from 'vue'
import Icon from '../../components/Icon.vue'

defineProps({ message: { type: String, default: '' } })
const base = usePage().props.app.base
const form = useForm({ email: '', password: '', remember: false })
const visible = ref(false)
</script>

<template>
    <Head title="ورود" />
    <h1 class="mb-1 text-lg font-extrabold">ورود به پنل مدیریت</h1>
    <p class="mb-5 text-[13px] text-soft">از داخل ربات هم با دکمه «ورود به پنل وب» می‌توانید وارد شوید.</p>
    <p v-if="message" class="mb-4 flex gap-2 rounded-xl bg-amber-500/10 p-3 text-[13px] text-amber-700 dark:text-amber-300"><Icon name="warning" size="19" />{{ message }}</p>
    <form class="space-y-4" @submit.prevent="form.post(`${base}/login`, { onFinish: () => form.reset('password') })">
        <div><label for="email" class="mb-1.5 block font-semibold">نام کاربری یا ایمیل</label><input id="email" v-model="form.email" class="input ltr" :class="{ bad: form.errors.email }" autocomplete="username" autofocus required><p v-if="form.errors.email" class="mt-1.5 text-[12.5px] text-rose-600" role="alert">{{ form.errors.email }}</p></div>
        <div><label for="password" class="mb-1.5 block font-semibold">رمز عبور</label>
            <div class="input flex items-center gap-2 !py-0"><input id="password" v-model="form.password" :type="visible ? 'text' : 'password'" class="ltr h-10 w-full bg-transparent outline-none" autocomplete="current-password" required><button type="button" class="text-faint hover:text-ink" :aria-label="visible ? 'پنهان کردن رمز' : 'نمایش رمز'" @click="visible = !visible"><Icon :name="visible ? 'eye-slash' : 'eye'" size="18" /></button></div></div>
        <label class="flex items-center gap-2.5 text-soft"><input v-model="form.remember" type="checkbox" class="size-4 accent-(--primary)">مرا به خاطر بسپار</label>
        <button class="btn btn-primary w-full !h-11" :disabled="form.processing">{{ form.processing ? 'در حال ورود…' : 'ورود' }}</button>
    </form>
</template>
