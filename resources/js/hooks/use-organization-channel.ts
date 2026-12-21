import {
    listenForOrganizationUpdates,
    type Subscription,
} from '@/lib/organization-updates';
import { router } from '@inertiajs/react';
import { useEffect, useRef } from 'react';

export function useOrganizationChannel(
    organizationUuid: string,
    { page, uuid, onScanComplete }: Subscription = { page: 'dashboard' },
) {
    const subscribed = useRef(false);

    useEffect(() => {
        if (!document.head.querySelector('meta[name="reverb-key"]')) return;

        let disposed = false;
        let leave: (() => void) | undefined;

        // Dynamic imports share the module's single Echo connection. The page
        // may already have unmounted by the time the client is available.
        import('@/echo')
            .then(() => {
                const echo = window.Echo;
                if (disposed || !echo) return;
                const name = `organization.${organizationUuid}`;
                const channel = echo.private(name);
                channel.subscribed(() => {
                    if (!disposed) subscribed.current = true;
                });

                const cancel = listenForOrganizationUpdates(
                    channel,
                    { page, uuid, onScanComplete },
                    (only, onFinish) =>
                        router.reload({ only, preserveErrors: true, onFinish }),
                );

                leave = () => {
                    cancel();
                    echo.leave(name);
                };
            })
            .catch((error) =>
                console.error(
                    'Unable to subscribe to organization updates',
                    error,
                ),
            );

        return () => {
            disposed = true;
            subscribed.current = false;
            leave?.();
        };
    }, [organizationUuid, page, uuid, onScanComplete]);

    return subscribed;
}
