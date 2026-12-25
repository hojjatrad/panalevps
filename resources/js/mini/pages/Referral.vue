<script setup>
import { onMounted, ref } from 'vue'
import { get } from '../api'
import Icon from '../components/Icon.vue'
import { fa, money, short } from '../format'
import { copy } from '../store'
import { tg } from '../tg'

const data = ref(null)
const failed = ref('')
onMounted(async () => { try { data.value = await get('/referral') } catch (error) { failed.value = error.message } })
</script>

<template>
    <div class="space-y-4 p-4">
        <p v-if="failed" class="card p-6 text-center text-soft">{{ failed }}</p>
        <div v-else-if="!data" class="skeleton h-72 !rounded-[26px]" />
        <template v-else>
            <section class="hero text-center"><p class="text-[44px] leading-none">🎁</p><h1 class="mt-3 text-[20px] font-extrabold">دعوت از دوستان</h1><p class="mx-auto mt-2 max-w-xs text-[14px] leading-7 opacity-90">{{ fa(data.percent) }}٪ از {{ data.first_only ? 'اولین خرید' : 'هر خرید' }} دوستانتان به کیف پول شما می‌آید.<template v-if="data.join_bonus"> برای هر عضو تازه هم {{ money(data.join_bonus) }} می‌گیرید.</template></p></section>
            <dl class="card grid grid-cols-3 divide-x divide-line py-4 text-center"><div><dt class="text-[12.5px] text-faint">دعوت‌شده</dt><dd class="text-[18px] font-extrabold">{{ fa(data.invited) }}</dd></div><div><dt class="text-[12.5px] text-faint">خریدار</dt><dd class="text-[18px] font-extrabold">{{ fa(data.buyers) }}</dd></div><div><dt class="text-[12.5px] text-faint">درآمد</dt><dd class="text-[18px] font-extrabold">{{ short(data.earned) }}</dd></div></dl>
            <button type="button" class="card ltr flex w-full items-center gap-3 p-4 text-[14px]" @click="copy(data.link, 'لینک دعوت کپی شد')"><span class="min-w-0 flex-1 truncate text-left">{{ data.link }}</span><Icon name="copy" size="19" class="text-primary" /></button>
            <div class="action-bar"><button type="button" class="big big-primary" @click="tg.share(data.link, data.share_text)"><Icon name="paper-plane-tilt" size="21" /> فرستادن برای دوستان</button></div>
        </template>
    </div>
</template>
