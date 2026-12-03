import path from 'node:path';
import { defineConfig } from 'vitest/config';

// Unit tests need the `@` alias only: the Laravel plugin of vite.config.js is for serving and
// building the application, and refuses to start on a CI machine.
export default defineConfig({
    resolve: {
        alias: {
            '@': path.resolve(import.meta.dirname, 'resources/js'),
        },
    },
    test: {
        include: ['resources/js/**/*.test.{ts,tsx}'],
    },
});
