import { Button, Card, Input, PageContentBlock, PageHeading, PanelLink, Select, Spinner, toast } from '@pterodactyl/sdk';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useDeferredValue, useEffect, useState } from 'react';
import { Address } from './Address';
import { Place, useApi, type Conflict, type Does, type OwnerAbout, type Series } from './api';
import { Bar, toneOf, useLook } from './Calendar';
import { Hours } from './Hours';
import { OwnerWorks } from './OwnerWorks';
import { conflict, does, nameOf } from './phrases';
import { Tabs } from './Tabs';
import { ago, clock, exactly, list, moment, shift } from './time';
import { Dot, Field, Pages, Pending, Wrong } from './ui';
import { Month } from './Views';
import { useWords } from './words';
import { useZone, ZoneField } from './Zone';

const place = { at: '/api/admin/extensions/planner', id: '' };

export default function Owner() {
    const { t, silent, dir } = useWords();
    if (silent) return <div className='plnr-waiting'><Spinner /></div>;
    return (
        <Place value={place}>
            <PageContentBlock title={t('title')}>
                <div dir={dir} className='plnr-page'>
                    <PageHeading title={t('title')} description={t('about_admin')} />
                    <Parts />
                </div>
            </PageContentBlock>
        </Place>
    );
}

function Parts() {
    const { t } = useWords();
    const api = useApi();
    const [zone, setZone] = useZone();
    const { data, error, refetch } = useQuery({ queryKey: api.key('about'), queryFn: () => api.get<OwnerAbout>('/about'), staleTime: 60_000 });
    if (!data) return <Pending error={error} again={() => void refetch()} />;
    return (
        <Tabs
            label={t('title')}
            tabs={[
                { id: 'calendar', show: true, view: () => <Everything about={data} zone={zone} onZone={setZone} /> },
                { id: 'hours', show: true, view: () => <Hours about={data} zone={zone} /> },
                { id: 'works', show: true, view: () => <OwnerWorks about={data} zone={zone} /> },
                { id: 'troubles', show: true, view: () => <Troubles zone={zone} /> },
            ]}
        />
    );
}

type Row = Series & { key: string; at: number; skipped: boolean; held: boolean; server_name: string | null; server_id: string | null; node: number | null };

/** The page of a server, where its schedules can be changed. */
export const ServerLink = ({ id, name, part }: { id: string | null | undefined; name: string | null | undefined; part?: string }) =>
    id ? <PanelLink className='plnr-word' destination={{ extension: 'planner', screen: 'main', params: { id }, hash: part ? `part=${part}` : undefined }}><bdi>{name}</bdi></PanelLink> : <bdi>{name ?? ''}</bdi>;

