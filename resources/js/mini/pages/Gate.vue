<script setup>
import { computed } from 'vue'
import Icon from '../components/Icon.vue'
import { boot, state } from '../store'
import { tg } from '../tg'

const gate = computed(() => state.gate)
const icon = computed(() => ({ join_required: 'megaphone', phone_required: 'phone', captcha_required: 'robot', blocked: 'prohibit', maintenance: 'wrench', offline: 'plugs' })[gate.value.code] ?? 'lock-key')
const title = computed(() => ({ join_required: 'اول عضو کانال شوید', phone_required: 'شماره تلفن لازم است', captcha_required: 'یک تأیید کوتاه', blocked: 'حساب شما بسته است', maintenance: 'در حال به‌روزرسانی هستیم', offline: 'اتصال برقرار نشد', outside: state.config.brand, bad_init_data: 'دوباره باز کنید' })[gate.value.code] ?? 'مشکلی پیش آمد')
const bot = window.MINI.botUrl
</script>

<template>
    <div class="grid min-h-dvh place-items-center p-6 text-center">
        <div class="w-full max-w-sm">
            <img v-if="state.config.logo" :src="state.config.logo" alt="" class="mx-auto mb-5 size-20 rounded-[24px] object-cover">
            <span v-else class="mx-auto mb-5 grid size-20 place-items-center rounded-[24px] text-white" :style="{ background: state.config.color }"><Icon :name="icon" size="42" /></span>
            <h1 class="text-[20px] font-bold">{{ title }}</h1>
            <p class="mt-2 text-[14.5px] leading-7 text-soft">{{ gate.message }}</p>
            <div class="mt-6 flex flex-col gap-2.5">
                <button v-for="c in gate.channels" :key="c.url" type="button" class="big big-plain justify-between px-5" @click="tg.open(c.url)"><span class="truncate">{{ c.title }}</span><Icon name="caret-left" size="15" class="text-faint" /></button>
                <button v-if="gate.code === 'join_required'" type="button" class="big big-primary" @click="boot(true)"><Icon name="check" size="18" /> عضو شدم</button>
                <button v-else-if="gate.url" type="button" class="big big-primary" @click="tg.open(gate.url); tg.close()">رفتن به ربات</button>
                <button v-else-if="gate.code === 'outside'" type="button" class="big big-primary" @click="tg.open(bot)"><Icon name="telegram-logo" size="20" /> باز کردن ربات</button>
                <button v-else type="button" class="big big-primary" @click="boot()"><Icon name="arrow-clockwise" size="18" /> دوباره امتحان کن</button>
            </div>
        </div>
    </div>
</template>
