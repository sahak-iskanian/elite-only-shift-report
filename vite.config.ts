/// <reference types="vitest/config" />
import tailwindcss from '@tailwindcss/vite';
import react from '@vitejs/plugin-react';
import laravel from 'laravel-vite-plugin';
import { defineConfig } from 'vite';

export default defineConfig({
    plugins: [
        // Vitest loads this file in dev-server mode, which the Laravel plugin refuses when CI=true. Tests do not need it.
        process.env.VITEST ? null : laravel({ input: ['resources/css/app.css', 'resources/js/main.tsx'], refresh: true }),
        react(),
        tailwindcss(),
    ],
    test: {
        environment: 'jsdom',
        globals: true,
        setupFiles: ['resources/js/test/setup.ts'],
        include: ['resources/js/**/*.test.{ts,tsx}'],
    },
});
