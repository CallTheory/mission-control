import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import tailwindcss from '@tailwindcss/vite';


export default defineConfig({
    /* WSL */
    server: {
        hmr: {
            host: 'localhost',
        },
    },
    plugins: [
        laravel({
            input: [
                'resources/css/app.css',
                'resources/js/app.js',
                'resources/scss/diff-table.scss',
                // Loaded only on the map region editor, so Leaflet stays out of
                // every other page.
                'resources/js/region-map.js'
            ],
            refresh: true, // hot refresh
        }),
        tailwindcss()
    ],
});
