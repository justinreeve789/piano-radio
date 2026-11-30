import { cpSync } from 'node:fs';
import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import vue from '@vitejs/plugin-vue';

// Images and fonts are referenced by plain URLs (/images/..., /fonts/...) from Blade, PHP and
// CSS, so they're copied into public/ as they are, like Laravel Mix's copyDirectory() did.
function copyStaticAssets() {
    const copy = () => {
        cpSync('resources/fonts', 'public/fonts', { recursive: true });
        cpSync('resources/images', 'public/images', { recursive: true });
    };
    return {
        name: 'copy-static-assets',
        buildStart: copy,
    };
}

export default defineConfig({
    plugins: [
        laravel({
            input: [
                'resources/js/app.js',
                'resources/sass/app.scss',
                'resources/sass/mobile.scss',
                'resources/sass/settings_christian.scss',
                'resources/sass/settings_christmaspiano.scss',
                'resources/sass/settings_epicmusic.scss',
                'resources/sass/settings_metal.scss',
                'resources/sass/settings_piano.scss',
                'resources/sass/site.scss',
                'resources/sass/artist.scss',
                'resources/sass/home.scss',
            ],
            refresh: true,
        }),
        vue({
            template: {
                transformAssetUrls: {
                    base: null,
                    includeAbsolute: false,
                },
            },
        }),
        copyStaticAssets(),
    ],
    css: {
        preprocessorOptions: {
            scss: {
                // The stylesheets still use @import and the global colour functions.
                silenceDeprecations: ['import', 'global-builtin', 'color-functions'],
            },
        },
    },
});
