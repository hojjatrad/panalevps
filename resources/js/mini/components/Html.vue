<script setup>
import { computed } from 'vue'
import { tg } from '../tg'

// متن آموزش‌ها و توضیح درگاه را مدیر می‌نویسد؛ فقط تگ‌های تلگرام و لینک‌های وب پذیرفته می‌شوند
const props = defineProps({ html: { type: String, default: '' } })
const ALLOWED = /^(b|strong|i|em|u|ins|s|strike|del|code|pre|blockquote|a)$/
const escape = (text) => text.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;')
const safe = computed(() => {
    const walk = (node) => [...node.childNodes].map((child) => {
        if (child.nodeType === 3) return escape(child.textContent).replace(/\n/g, '<br>')
        const tag = child.nodeName.toLowerCase()
        if (tag === 'br') return '<br>'
        if (!ALLOWED.test(tag)) return walk(child)
        const href = tag === 'a' ? child.getAttribute('href') ?? '' : ''
        return `<${tag}${/^(https?:|tg:)\/\//i.test(href) ? ` href="${escape(href)}"` : ''}>${walk(child)}</${tag}>`
    }).join('')
    return walk(new DOMParser().parseFromString(props.html, 'text/html').body)
})
function follow(event) {
    const link = event.target.closest('a[href]')
    if (!link) return
    event.preventDefault()
    tg.open(link.href)
}
</script>

<template><div class="mini-html" dir="auto" @click="follow" v-html="safe" /></template>
