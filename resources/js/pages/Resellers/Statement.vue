<script setup>
import { Link, usePage } from '@inertiajs/vue3'
import Head from '../../components/Head.vue'
import Icon from '../../components/Icon.vue'

// صورت‌حساب یک نماینده: فاکتور فروش، خلاصه‌ی کیف پول و همه‌ی تراکنش‌ها
const props = defineProps({
    reseller: { type: Object, required: true },
    summary: { type: Object, required: true },
    invoice: { type: Array, required: true },
    transactions: { type: Object, required: true },
})
const base = usePage().props.app.base

// مبلغ‌ها از سرور به‌صورت متن قالب‌بندی‌شده می‌آیند
const cards = [
    ['شارژ کیف فروش', props.summary.charged.text, 'wallet'],
    ['کسر بابت فروش', props.summary.deducted.text, 'receipt'],
    ['تسویه‌های دریافتی', props.summary.settled.text, 'hand-coins'],
    ['موجودی الان', props.summary.balance.text, 'coins'],
]

function print() {
    window.print()
}
</script>

<template>
    <Head :title="`صورت‌حساب ${reseller.name}`" />
    <div class="mx-auto max-w-5xl space-y-5">
        <header class="card flex flex-wrap items-center gap-3 p-5 print:border-0 print:shadow-none">
            <Link :href="`${base}/reseller-wallets`" class="btn btn-plain print:hidden"><Icon name="caret-right" size="16" />همه‌ی نمایندگان</Link>
            <div class="grow">
                <h1 class="text-xl font-extrabold">صورت‌حساب {{ reseller.name }}</h1>
                <p class="mt-1 text-[13px] text-soft">{{ reseller.user }} • سطح: {{ reseller.tier }} • حساب: {{ reseller.billing }} • تاریخ: {{ reseller.printed_at }}</p>
            </div>
            <button type="button" class="btn btn-primary print:hidden" @click="print"><Icon name="receipt" size="16" />چاپ / ذخیره</button>
        </header>

        <section class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
            <div v-for="[label, value, icon] in cards" :key="label" class="card flex items-center gap-3 p-4">
                <Icon :name="icon" size="22" class="text-primary" />
                <div>
                    <div class="text-[12.5px] text-soft">{{ label }}</div>
                    <div class="font-extrabold">{{ value }}</div>
                </div>
            </div>
        </section>
        <p class="text-[12.5px] text-soft">شارژ کیف فروش: مبلغی که نماینده برای فروش پرداخت کرده. کسر بابت فروش: هزینه عمده‌ی هر سرویسی که فروخته شده. موجودی = شارژ + تسویه + اصلاح‌ها − کسر فروش.</p>

        <section class="card overflow-hidden">
            <header class="border-b px-5 py-3.5 font-bold">فاکتور فروش</header>
            <div class="overflow-x-auto">
                <table class="w-full min-w-[620px] text-[13.5px]">
                    <thead class="bg-raised text-soft">
                        <tr>
                            <th class="p-3 text-start font-bold">تاریخ</th>
                            <th class="p-3 text-start font-bold">کد سفارش</th>
                            <th class="p-3 text-start font-bold">سرویس</th>
                            <th class="p-3 text-start font-bold">ربات فروش</th>
                            <th class="p-3 text-start font-bold">کسر شده</th>
                            <th class="p-3 text-start font-bold">موجودی بعد</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="row in invoice" :key="row.id" class="border-t">
                            <td class="p-3 whitespace-nowrap">{{ row.date }}</td>
                            <td class="p-3 font-mono text-[12.5px]" dir="ltr">{{ row.order_code }}</td>
                            <td class="p-3">{{ row.service }}</td>
                            <td class="p-3 font-mono text-[12.5px]" dir="ltr">{{ row.bot }}</td>
                            <td class="p-3 font-bold text-rose-500">{{ row.amount_text }}</td>
                            <td class="p-3">{{ row.balance_after }}</td>
                        </tr>
                        <tr v-if="invoice.length === 0"><td colspan="6" class="p-8 text-center text-soft">هنوز فروشی از کیف فروش این نماینده کسر نشده است.</td></tr>
                    </tbody>
                </table>
            </div>
        </section>

        <section class="card overflow-hidden">
            <header class="border-b px-5 py-3.5 font-bold">همه‌ی تراکنش‌های کیف پول</header>
            <div class="overflow-x-auto">
                <table class="w-full min-w-[620px] text-[13.5px]">
                    <thead class="bg-raised text-soft">
                        <tr>
                            <th class="p-3 text-start font-bold">تاریخ</th>
                            <th class="p-3 text-start font-bold">نوع</th>
                            <th class="p-3 text-start font-bold">شرح</th>
                            <th class="p-3 text-start font-bold">مبلغ</th>
                            <th class="p-3 text-start font-bold">موجودی بعد</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="t in transactions.data" :key="t.id" class="border-t">
                            <td class="p-3 whitespace-nowrap">{{ t.date }}</td>
                            <td class="p-3">{{ t.type }}</td>
                            <td class="p-3 text-soft">{{ t.description }}</td>
                            <td class="p-3 font-bold" :class="t.amount >= 0 ? 'text-emerald-600' : 'text-rose-500'" dir="ltr">{{ t.sign }}{{ t.amount_text }}</td>
                            <td class="p-3">{{ t.balance_after }}</td>
                        </tr>
                        <tr v-if="transactions.data.length === 0"><td colspan="5" class="p-8 text-center text-soft">تراکنشی ثبت نشده است.</td></tr>
                    </tbody>
                </table>
            </div>
            <footer v-if="transactions.last_page > 1" class="flex items-center justify-between border-t p-3 print:hidden">
                <Link v-if="transactions.prev_page_url" :href="transactions.prev_page_url" class="btn btn-plain">قبلی</Link>
                <span class="text-[13px] text-soft">صفحه {{ transactions.current_page }} از {{ transactions.last_page }}</span>
                <Link v-if="transactions.next_page_url" :href="transactions.next_page_url" class="btn btn-plain">بعدی</Link>
            </footer>
        </section>
    </div>
</template>
