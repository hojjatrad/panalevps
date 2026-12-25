<script setup>
import { computed } from 'vue'

const props = defineProps({ html: { type: String, default: '' }, bubble: { type: Boolean, default: true } })
const ALLOWED = /^(b|strong|i|em|u|ins|s|strike|del|code|pre|blockquote|a|tg-spoiler|span)$/

// متن از مدیر می‌آید ولی باز هم فقط تگ‌های تلگرام و بدون هیچ ویژگی (attribute) نمایش داده می‌شود
const safe = computed(() => {
    const parsed = new DOMParser().parseFromString(`<div>${props.html}</div>`, 'text/html').body.firstChild
    const walk = (node) => [...node.childNodes].map((child) => {
        if (child.nodeType === 3) return child.textContent.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/\n/g, '<br>')
        const tag = child.nodeName.toLowerCase()
        if (!ALLOWED.test(tag)) return walk(child)
        if (tag === 'tg-spoiler') return `<span class="spoiler">${walk(child)}</span>`
        return `<${tag}${tag === 'a' ? ' class="text-sky-600 dark:text-sky-400"' : ''}>${walk(child)}</${tag}>`
    }).join('')
    return walk(parsed)
})
</script>

<template><div class="tg-text" :class="bubble ? 'inline-block max-w-full rounded-2xl rounded-es-md bg-surface px-3.5 py-2 shadow-sm' : ''" dir="auto" v-html="safe" /></template>

<style>
.tg-text { white-space: normal; word-break: break-word; line-height: 1.8 }
.tg-text code { font-family: ui-monospace, Menlo, monospace; font-size: .92em; background: var(--raised); border-radius: 5px; padding: 0 4px }
.tg-text blockquote { border-inline-start: 3px solid var(--primary); padding-inline-start: 10px; margin: 4px 0; opacity: .9 }
.tg-text .spoiler { background: var(--faint); color: transparent; border-radius: 4px } .tg-text .spoiler:hover { background: none; color: inherit }
</style>