function Everything({ about, zone, onZone }: { about: OwnerAbout; zone: string; onZone: (zone: string) => void }) {
    const { t, locale } = useWords();
    const api = useApi();
    const [now] = useState(() => Date.now() / 1000);
    const at = useLook(zone, now);
    const [node, setNode] = useState(0);
    const [what, setWhat] = useState('');
    const [search, setSearch] = useState('');
    const wanted = useDeferredValue(search);
    const [page, setPage] = useState(1);
    const [link, setLink] = useState(false);
    const look = at.look === 'month' || at.look === 'week' ? 'month' : 'list';
    const filter = { zone, ...(node ? { node } : {}), ...(what ? { does: what } : {}) };
    const [from, to] = look === 'month' ? [at.from, at.to] : [at.from, moment(shift(at.first, at.look === 'day' ? 1 : 14), zone)];
    useEffect(() => setPage(1), [from, to, node, what, wanted]);
    const month = useQuery({ queryKey: api.key('month', from, to, filter), queryFn: () => api.get<{ days: Record<string, Partial<Record<Does, number>>>; ran: Record<string, Record<string, number>> }>('/month', { from, to, ...filter }), enabled: look === 'month', placeholderData: (before) => before });
    const day = useQuery({ queryKey: api.key('day', from, to, filter, wanted, page), queryFn: () => api.get<{ count: number; often: number; page: number; pages: number; entries: Row[] }>('/day', { from, to, ...filter, search: wanted, page }), enabled: look === 'list', placeholderData: (before) => before });
    const asked = look === 'month' ? month : day;
    const cell = (date: string) => {
        const [counts, ran] = [month.data?.days[date], month.data?.ran[date]];
        return (
            <div className='plnr-counts'>
                {Object.entries(counts ?? {}).sort(([, a], [, b]) => b - a).map(([kind, count]) => <span key={kind}><Dot tone={toneOf({ does: kind as Does })} /> <span className='plnr-counts-word'>{does(t, kind)}</span> <b>{count}</b></span>)}
                {!!ran?.failed && <span><Dot tone='bad' /> <span className='plnr-counts-word'>{t('run.failed')}</span> <b>{ran.failed}</b></span>}
            </div>
        );
    };
    return (
        <div className='plnr-page'>
            <Card>
                <div className='plnr-form' aria-busy={asked.isPlaceholderData}>
                    <Bar at={at} />
                    <div className='plnr-fields'>
                        <Field label={t('owner.node')}>{(id) => <Select id={id} value={node} options={[{ value: 0, label: t('owner.nodes') }, ...about.nodes.map((one) => ({ value: one.id, label: one.name }))]} onChange={(next) => setNode(Number(next))} />}</Field>
                        <Field label={t('owner.kind')}>{(id) => <Select id={id} value={what} options={[{ value: '', label: t('owner.kinds') }, ...(['backup', 'restart', 'stop', 'start', 'command', 'wipe', 'update', 'work'] as const).map((value) => ({ value, label: does(t, value) }))]} onChange={(next) => setWhat(String(next))} />}</Field>
                        {look === 'list' && <Field label={t('owner.search')}>{(id) => <Input id={id} type='search' maxLength={100} value={search} onChange={(event) => setSearch(event.target.value)} />}</Field>}
                    </div>
                    {!asked.data ? <Pending error={asked.error} again={() => void asked.refetch()} /> : look === 'month' ? (
                        <Month days={new Map()} zone={zone} today={at.today} month={at.day} week={at.look === 'week' ? at.first : undefined} onDay={(date) => at.go({ look: 'day', day: date === at.today ? '' : date })} cell={cell} />
                    ) : (
                        <>
                            <p className='plnr-quiet plnr-numbers'>{t('owner.count', { count: day.data!.count })}{day.data!.often ? ` ${t('owner.often', { count: day.data!.often })}` : ''}</p>
                            {day.data!.entries.length ? (
                                <ul className='plnr-rows'>
                                    {day.data!.entries.map((one) => (
                                        <li key={`${one.key}${one.at}`} className='plnr-line' data-out={one.skipped || one.held || undefined}>
                                            <span className='plnr-numbers'>{at.look === 'day' ? clock(one.at, zone) : exactly(one.at, locale, zone)}</span>
                                            <span className='plnr-line-text'><Dot tone={toneOf(one)} /> {nameOf(t, one)} <span className='plnr-quiet'>{list(one.steps.map((step) => does(t, step)), locale)}{one.held ? `, ${t('calendar.held')}` : one.skipped ? `, ${t('calendar.out')}` : ''}</span></span>
                                            <ServerLink id={one.server_id} name={one.server_name} />
                                        </li>
                                    ))}
                                </ul>
                            ) : <p className='plnr-none'>{t('calendar.nothing')}</p>}
                            <Pages page={page} pages={day.data!.pages} onPage={setPage} />
                        </>
                    )}
                    <div className='plnr-under'>
                        <div className='plnr-zone'><ZoneField zone={zone} onZone={onZone} /></div>
                        {about.links && <Button isSecondary color='grey' onClick={() => setLink(true)}>{t('address.word')}</Button>}
                    </div>
                </div>
            </Card>
            <Clashes zone={zone} node={node} />
            <Address open={link} onClose={() => setLink(false)} />
        </div>
    );
}

