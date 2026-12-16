import vue from '@vitejs/plugin-vue'
import { defineConfig } from 'vitest/config'

export default defineConfig({
  plugins: [vue()],
  cacheDir: process.env.METPOKER_VITE_CACHE,
  server: {
    host: '127.0.0.1',
    strictPort: true,
    proxy: {
      '/api': { target: process.env.METPOKER_HTTP_TARGET ?? 'http://127.0.0.1:8080' },
      '/ws': { target: process.env.METPOKER_WS_TARGET ?? 'ws://127.0.0.1:8790', ws: true },
    },
  },
  test: { include: ['tests/**/*.test.ts'], environment: 'happy-dom' },
})
