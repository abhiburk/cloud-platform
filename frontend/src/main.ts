import './assets/main.css'

import { VueQueryPlugin } from '@tanstack/vue-query'
import { createPinia } from 'pinia'
import { createApp } from 'vue'

import App from './App.vue'
import router from './router'
import { installStaleBuildRecovery } from './lib/staleBuild'
import { useSite } from './stores/site'
import { applyTheme } from './themes'

installStaleBuildRecovery()

const app = createApp(App).use(createPinia())
// Branding and the chosen theme come first, so nothing renders with the wrong name or look.
const site = useSite()
await site.load()
applyTheme(site.brand.theme)
app.use(router).use(VueQueryPlugin).mount('#app')
