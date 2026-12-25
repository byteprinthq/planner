import { Button, Card, Input, Select, toast } from '@pterodactyl/sdk';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useState } from 'react';
import { useApi, type At, type OwnerAbout } from './api';
import { when } from './phrases';
import { ago, dayOf, saysDay, shift, row } from './time';
import { Ask, Dot, Field, Pages, Pending, Picks, Wrong } from './ui';
import { useWords } from './words';

interface Load { begin: number; full: number; nodes: { id: number; hours: Record<number, number> }[] }
interface Spread {
    id: number; by: string; wish: { does: string[]; zone: string; from: string; to: string; nodes: number[] }; sums: { looked: number; peaks: { node: number; before: number; after: number }[] };
    status: 'preview' | 'moving' | 'done' | 'back' | 'undone'; made: number; counts: Record<string, number>; page?: number; pages?: number;
    moves?: { id: number; name: string; server_name: string | null; node: number; was: At; now: At; status: string }[];
}

/** How full the hours are, machine by machine, and a way to spread what is heavy. */
export function Hours({ about, zone }: { about: OwnerAbout; zone: string }) {
    const { t, locale } = useWords();
    const api = useApi();
    const { data, error, refetch } = useQuery({ queryKey: api.key('hours', zone), queryFn: () => api.get<Load>('/hours', { zone }) });
    if (!data) return <Pending error={error} again={() => void refetch()} />;
    const today = dayOf(data.begin, zone);
    const names = new Map(about.nodes.map((one) => [one.id, one.name]));
    const nodes = data.nodes.map((node) => ({ ...node, most: Math.max(0, ...Object.values(node.hours)) })).sort((a, b) => b.most - a.most);
    return (
        <div className='plnr-page'>
            <Card title={t('hours.title')}>
                <div className='plnr-form'>
                    <p className='plnr-quiet'>{t('hours.about', { full: data.full })}</p>
                    {nodes.length ? nodes.map((node) => <Week key={node.id} name={names.get(node.id) ?? String(node.id)} hours={node.hours} most={node.most} full={data.full} today={today} locale={locale} />) : <p className='plnr-none'>{t('hours.none')}</p>}
                </div>
            </Card>
            {about.steers && <Even about={about} zone={zone} />}
        </div>
    );
}

function Week({ name, hours, most, full, today, locale }: { name: string; hours: Record<number, number>; most: number; full: number; today: string; locale: string }) {
    const { t } = useWords();
    const busy = Object.entries(hours).filter(([, count]) => count > full).sort(([, a], [, b]) => b - a);
    const at = (hour: number) => `${saysDay(shift(today, Math.floor(hour / 24)), locale, { weekday: 'short' })} ${String(hour % 24).padStart(2, '0')}:00`;
    return (
        <section className='plnr-week' aria-label={name}>
            <h3><bdi>{name}</bdi></h3>
            <p className='plnr-quiet'>{busy.length ? t('hours.busy', { hours: row(busy.slice(0, 5).map(([hour, count]) => `${at(Number(hour))} (${count})`), locale) }) : t('hours.fine', { most })}</p>
            <div className='plnr-heat' role='img' aria-label={t('hours.picture', { name, most })}>
                {Array.from({ length: 7 }, (_, day) => (
                    <div key={day} className='plnr-heat-row'>
                        <span>{saysDay(shift(today, day), locale, { weekday: 'short' })}</span>
                        {Array.from({ length: 24 }, (_, hour) => {
                            const count = hours[day * 24 + hour] ?? 0;
                            return <i key={hour} title={`${at(day * 24 + hour)}: ${count}`} data-full={count > full || undefined} style={{ '--plnr-share': `${count ? Math.max(18, Math.min(100, Math.round((count / Math.max(full, 1)) * 100))) : 0}%` } as React.CSSProperties} />;
                        })}
                    </div>
                ))}
                <div className='plnr-heat-row plnr-heat-foot' aria-hidden><span />{['00', '06', '12', '18'].map((hour) => <b key={hour}>{hour}</b>)}</div>
            </div>
        </section>
    );
}

