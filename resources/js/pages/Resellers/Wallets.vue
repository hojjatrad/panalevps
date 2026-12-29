<script setup>
import { Link, usePage } from '@inertiajs/vue3'
import Head from '../../components/Head.vue'
import Icon from '../../components/Icon.vue'

// فهرست کیف پول نمایندگان: شارژ کیف فروش، کسر فروش و موجودی هر نماینده
defineProps({ rows: { type: Array, required: true } })
const base = usePage().props.app.base
</script>

<template>
    <Head title="کیف پول نمایندگان" />
    <div class="space-y-4">
        <header class="card flex flex-wrap items-center gap-3 p-5">
            <Icon name="wallet" size="26" class="text-emerald-500" />
            <div class="grow">
                <h1 class="text-xl font-extrabold">کیف پول نمایندگان</h1>
                <p class="mt-1 text-[13.5px] text-soft">شارژ کیف فروش هر نماینده، مبلغی که برای فروش کسر شده و موجودی فعلی. برای دیدن فاکتور هر نماینده، «صورت‌حساب» را بزنید.</p>
            </div>
        </header>

        <section class="card overflow-x-auto">
            <table class="w-full min-w-[720px] text-[13.5px]">
                <thead class="bg-raised text-soft">
                    <tr>
                        <th class="p-3 text-start font-bold">نماینده</th>
                        <th class="p-3 text-start font-bold">سطح</th>
                        <th class="p-3 text-start font-bold">حساب</th>
                        <th class="p-3 text-start font-bold">شارژ کیف فروش</th>
                        <th class="p-3 text-start font-bold">کسر بابت فروش</th>
                        <th class="p-3 text-start font-bold">موجودی</th>
                        <th class="p-3"></th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="r in rows" :key="r.id" class="border-t">
                        <td class="p-3"><span class="font-bold">{{ r.name }}</span><span class="block text-[12px] text-soft">{{ r.user }}</span><span v-if="!r.is_active" class="text-[12px] text-rose-500">غیرفعال</span></td>
                        <td class="p-3">{{ r.tier }}</td>
                        <td class="p-3">{{ r.billing }}</td>
                        <td class="p-3 font-bold text-emerald-600">{{ r.charged_text }}</td>
                        <td class="p-3 font-bold text-rose-500">{{ r.deducted_text }}</td>
                        <td class="p-3 font-extrabold" :class="r.balance < 0 ? 'text-rose-500' : ''">{{ r.balance_text }}</td>
                        <td class="p-3 text-end"><Link :href="`${base}/reseller-wallets/${r.id}`" class="btn btn-plain"><Icon name="receipt" size="16" />صورت‌حساب</Link></td>
                    </tr>
                    <tr v-if="rows.length === 0"><td colspan="7" class="p-10 text-center text-soft">هنوز نماینده‌ای ثبت نشده است.</td></tr>
                </tbody>
            </table>
        </section>
    </div>
</template>
