import './styles.css';
import { definePterodactylExtension } from '@pterodactyl/sdk';
import { useOpen } from './plans';

export default definePterodactylExtension({
    setup({ screens }) {
        // The extension Plans may have closed this one on a server. Without Plans it is always open.
        screens.register('main', () => import('./Page'), { visible: ({ server }) => useOpen('planner', server) });
        screens.register('owner', () => import('./Owner'));
    },
});
