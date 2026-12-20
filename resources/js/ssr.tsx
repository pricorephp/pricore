import { type ResolvedComponent, createInertiaApp } from '@inertiajs/react';
import createServer from '@inertiajs/react/server';
import { Settings } from 'luxon';
import ReactDOMServer from 'react-dom/server';
import { resolvePage } from './lib/resolve-page';

// Set Luxon default locale to English
Settings.defaultLocale = 'en';

const appName = import.meta.env.VITE_APP_NAME || 'Pricore';

createServer((page) =>
    createInertiaApp({
        page,
        render: ReactDOMServer.renderToString,
        title: (title) => (title ? `${title} - ${appName}` : appName),
        resolve: (name) =>
            resolvePage(
                name,
                import.meta.glob<ResolvedComponent>('./pages/**/*.tsx'),
                import.meta.glob<ResolvedComponent>(
                    '../../vendor/pricorephp/*/resources/js/pages/**/*.tsx',
                ),
            ),
        setup: ({ App, props }) => {
            return <App {...props} />;
        },
    }),
);
