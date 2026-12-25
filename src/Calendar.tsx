import { Button, Card, PanelLink, toast } from '@pterodactyl/sdk';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { ChevronLeft, ChevronRight, TriangleAlert } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { useAddress } from './address';
import { useApi, type About, type Conflict, type Month as Data, type Run, type Series } from './api';
import { Address } from './Address';
import { conflict as sentence, does, fromOf, nameOf, when } from './phrases';
import { RunSteps, runTone } from './Past';
import { ago, clock, dayOf, exactly, list, moment, months, saysDay, shift, span, weekOf } from './time';
import { Box, Dot, Pending, Picks, Plain, useNarrow, Wrong, type Tone } from './ui';
import { by, Hours, List, Month, type Entry, type Look } from './Views';
import { useWords } from './words';
import { ZoneField } from './Zone';

const LOOKS: Look[] = ['day', 'week', 'month', 'list'];
// Green and red are kept for what ran. What is still to come has its own colours.
export const toneOf = (one: Pick<Series, 'does'>): Tone => (one.does === 'backup' ? 'save' : ['wipe', 'restart', 'stop', 'start', 'update'].includes(one.does) ? 'warn' : one.does === 'work' ? 'work' : 'off');

/** The days of a look around a day. */
export const reach = (look: Look, day: string, locale: string): [string, number] =>
    look === 'day' ? [day, 1] : look === 'week' ? [weekOf(day, locale), 7] : look === 'list' ? [day, 14] : [weekOf(`${day.slice(0, 7)}-01`, locale), 42];

/** Which look and which day, in the address. */
export function useLook(zone: string, now: number) {
    const [read, go] = useAddress();
    const { locale } = useWords();
    const narrow = useNarrow();
    const today = dayOf(now, zone);
    const asked = read('look');
    const look = LOOKS.find((one) => one === asked) ?? (narrow ? 'list' : 'week');
    const day = /^\d{4}-\d{2}-\d{2}$/.test(read('day')) && !Number.isNaN(Date.parse(read('day'))) ? read('day') : today;
    const [first, count] = reach(look, day, locale);
    const move = (by: number) => {
        const to = look === 'month' ? months(day, by) : shift(day, by * (look === 'day' ? 1 : look === 'week' ? 7 : 14));
        go({ day: to === today ? '' : to }, true);
    };
    return { look, day, today, first, count, narrow, from: moment(first, zone), to: moment(shift(first, count), zone), move, go };
}

export function Bar({ at, children }: { at: ReturnType<typeof useLook>; children?: React.ReactNode }) {
    const { t, locale } = useWords();
    const { look, day, first, count, move, go, today } = at;
    const word = { day: 'numeric', month: 'short' } as const;
    const title = look === 'month' ? saysDay(day, locale, { month: 'long', year: 'numeric' }) : look === 'day' ? saysDay(day, locale) : t('calendar.range', { from: saysDay(first, locale, word), to: saysDay(shift(first, count - 1), locale, { ...word, year: 'numeric' }) });
    return (
        <div className='plnr-bar'>
            <div className='plnr-bar-move'>
                <div className='plnr-bar-span'>
                    <Plain label={t('calendar.before')} onClick={() => move(-1)}><ChevronLeft aria-hidden /></Plain>
                    <h2 aria-live='polite'>{title}</h2>
                    <Plain label={t('calendar.after')} onClick={() => move(1)}><ChevronRight aria-hidden /></Plain>
                </div>
                {day !== today && <button type='button' className='plnr-link' onClick={() => go({ day: '' }, true)}>{t('calendar.today')}</button>}
            </div>
            <Picks one label={t('calendar.look')} picked={[look]} options={LOOKS.map((value) => ({ value, label: t(`calendar.${value}`) }))} onPick={(value) => go({ look: value })} />
            {children}
        </div>
    );
}

