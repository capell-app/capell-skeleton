import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import tailwindcss from '@tailwindcss/vite';

// The Capell admin panel loads its Filament theme from public/build/filament
// (AdminPanelProvider::viteTheme), so the theme gets its own production build next to the site's.
// npm run dev keeps one Vite server: two servers would fight over public/hot.
export default defineConfig({
    plugins: [
        laravel({
            input: ['resources/css/filament/admin/theme.css'],
            buildDirectory: 'build/filament',
            refresh: true,
        }),
        tailwindcss(),
    ],
});
