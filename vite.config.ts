import { wayfinder } from '@laravel/vite-plugin-wayfinder';
import babel from '@rolldown/plugin-babel';
import tailwindcss from '@tailwindcss/vite';
import react, { reactCompilerPreset } from '@vitejs/plugin-react';
import laravel from 'laravel-vite-plugin';
import { defineConfig, loadEnv } from 'vite';

// Wayfinder reads the cached routes when they exist, and during an update those are still the previous version's.
// Point its artisan process at a file that is never written, so it always reads the route files.
process.env.APP_ROUTES_CACHE = 'bootstrap/cache/routes-wayfinder.php';

export default defineConfig(({ mode }) => {
    const port = Number(loadEnv(mode, process.cwd(), '').VITE_PORT) || undefined;

    return {
        server: port ? { port, strictPort: true } : undefined,
        resolve: {
            // Installed packages may be symlinked from outside the project; keeping their vendor/ path lets their imports resolve from this project's node_modules
            preserveSymlinks: true,
        },
        plugins: [
            laravel({
                input: ['resources/css/app.css', 'resources/js/app.tsx'],
                ssr: 'resources/js/ssr.tsx',
                refresh: true
            }),
            react(),
            babel({
                presets: [reactCompilerPreset()]
            }),
            tailwindcss(),
            wayfinder({
                formVariants: true
            })
        ]
    };
});