export function Calendar({ about, zone, onZone }: { about: About; zone: string; onZone: (zone: string) => void }) {
    const { t, locale } = useWords();
    const api = useApi();
    const [now, setNow] = useState(() => Date.now() / 1000);
    useEffect(() => {
        const clock = setInterval(() => document.visibilityState === 'visible' && setNow(Date.now() / 1000), 60_000);
        return () => clearInterval(clock);
    }, []);
    const at = useLook(zone, now);
    const [open, setOpen] = useState<{ key: string; at: number } | Run | null>(null);
    const [link, setLink] = useState(false);
    const { data, error, refetch, isPlaceholderData } = useQuery({ queryKey: api.key('calendar', at.from, at.to), queryFn: () => api.get<Data>('/calendar', { from: at.from, to: at.to }), placeholderData: (before) => before, refetchInterval: 60_000 });
    if (!data) return <Pending error={error} again={() => void refetch()} />;

    const clashes = new Set(data.conflicts.flatMap((one) => [`${one.first.key}@`, `${one.second.key}@`]));
    const entries: Entry[] = [
        ...data.ran.map((run): Entry => ({ id: `r${run.id}`, at: run.at, length: (run.end ?? run.at) - run.at, title: run.name, kind: t(`run.${run.status}`), tone: runTone(run), past: true, open: () => setOpen(run) })),
        ...data.times.flatMap(([key, moment, out]): Entry[] => {
            const one = data.series[key];
            return one ? [{ id: `${key}@${moment}`, at: moment, length: one.length, title: nameOf(t, one).replace(/[\u2068\u2069]/g, ''), kind: list(one.steps.map((step) => does(t, step)), locale), tone: toneOf(one), out: out > 0, held: out === 2, clash: out !== 2 && clashes.has(`${key}@`), open: () => setOpen({ key, at: moment }) }] : [];
        }),
    ].sort((a, b) => a.at - b.at);
    const days = by(entries, zone, at.first);
    const onDay = (day: string) => at.go({ look: 'day', day: day === at.today ? '' : day });
    const nothing = !entries.length && !data.often.length && at.day === at.today;
    return (
        <div className='plnr-page'>
            {data.held && (
                <p className='plnr-stopped' role='status'>
                    <Dot tone='off' /> {data.held.until === null ? t('calendar.held_wait', { title: data.held.title }) : t('calendar.held_until', { title: data.held.title, time: exactly(data.held.until, locale, zone) })}
                </p>
            )}
            <Conflicts all={data.conflicts} zone={zone} about={about} />
            <Card>
                <div className='plnr-form' aria-busy={isPlaceholderData}>
                    <Bar at={at} />
                    {data.often.length > 0 && (
                        <p className='plnr-quiet'>
                            {t('calendar.often')}{' '}
                            {data.often.map((one, n) => (
                                <span key={one.key}>{n > 0 && ', '}<button type='button' className='plnr-word' onClick={() => setOpen({ key: one.key, at: one.next ?? 0 })}>{nameOf(t, one)}</button></span>
                            ))}
                        </p>
                    )}
                    <div key={`${at.look}${at.first}`} className='plnr-in'>
                        {at.look === 'month' ? <Month days={days} zone={zone} today={at.today} month={at.day} onDay={onDay} />
                        : at.look === 'day' || (at.look === 'week' && !at.narrow) ? <Hours days={days} zone={zone} today={at.today} now={now} first={at.first} count={at.count} onDay={onDay} />
                        : <List days={days} zone={zone} today={at.today} first={at.first} count={at.count} />}
                    </div>
                    {nothing && <p className='plnr-quiet'>{t('calendar.empty')}</p>}
                    {!about.rights.includes('schedule.read') && <p className='plnr-quiet'>{t('calendar.no_schedules')}</p>}
                    <div className='plnr-under'>
                        <div className='plnr-zone'><ZoneField zone={zone} onZone={onZone} /></div>
                        {about.links && <Button isSecondary color='grey' onClick={() => setLink(true)}>{t('address.word')}</Button>}
                    </div>
                </div>
            </Card>
            <Details open={open} data={data} zone={zone} about={about} onClose={() => setOpen(null)} />
            <Address open={link} onClose={() => setLink(false)} />
        </div>
    );
}

export function Conflicts({ all, zone, about }: { all: Conflict[]; zone: string; about: About }) {
    const { t } = useWords();
    const [more, setMore] = useState(false);
    if (!all.length) return null;
    const some = more ? all : all.slice(0, 3);
    return (
        <div className='plnr-clash-card'><Card>
            <div className='plnr-form plnr-clashes'>
                <h2><TriangleAlert aria-hidden />{t('conflict.title')}</h2>
                <ul>{some.map((one) => <Clash key={`${one.first.key}${one.first.mark}${one.second.key}${one.second.mark}`} one={one} zone={zone} about={about} />)}</ul>
                {all.length > 3 && <button type='button' className='plnr-link' aria-expanded={more} onClick={() => setMore(!more)}>{more ? t('conflict.fewer') : t('conflict.all', { count: all.length })}</button>}
            </div>
        </Card></div>
    );
}

