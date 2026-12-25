import tailwindcss from '@tailwindcss/vite'
import vue from '@vitejs/plugin-vue'
import laravel from 'laravel-vite-plugin'
import { defineConfig } from 'vite'

export default defineConfig({
    plugins: [
        laravel({ input: ['resources/css/app.css', 'resources/js/app.js', 'resources/js/install.js', 'resources/js/mini.js'], buildDirectory: 'assets', refresh: ['app/**', 'lang/**', 'resources/views/**'] }),
        vue({ template: { transformAssetUrls: { base: null, includeAbsolute: false } } }),
        tailwindcss(),
    ],
    build: { chunkSizeWarningLimit: 700 },
    server: { host: '0.0.0.0', allowedHosts: true },
})
