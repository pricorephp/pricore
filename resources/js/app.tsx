import '../css/app.css';
import './echo';

import {
    type ResolvedComponent,
    createInertiaApp,
    router,
} from '@inertiajs/react';
import { Settings } from 'luxon';
import { StrictMode } from 'react';
import { createRoot } from 'react-dom/client';
import { Toaster } from './components/toaster';
import { initializeTheme } from './hooks/use-appearance';
import { toast } from './hooks/use-toast';
import { resolvePage } from './lib/resolve-page';
import type { SharedData } from './types';

// Set Luxon default locale to English
Settings.defaultLocale = 'en';

const appName = import.meta.env.VITE_APP_NAME || 'Pricore';

type AnalyticsPayload = {
    event: string;
    method?: string;
};

const trackAnalytics = (payload?: AnalyticsPayload | null) => {
    if (!payload) return;

    const analyticsWindow = window as Window & {
        gtag?: (...args: unknown[]) => void;
    };

    analyticsWindow.gtag?.(
        'event',
        payload.event,
        payload.method ? { method: payload.method } : undefined,
    );
};

// Handle flash messages via router events
let previousFlash: SharedData['flash'] = null;

router.on('success', (event) => {
    const props = event.detail.page.props as unknown as SharedData;
    const flash = props.flash;

    trackAnalytics(props.analytics as AnalyticsPayload | null | undefined);

    // Only show toast if flash message is new
    if (flash?.status && flash.status !== previousFlash?.status) {
        toast({
            title: 'Success',
            description: flash.status,
            variant: 'success',
        });
    }

    if (flash?.error && flash.error !== previousFlash?.error) {
        toast({
            title: 'Error',
            description: flash.error,
            variant: 'destructive',
        });
    }

    previousFlash = flash;
});

createInertiaApp({
    title: (title) => (title ? `${title} - ${appName}` : appName),
    resolve: (name) =>
        resolvePage(
            name,
            import.meta.glob<ResolvedComponent>('./pages/**/*.tsx'),
            import.meta.glob<ResolvedComponent>(
                '../../vendor/pricorephp/*/resources/js/pages/**/*.tsx',
            ),
        ),
    setup({ el, App, props }) {
        const root = createRoot(el);

        trackAnalytics(
            props.initialPage.props.analytics as
                AnalyticsPayload | null | undefined,
        );

        root.render(
            <StrictMode>
                <App {...props} />
                <Toaster />
            </StrictMode>,
        );
    },
    progress: {
        color: '#4B5563',
    },
});

// This will set light / dark mode on load...
initializeTheme();
