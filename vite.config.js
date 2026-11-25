import vue from '@vitejs/plugin-vue';
import laravel from 'laravel-vite-plugin';
import { defineConfig } from 'vite';
import { nativephpHotFile, nativephpMobile } from './vendor/nativephp/mobile/resources/js/vite-plugin.js';

// nativephpMobile() and nativephpHotFile() only change anything when Vite runs with
// --mode=android or --mode=ios; plain `npm run dev` / `npm run build` behave as before.
export default defineConfig({
    plugins: [
        laravel({
            input: 'resources/js/app.ts',
            refresh: true,
            hotFile: nativephpHotFile(),
        }),
        vue({
            template: {
                transformAssetUrls: {
                    base: null,
                    includeAbsolute: false,
                },
            },
        }),
        nativephpMobile(),
    ],
});
