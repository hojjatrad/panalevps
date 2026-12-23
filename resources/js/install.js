import { createApp } from 'vue'
import Install from './install/Install.vue'

createApp(Install, { boot: window.INSTALL }).mount('#install')