function Clash({ one, zone, about }: { one: Conflict; zone: string; about: About }) {
    const { t, locale } = useWords();
    const api = useApi();
    const client = useQueryClient();
    const { proposal, first, second } = one;
    const solve = useMutation({
        mutationFn: () => api.post('/solve', Object.fromEntries(Object.entries(proposal!).filter(([key]) => key !== 'at'))),
        onSuccess: () => toast.success(t('conflict.solved')),
        onSettled: () => client.invalidateQueries({ queryKey: api.key() }),
    });
    const moved = proposal && (proposal.key === first.key ? first : second);
    return (
        <li>
            <p className='plnr-sentence'>{sentence(t, first, second, (at) => clock(at, zone))}</p>
            <p className='plnr-quiet'>{t(one.times > 1 ? 'conflict.next_of' : 'conflict.next', { when: exactly(second.at, locale, zone), count: one.times, days: 14 })}</p>
            {proposal && about.rights.includes('schedule.update') ? (
                <Button isSecondary color='grey' isLoading={solve.isPending} disabled={solve.isPending} onClick={() => solve.mutate()}>
                    {proposal.wait !== undefined ? t('conflict.wait', { number: (proposal.step ?? 0) + 1, span: span(proposal.wait, locale) }) : t('conflict.move', { name: nameOf(t, moved!), time: clock(proposal.at ?? 0, zone) })}
                </Button>
            ) : !proposal && <p className='plnr-quiet'>{t('conflict.none')}</p>}
            <Wrong error={solve.error} />
        </li>
    );
}

function Details({ open, data, zone, about, onClose }: { open: { key: string; at: number } | Run | null; data: Data; zone: string; about: About; onClose: () => void }) {
    const { t, locale } = useWords();
    const api = useApi();
    const client = useQueryClient();
    const [, go] = useAddress();
    // What is shown stays while the dialog closes.
    const last = useRef(open);
    if (open) last.current = open;
    const shown = open ?? last.current;
    const skip = useMutation({ mutationFn: ({ id, what }: { id: string; what: 'skip' | 'unskip' }) => api.post(`/schedules/${id}/${what}`), onSuccess: () => { void client.invalidateQueries({ queryKey: api.key() }); onClose(); } });
    if (!shown) return null;
    if ('steps' in shown) {
        return (
            <Box open={open !== null} onClose={onClose} title={shown.name} description={t('details.ran', { when: exactly(shown.at, locale, zone), how: t(`run.${shown.status}`) })}>
                <RunSteps run={shown} zone={zone} />
            </Box>
        );
    }
    const often = data.often.find((one) => one.key === shown.key);
    const one = data.series[shown.key] ?? often;
    if (!one) return null;
    const own = shown.key.startsWith('s:') ? shown.key.slice(2) : null;
    const next = data.times.find(([key, , out]) => key === shown.key && out === 0)?.[1];
    const left = data.times.some(([key, at, out]) => key === shown.key && at === shown.at && out === 1);
    const held = data.times.some(([key, at, out]) => key === shown.key && at === shown.at && out === 2);
    const change = own !== null && about.rights.includes('schedule.update');
    const page = one.page && one.page !== 'planner' ? one.page : null;
    return (
        <Box open={open !== null} onClose={onClose} title={nameOf(t, one)} description={often ? (often.when ? when(t, often.when, locale) : undefined) : `${exactly(shown.at, locale, zone)}, ${ago(shown.at, locale)}`}>
            <dl className='plnr-facts'>
                <dt>{t('details.does')}</dt>
                <dd>{list(one.steps.map((step) => does(t, step)), locale)}</dd>
                {one.length > 0 && (<><dt>{t('details.takes')}</dt><dd>{t('details.about', { span: span(Math.max(60, Math.round(one.length / 60) * 60), locale) })}</dd></>)}
                <dt>{t('details.from')}</dt>
                <dd>{fromOf(t, one.from)}</dd>
            </dl>
            {left && <p className='plnr-stopped'><Dot tone='off' /> {t('details.left')}</p>}
            {held && <p className='plnr-stopped'><Dot tone='off' /> {t('details.held')}</p>}
            <Wrong error={skip.error} />
            <div className='plnr-ends'>
                <Button isSecondary color='grey' onClick={onClose}>{t('close')}</Button>
                {change && left && <Button isSecondary color='grey' isLoading={skip.isPending} onClick={() => skip.mutate({ id: own, what: 'unskip' })}>{t('schedules.unskip')}</Button>}
                {change && !left && !held && shown.at === next && <Button isSecondary color='grey' isLoading={skip.isPending} onClick={() => skip.mutate({ id: own, what: 'skip' })}>{t('details.skip')}</Button>}
                {change && <Button onClick={() => (onClose(), go({ part: 'schedules', open: own, look: '', day: '' }))}>{t('change')}</Button>}
                {shown.key.startsWith('w:') && <Button onClick={() => (onClose(), go({ part: 'works', open: '', look: '', day: '' }))}>{t('details.work')}</Button>}
                {page && <PanelLink className='plnr-link' destination={{ to: `/server/${api.id}/${page}` as never }}>{t('details.page', { name: fromOf(t, one.from) })}</PanelLink>}
            </div>
        </Box>
    );
}
