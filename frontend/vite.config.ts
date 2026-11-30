import { fileURLToPath, URL } from 'node:url'

import tailwindcss from '@tailwindcss/vite'
import vue from '@vitejs/plugin-vue'
import { defineConfig } from 'vite'
import vueDevTools from 'vite-plugin-vue-devtools'

// Laravel serves the built app from public/app (routes/web.php). In development the Vite server forwards the API,
// Fortify (/auth) and Sanctum to Herd, so the session cookie stays same-origin.
const backend = process.env.BACKEND_URL ?? 'http://cloud-platform.test'
const proxy = { target: backend, changeOrigin: true }

export default defineConfig(({ command }) => ({
  base: command === 'build' ? '/app/' : '/',
  plugins: [vue(), tailwindcss(), vueDevTools()],
  resolve: {
    alias: { '@': fileURLToPath(new URL('./src', import.meta.url)) },
  },
  build: { outDir: '../public/app', emptyOutDir: true },
  server: {
    port: 5173,
    strictPort: true,
    proxy: { '/api': proxy, '/auth': proxy, '/sanctum': proxy },
  },
}))
