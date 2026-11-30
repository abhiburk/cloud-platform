import './assets/main.css'

import { VueQueryPlugin } from '@tanstack/vue-query'
import { createPinia } from 'pinia'
import { createApp } from 'vue'

import App from './App.vue'
import router from './router'
import { applyTheme } from './themes'

applyTheme()

createApp(App).use(createPinia()).use(router).use(VueQueryPlugin).mount('#app')
