<script setup>
import { Deferred, Link, router, usePage } from '@inertiajs/vue3'
import { computed, ref } from 'vue'
import DataTable from '../../components/DataTable.vue'
import Empty from '../../components/Empty.vue'
import Head from '../../components/Head.vue'
import Icon from '../../components/Icon.vue'
import Toggle from '../../components/Toggle.vue'
import { useResource } from '../../lib/resource'
import { copy } from '../../lib/ui'

const props = defineProps({ schema: { type: Object, required: true }, row: { type: Object, required: true }, user: { type: Object, required: true }, services: { type: Object, default: null }, orders: { type: Object, default: null }, payments: { type: Object, default: null }, transactions: { type: Object, default: null }, tickets: { type: Array, default: null } })
const r = useResource(props.schema)
const base = usePage().props.app.base
const actions = computed(() => props.schema.actions.filter((a) => props.row.actions.includes(a.key)))
const TABS = [['services', 'سرویس‌ها', 'broadcast'], ['orders', 'سفارش‌ها', 'shopping-cart'], ['payments', 'پرداخت‌ها', 'credit-card'], ['transactions', 'کیف پول', 'wallet'], ['tickets', 'تیکت‌ها', 'chats-circle']]
const tab = ref('services')
</script>

<template>
    <Head :title="user.name" :text="`${user.bot} • عضویت ${user.joined}`" icon="user" color="violet"><Link :href="`${base}/r/users`" class="btn btn-ghost"><Icon name="arrow-right" size="18" />همه کاربران</Link><button v-if="schema.can.history" type="button" class="btn btn-ghost" @click="r.history(row)"><Icon name="clock-counter-clockwise" size="18" />تاریخچه</button><button v-if="schema.can.edit" type="button" class="btn btn-plain" @click="r.edit(row)"><Icon name="pencil-simple" size="18" />ویرایش</button></Head>
    <p v-if="!user.active" class="mb-4 flex gap-2 rounded-xl bg-rose-500/10 p-3.5 text-rose-700 dark:text-rose-300"><Icon name="prohibit" />این کاربر مسدود است. {{ user.block_reason }}</p>
    <p v-else-if="user.blocked_bot" class="mb-4 flex gap-2 rounded-xl bg-amber-500/10 p-3.5 text-amber-700 dark:text-amber-300"><Icon name="bell-slash" />این کاربر ربات را بلاک کرده و پیام‌ها به او نمی‌رسد.</p>
    <div class="grid items-start gap-4 lg:grid-cols-[320px_1fr]">
        <aside class="card p-5">
            <div class="mb-4 rounded-2xl bg-raised p-4 text-center"><p class="text-[12.5px] text-soft">موجودی کیف پول</p><p class="text-2xl font-extrabold">{{ user.balance }}</p><p v-if="user.credit" class="text-[12.5px] text-soft">اعتبار خرید: {{ user.credit }}</p></div>
            <dl class="space-y-2.5 text-[13.5px]">
                <div v-for="[label, value, code] in [['آیدی عددی', user.telegram_id, true], ['نام کاربری', user.username ? `@${user.username}` : null, true], ['تلفن', user.phone, true], ['خرید کل', user.spent], ['سفارش موفق', user.orders], ['امتیاز', user.points], ['زیرمجموعه', user.referrals], ['آخرین فعالیت', user.seen]].filter((x) => x[1])" :key="label" class="flex items-center justify-between gap-3"><dt class="text-soft">{{ label }}</dt><dd class="font-semibold"><button v-if="code" type="button" class="code hover:text-primary" @click="copy(value)">{{ value }}</button><template v-else>{{ value }}</template></dd></div>
                <div v-if="user.referrer" class="flex justify-between"><dt class="text-soft">معرف</dt><dd><Link :href="`${base}/users/${user.referrer.id}`" class="font-semibold text-primary">{{ user.referrer.name }}</Link></dd></div>
                <div v-if="user.reseller" class="flex justify-between"><dt class="text-soft">نماینده</dt><dd><span class="badge c-amber">{{ user.reseller.tier ?? user.reseller.title }}</span></dd></div>
                <div v-if="schema.can.toggle" class="flex items-center justify-between border-t pt-3"><dt class="text-soft">دسترسی به ربات</dt><dd><Toggle :model-value="user.active" label="دسترسی به ربات" @update:model-value="r.toggle(row, $event)" /></dd></div>
            </dl>
            <div v-if="user.tags.length" class="mt-3 flex flex-wrap gap-1.5"><span v-for="t in user.tags" :key="t" class="badge c-violet">{{ t }}</span></div>
            <p v-if="user.note" class="mt-3 rounded-xl bg-amber-500/10 p-3 text-[13px] whitespace-pre-line">{{ user.note }}</p>
            <div class="mt-4 grid gap-2"><button v-for="a in actions" :key="a.key" type="button" class="btn btn-plain !justify-start" @click="r.run(a, row)"><Icon :name="a.icon" size="18" class="text-violet-500" />{{ a.label }}</button></div>
        </aside>
        <section class="card overflow-hidden">
            <div class="flex gap-1 overflow-x-auto border-b p-2" role="tablist"><button v-for="[key, label, icon] in TABS" :key="key" type="button" role="tab" :aria-selected="tab === key" class="btn btn-sm !h-9" :class="tab === key ? 'btn-tint' : 'btn-ghost'" @click="tab = key"><Icon :name="icon" size="17" />{{ label }}</button></div>
            <template v-if="tab === 'services'"><DataTable v-if="services?.rows.length" :schema="services.schema" :rows="services.rows" /><Empty v-else icon="broadcast" color="teal" title="هنوز سرویسی ندارد" /></template>
            <template v-for="key in ['orders', 'payments', 'transactions']" :key="key"><Deferred v-if="tab === key" :data="key"><template #fallback><div class="space-y-3 p-5"><div v-for="i in 4" :key="i" class="skeleton h-10" /></div></template><DataTable v-if="$props[key]?.rows.length" :schema="$props[key].schema" :rows="$props[key].rows" /><Empty v-else icon="tray" title="موردی نیست" /></Deferred></template>
            <Deferred v-if="tab === 'tickets'" data="tickets"><template #fallback><div class="p-5"><div class="skeleton h-10" /></div></template><ul v-if="tickets?.length" class="divide-y"><li v-for="t in tickets" :key="t.id"><button type="button" class="flex w-full items-center gap-3 px-5 py-3 text-start hover:bg-raised" @click="router.visit(`${base}/tickets/${t.id}`)"><span class="grow truncate font-semibold">{{ t.subject }}</span><span class="text-[12.5px] text-faint">{{ t.date }}</span><span class="badge c-rose">{{ t.status }}</span></button></li></ul><Empty v-else icon="chats-circle" color="rose" title="تیکتی ندارد" /></Deferred>
        </section>
    </div>
</template>
