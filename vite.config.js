import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';

export default defineConfig({
    plugins: [
        laravel({
            input: ['resources/css/app.css', 'resources/js/app.js', 'resources/js/panol-catalog.js', 'resources/js/panol-administration.js', 'resources/js/mobile-pwa.js', 'resources/js/mobile-asset-scanner.js', 'resources/js/mobile-scanner.js'],
            refresh: true,
        }),
    ],
    server: {
        watch: {
            ignored: ['**/storage/framework/views/**'],
        },
    },
});
