import { usePanelLocation, usePanelNavigate } from '@pterodactyl/sdk';
import { useCallback } from 'react';

const read = () => new URLSearchParams(location.hash.slice(1));

/**
 * What is open on this page, kept in its address ("#part=schedules&open=12"): a link, a reload and the browser's back button lead there.
 * `go({open: '12'})` is a step the back button takes back; with `true` it takes the place of the step before.
 */
export function useAddress(): readonly [(key: string) => string, (to: Record<string, string>, instead?: boolean) => void] {
    // The panel's location tells when the address changed, and only after a question about unsaved changes was answered.
    const { pathname } = usePanelLocation();
    const navigate = usePanelNavigate();
    const go = useCallback(
        (to: Record<string, string>, instead = false) => {
            const all = read();
            const before = all.toString();
            for (const [key, value] of Object.entries(to)) value ? all.set(key, value) : all.delete(key);
            if (all.toString() === before) return;
            // Without the panel's fade between pages: it holds the whole page for a moment.
            void navigate({ to: pathname, search: Object.fromEntries(new URLSearchParams(location.search)), hash: all.toString(), replace: instead, resetScroll: false, viewTransition: false } as Parameters<typeof navigate>[0]);
        },
        [navigate, pathname],
    );
    return [(key) => read().get(key) ?? '', go];
}
