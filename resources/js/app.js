import { createInertiaApp } from '@inertiajs/vue3'
import { createApp, h } from 'vue'
import Guest from './layouts/Guest.vue'
import Panel from './layouts/Panel.vue'

const pages = import.meta.glob('./pages/**/*.vue')

createInertiaApp({
    title: (title) => (title ? `${title} | پنل` : 'پنل مدیریت'),
    resolve: async (name) => {
        const page = (await pages[`./pages/${name}.vue`]()).default
        page.layout ??= name.startsWith('Auth/') || name === 'Error' ? Guest : Panel
        return page
    },
    setup: ({ el, App, props, plugin }) => createApp({ render: () => h(App, props) }).use(plugin).mount(el),
    progress: { color: 'var(--primary)', delay: 150 },
})