function Clashes({ zone, node }: { zone: string; node: number }) {
    const { t, locale } = useWords();
    const api = useApi();
    const [page, setPage] = useState(1);
    useEffect(() => setPage(1), [node]);
    const { data, error, refetch } = useQuery({ queryKey: api.key('conflicts', node, page), queryFn: () => api.get<{ count: number; pages: number; conflicts: Conflict[] }>('/conflicts', { page, ...(node ? { node } : {}) }), placeholderData: (before) => before });
    return (
        <Card title={t('conflict.title')}>
            {!data ? <Pending error={error} again={() => void refetch()} /> : !data.count ? <p className='plnr-none'>{t('conflict.nothing')}</p> : (
                <div className='plnr-form'>
                    <p className='plnr-quiet'>{t('conflict.week', { count: data.count })}</p>
                    <ul className='plnr-rows'>
                        {data.conflicts.map((one, n) => (
                            <li key={n} className='plnr-row'>
                                <div className='plnr-row-text'>
                                    <p><ServerLink id={one.server_id} name={one.server_name} /></p>
                                    <p className='plnr-sentence'>{conflict(t, one.first, one.second, (at) => clock(at, zone))}</p>
                                    <p className='plnr-quiet'>{t(one.times > 1 ? 'conflict.next_of' : 'conflict.next', { when: exactly(one.second.at, locale, zone), count: one.times, days: 7 })}</p>
                                </div>
                            </li>
                        ))}
                    </ul>
                    <Pages page={page} pages={data.pages} onPage={setPage} />
                </div>
            )}
        </Card>
    );
}

interface Trouble { standing: { id: number; name: string; server_name: string; server_id: string; trouble: 'stuck' | 'late'; since: number }[]; failed: { id: number; name: string; note: string | null; detail: string | null; began_at: number; server_name: string; server_id: string }[] }

function Troubles({ zone }: { zone: string }) {
    const { t, locale } = useWords();
    const api = useApi();
    const client = useQueryClient();
    const { data, error, refetch } = useQuery({ queryKey: api.key('troubles'), queryFn: () => api.get<Trouble>('/troubles'), refetchInterval: 60_000 });
    const free = useMutation({ mutationFn: (schedules: number[]) => api.post<{ released: number }>('/release', { schedules }), onSuccess: ({ released }) => toast.success(t('troubles.freed', { count: released })), onSettled: () => client.invalidateQueries({ queryKey: api.key('troubles') }) });
    if (!data) return <Pending error={error} again={() => void refetch()} />;
    const stuck = data.standing.filter((one) => one.trouble === 'stuck').map((one) => one.id);
    return (
        <div className='plnr-page'>
            <Card title={t('troubles.title')}>
                <div className='plnr-form'>
                    <p className='plnr-quiet'>{t('troubles.about')}</p>
                    <Wrong error={free.error} />
                    {stuck.length > 1 && <div className='plnr-acts'><Button isSecondary color='grey' isLoading={free.isPending} onClick={() => free.mutate(stuck)}>{t('troubles.all')}</Button></div>}
                    {data.standing.length ? (
                        <ul className='plnr-rows'>
                            {data.standing.map((one) => (
                                <li key={one.id} className='plnr-row'>
                                    <div className='plnr-row-text'>
                                        <h3 className='plnr-row-name'><bdi>{one.name}</bdi></h3>
                                        <p><ServerLink id={one.server_id} name={one.server_name} part='schedules' /></p>
                                        <p className='plnr-stopped'><Dot tone='bad' /> {t(`schedules.${one.trouble}`)} {t('troubles.since', { when: ago(one.since, locale) })}</p>
                                    </div>
                                    {one.trouble === 'stuck' && <Button isSecondary color='grey' disabled={free.isPending} onClick={() => free.mutate([one.id])}>{t('schedules.release')}</Button>}
                                </li>
                            ))}
                        </ul>
                    ) : <p className='plnr-none'>{t('troubles.none')}</p>}
                </div>
            </Card>
            <Card title={t('troubles.failed')}>
                {data.failed.length ? (
                    <ul className='plnr-rows'>
                        {data.failed.map((one) => (
                            <li key={one.id} className='plnr-row'>
                                <div className='plnr-row-text'>
                                    <h3 className='plnr-row-name'><bdi>{one.name}</bdi></h3>
                                    <p><ServerLink id={one.server_id} name={one.server_name} part='past' /> <span className='plnr-quiet'>{exactly(one.began_at, locale, zone)}</span></p>
                                    <p className='plnr-stopped'><Dot tone='bad' /> {one.note ? t(`notes.${one.note}`) : t('run.failed')} {one.detail && !/^\d+$/.test(one.detail) && <bdi>{one.detail}</bdi>}</p>
                                </div>
                            </li>
                        ))}
                    </ul>
                ) : <p className='plnr-none'>{t('troubles.no_failed')}</p>}
            </Card>
        </div>
    );
}