function Even({ about, zone }: { about: OwnerAbout; zone: string }) {
    const { t, locale } = useWords();
    const api = useApi();
    const client = useQueryClient();
    const [wish, setWish] = useState({ does: ['backup'], from: '01:00', to: '07:00', node: 0 });
    const [open, setOpen] = useState<number | null>(null);
    const [page, setPage] = useState(1);
    const [ask, setAsk] = useState<'go' | 'back' | null>(null);
    const before = useQuery({ queryKey: api.key('spreads'), queryFn: () => api.get<{ spreads: Spread[] }>('/spreads') });
    const { data: one } = useQuery({ queryKey: api.key('spread', open, page), queryFn: () => api.get<Spread>(`/spreads/${open}`, { page }), enabled: open !== null, placeholderData: (last) => (last?.id === open ? last : undefined), refetchInterval: ({ state }) => (['moving', 'back'].includes(state.data?.status ?? '') ? 2_000 : false) });
    const look = useMutation({ mutationFn: () => api.post<Spread>('/spreads', { does: wish.does, from: wish.from, to: wish.to, zone, nodes: wish.node ? [wish.node] : [] }), onSuccess: (made) => { client.setQueryData(api.key('spread', made.id, 1), made); setPage(1); setOpen(made.id); } });
    const carry = useMutation({ mutationFn: (what: 'go' | 'back') => api.post<Spread>(`/spreads/${open}/${what}`), onSuccess: () => { setAsk(null); toast.success(t('spread.begun')); }, onSettled: () => client.invalidateQueries({ queryKey: api.key() }) });
    const names = new Map(about.nodes.map((node) => [node.id, node.name]));
    const moves = one ? Object.values(one.counts).reduce((sum, count) => sum + count, 0) : 0;
    return (
        <Card title={t('spread.title')}>
            <div className='plnr-form'>
                <p className='plnr-quiet'>{t('spread.about')}</p>
                <Picks label={t('spread.what')} picked={wish.does} options={(['backup', 'restart'] as const).map((value) => ({ value: value as string, label: t(`does.${value}`) }))} onPick={(value) => setWish({ ...wish, does: wish.does.includes(value) ? wish.does.filter((other) => other !== value) : [...wish.does, value] })} />
                <div className='plnr-fields'>
                    <Field label={t('spread.from')}>{(id) => <Input id={id} type='time' value={wish.from} onChange={(event) => setWish({ ...wish, from: event.target.value.slice(0, 5) })} />}</Field>
                    <Field label={t('spread.to')}>{(id) => <Input id={id} type='time' value={wish.to} onChange={(event) => setWish({ ...wish, to: event.target.value.slice(0, 5) })} />}</Field>
                    <Field label={t('owner.node')}>{(id) => <Select id={id} value={wish.node} options={[{ value: 0, label: t('owner.nodes') }, ...about.nodes.map((node) => ({ value: node.id, label: node.name }))]} onChange={(node) => setWish({ ...wish, node: Number(node) })} />}</Field>
                </div>
                <Wrong error={look.error} />
                <div className='plnr-acts'><Button isSecondary={!!one} color={one ? 'grey' : undefined} isLoading={look.isPending} disabled={look.isPending || !wish.does.length} onClick={() => look.mutate()}>{t('spread.look')}</Button></div>
                {one && (
                    <div className='plnr-form plnr-option plnr-in' aria-live='polite'>
                        <h3 className='plnr-row-name'>{t(`spread.is_${one.status}`)}</h3>
                        <p className='plnr-sentence'>{t(one.status === 'preview' ? 'spread.would' : 'spread.moves', { count: moves, looked: one.sums.looked })}</p>
                        {one.status !== 'undone' && <ul className='plnr-peaks'>{one.sums.peaks.map((peak) => <li key={peak.node}><bdi>{names.get(peak.node) ?? peak.node}</bdi> <span className='plnr-quiet'>{t('spread.peak', { before: peak.before, after: peak.after })}</span></li>)}</ul>}
                        {(one.moves?.length ?? 0) > 0 && (
                            <ul className='plnr-rows'>
                                {one.moves!.map((move) => (
                                    <li key={move.id} className='plnr-line'>
                                        <span className='plnr-line-text'><bdi>{move.name}</bdi> <span className='plnr-quiet'><bdi>{move.server_name}</bdi></span></span>
                                        <span className='plnr-quiet'>{when(t, move.was, locale)}</span>
                                        <span>{t('spread.now', { times: 'times' in move.now ? row(move.now.times, locale) : '' })}</span>
                                        {move.status !== 'waiting' && <span className='plnr-quiet'><Dot tone={move.status === 'moved' ? 'good' : 'off'} /> {t(move.status === 'back' ? 'spread.is_undone' : `spread.${move.status}`)}</span>}
                                    </li>
                                ))}
                            </ul>
                        )}
                        <Pages page={page} pages={one.pages ?? 1} onPage={setPage} />
                        <div className='plnr-acts'>
                            {one.status === 'preview' && moves > 0 && <Button onClick={() => setAsk('go')}>{t('spread.go')}</Button>}
                            {one.status === 'done' && (one.counts.moved ?? 0) > 0 && <Button isSecondary color='grey' onClick={() => setAsk('back')}>{t('spread.back')}</Button>}
                        </div>
                    </div>
                )}
                {(before.data?.spreads.length ?? 0) > 0 && (
                    <div className='plnr-form plnr-option'>
                        <p className='plnr-label'>{t('spread.before')}</p>
                        <ul className='plnr-rows'>
                            {before.data!.spreads.map((spread) => (
                                <li key={spread.id} className='plnr-line'>
                                    <span className='plnr-line-text'>{t(`spread.is_${spread.status}`)} <span className='plnr-quiet'>{ago(spread.made, locale)}, <bdi>{spread.by}</bdi></span></span>
                                    <button type='button' className='plnr-link' onClick={() => { setPage(1); setOpen(spread.id); }}>{t('spread.open')}</button>
                                </li>
                            ))}
                        </ul>
                    </div>
                )}
            </div>
            <Ask open={ask !== null} onClose={() => setAsk(null)} title={t(ask === 'back' ? 'spread.back' : 'spread.go')} about={t(ask === 'back' ? 'spread.back_about' : 'spread.go_about')} yes={t(ask === 'back' ? 'spread.back' : 'spread.go')} busy={carry.isPending} error={carry.error} onYes={() => ask && carry.mutate(ask)} />
        </Card>
    );
}
