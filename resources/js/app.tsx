import '@fontsource-variable/figtree/wght.css';
import '../css/app.css';
import './bootstrap';

import { createInertiaApp } from '@inertiajs/react';
import { resolvePageComponent } from 'laravel-vite-plugin/inertia-helpers';
import { createRoot } from 'react-dom/client';
import PeakTrafficBoundary from '@/Components/PeakTrafficBoundary';
import type { PeakTrafficPolicy } from '@/Lib/PeakTraffic';
import { supportsExamPackets } from '@/Lib/ExamPackets';
import { router } from '@inertiajs/react';

router.on('before', event => {
    if (supportsExamPackets() && event.detail.visit.headers['X-TOA-Packet'] === undefined) event.detail.visit.headers['X-TOA-Packet'] = '1';
});

const appName = import.meta.env.VITE_APP_NAME || 'TOA';

createInertiaApp({
    title: (title) => `${title} - ${appName}`,
    resolve: (name) =>
        resolvePageComponent(
            `./Pages/${name}.tsx`,
            import.meta.glob('./Pages/**/*.tsx'),
        ),
    setup({ el, App, props }) {
        const root = createRoot(el);

        root.render(
            <PeakTrafficBoundary initialPolicy={(props.initialPage.props.peakTrafficPolicy as PeakTrafficPolicy | null) ?? null}>
                <App {...props} />
            </PeakTrafficBoundary>,
        );
    },
    progress: {
        color: '#4B5563',
    },
});
