import tailwindcss from '@tailwindcss/vite'
import react from '@vitejs/plugin-react'
import { VitePWA } from 'vite-plugin-pwa'
import { defineConfig } from 'vitest/config'

// Dev only: proxy the device API to the Laravel backend so the scanner can use
// its own origin as the server URL (override with VITE_DEV_API=http://host:port).
const devApi = process.env.VITE_DEV_API ?? 'http://localhost:8100'

export default defineConfig({
  server: {
    proxy: { '/api': { target: devApi, changeOrigin: true } },
  },
  plugins: [
    react(),
    tailwindcss(),
    VitePWA({
      registerType: 'autoUpdate',
      // Precache the whole app shell so it opens with zero network.
      workbox: {
        globPatterns: ['**/*.{js,css,html,svg,png,wasm,mp3}'],
        // zxing_reader.wasm is ~1 MB; make sure it is never skipped by the size limit.
        maximumFileSizeToCacheInBytes: 5 * 1024 * 1024,
        // Never cache API calls in the service worker: sync handles offline itself.
        navigateFallbackDenylist: [/^\/api\//],
        navigateFallback: '/index.html',
      },
      manifest: {
        name: 'KOJC EMS Scanner',
        short_name: 'KOJC Scanner',
        description: 'Offline-first gate scanner for KOJC events',
        theme_color: '#0f172a',
        background_color: '#0f172a',
        display: 'standalone',
        orientation: 'portrait',
        start_url: '/',
        icons: [
          { src: '/kjc-icon-192.png', sizes: '192x192', type: 'image/png', purpose: 'any' },
          { src: '/kjc-icon-512.png', sizes: '512x512', type: 'image/png', purpose: 'any' },
          { src: '/kjc-icon-maskable-192.png', sizes: '192x192', type: 'image/png', purpose: 'maskable' },
          { src: '/kjc-icon-maskable-512.png', sizes: '512x512', type: 'image/png', purpose: 'maskable' },
        ],
      },
    }),
  ],
  test: {
    environment: 'jsdom',
    setupFiles: ['fake-indexeddb/auto'],
  },
})
