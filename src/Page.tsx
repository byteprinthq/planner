import { PageHeading, ServerContentBlock, Spinner, useCurrentServerRequired } from '@pterodactyl/sdk';
import { useQuery } from '@tanstack/react-query';
import { useMemo } from 'react';
import { Place, useApi, type About } from './api';
import { Calendar } from './Calendar';
import { Past } from './Past';
import { Schedules } from './Schedules';
import { Tabs } from './Tabs';
import { Pending } from './ui';
import { useWords } from './words';
import { Works } from './Works';
import { useZone } from './Zone';

export default function Page() {
    const { t, silent, dir } = useWords();
    const { uuid } = useCurrentServerRequired().attributes;
    const place = useMemo(() => ({ at: `/api/client/servers/${uuid}/extensions/planner`, id: uuid.slice(0, 8) }), [uuid]);
    // On a slow panel the words take a while. The sign says that something comes.
    if (silent) return <div className='plnr-waiting'><Spinner /></div>;
    return (
        <Place value={place}>
            <ServerContentBlock title={t('title')}>
                <div dir={dir} className='plnr-page'>
                    <PageHeading title={t('title')} description={t('about')} />
                    <Parts />
                </div>
            </ServerContentBlock>
        </Place>
    );
}

function Parts() {
    const { t } = useWords();
    const api = useApi();
    const [zone, setZone] = useZone();
    const { data, error, refetch } = useQuery({ queryKey: api.key('about'), queryFn: () => api.get<About>('/'), staleTime: 60_000 });
    if (!data) return <Pending error={error} again={() => void refetch()} />;
    const reads = data.rights.includes('schedule.read');
    return (
        <Tabs
            label={t('title')}
            tabs={[
                { id: 'calendar', show: true, view: () => <Calendar about={data} zone={zone} onZone={setZone} /> },
                { id: 'schedules', show: reads, view: () => <Schedules about={data} zone={zone} /> },
                { id: 'works', show: true, view: () => <Works about={data} zone={zone} /> },
                { id: 'past', show: reads, view: () => <Past about={data} zone={zone} /> },
            ]}
        />
    );
}
