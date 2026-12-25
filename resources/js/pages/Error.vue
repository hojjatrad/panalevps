<script setup>
import { Head, usePage } from '@inertiajs/vue3'
import { computed } from 'vue'
import Icon from '../components/Icon.vue'

const props = defineProps({ status: { type: Number, required: true }, message: { type: String, default: '' } })
const base = usePage().props.app?.base ?? '/panel'
const info = computed(() => ({ 403: ['lock-key', 'به این بخش دسترسی ندارید', 'اگر فکر می‌کنید اشتباهی شده، از مدیر کل بخواهید دسترسی نقش شما را بررسی کند.'], 404: ['compass', 'این صفحه پیدا نشد', 'شاید این مورد حذف شده یا آدرس اشتباه است.'], 429: ['hourglass', 'کمی صبر کنید', 'درخواست‌های شما زیاد بود. یک دقیقه دیگر دوباره امتحان کنید.'], 503: ['wrench', 'سیستم در حال به‌روزرسانی است', 'چند لحظه دیگر صفحه را تازه کنید. ربات و سرویس کاربران قطع نیست.'] })[props.status] ?? ['warning-circle', 'مشکلی پیش آمد', 'خطا در لاگ سیستم ثبت شد. از بخش «وضعیت سیستم» می‌توانید جزئیات را ببینید.'])
</script>

<template>
    <Head :title="info[1]" />
    <div class="text-center"><span class="tile c-slate mx-auto mb-4 size-16 !rounded-2xl"><Icon :name="info[0]" size="34" /></span><h1 class="text-lg font-extrabold">{{ info[1] }}</h1><p class="mt-1 text-soft">{{ message || info[2] }}</p><a :href="base" class="btn btn-primary mt-5 w-full">بازگشت به داشبورد</a></div>
</template>
