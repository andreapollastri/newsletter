import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import react from '@vitejs/plugin-react';
import tailwindcss from '@tailwindcss/vite';
import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';

/**
 * public/build/build.json: the VERSION and the commit the interface was built from. `composer install`
 * (php artisan newsletter:assets --if-outdated) builds again an interface made from other code, and
 * administrators are told about it in the page — an update that skipped `npm run build` is not silent.
 * The commit is found the way the updater finds the installed one.
 */
function buildStamp() {
    const root = import.meta.dirname;
    const read = (file) => {
        try {
            return fs.readFileSync(path.resolve(root, file), 'utf8').trim();
        } catch {
            return '';
        }
    };
    const commit = () => {
        if (fs.existsSync(path.resolve(root, '.git'))) {
            try {
                return execFileSync('git', ['rev-parse', 'HEAD'], { cwd: root, encoding: 'utf8', stdio: ['ignore', 'pipe', 'ignore'] }).trim() || null;
            } catch {
                return null;
            }
        }

        // .app-commit: a release the updater made; REVISION: one Deployer made
        return ['.app-commit', 'REVISION'].map(read).find((sha) => /^[0-9a-f]{40}$/.test(sha)) ?? null;
    };

    return {
        name: 'newsletter-build-stamp',
        apply: 'build',
        generateBundle() {
            const stamp = { version: read('VERSION') || 'dev', commit: commit(), built_at: new Date().toISOString() };

            this.emitFile({ type: 'asset', fileName: 'build.json', source: JSON.stringify(stamp, null, 4) + '\n' });
        },
    };
}

export default defineConfig({
    plugins: [
        laravel({
            input: ['resources/css/app.css', 'resources/js/app.tsx'],
            refresh: true,
        }),
        react(),
        tailwindcss(),
        buildStamp(),
    ],
    resolve: {
        alias: {
            '@': path.resolve(import.meta.dirname, 'resources/js'),
        },
    },
    build: {
        // The editors are loaded only on the pages that use them.
        chunkSizeWarningLimit: 900,
    },
    server: {
        watch: {
            ignored: ['**/storage/framework/views/**', '**/vendor/**'],
        },
    },
});
