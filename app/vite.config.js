import react from '@vitejs/plugin-react';
import laravel from 'laravel-vite-plugin';
import {
    defineConfig
} from 'vite';
import tailwindcss from "@tailwindcss/vite";

export default defineConfig({
    plugins: [
        laravel({
            input: ['resources/css/app.css', 'resources/js/app.tsx'],
            ssr: 'resources/js/ssr.jsx',
            refresh: true,
        }),
        react(),
        tailwindcss(),
    ],
    // In Docker the dev server listens on 0.0.0.0:5173 but your browser reaches it
    // through the host port (VITE_DEV_ORIGIN, e.g. http://localhost:5180).
    server: process.env.VITE_DEV_ORIGIN
        ? {
              origin: process.env.VITE_DEV_ORIGIN,
              cors: true,
              hmr: { host: new URL(process.env.VITE_DEV_ORIGIN).hostname, port: 5173, clientPort: Number(new URL(process.env.VITE_DEV_ORIGIN).port) },
          }
        : undefined,
    esbuild: {
        jsx: 'automatic',
    },
});